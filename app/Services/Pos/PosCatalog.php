<?php

namespace App\Services\Pos;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\User;
use App\Services\DealEngine;
use App\Support\Catalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything the POS keeps on the device so it can sell with no internet:
 * the branch catalogue with stock, deals, payment accounts, customers and
 * the branch's sales of the last 30 days (for returns and exchanges).
 *
 * Kept compact (short keys); parts that did not change since the device's
 * last download are left out (hash), sales come in since the last download.
 */
class PosCatalog
{
    /** Days of past sales kept on the device for returns. */
    public const SALES_DAYS = 30;

    public function __construct(protected DealEngine $engine) {}

    /**
     * @param  array{products?:?string, customers?:?string, sales_since?:?string}  $known  what the device already has
     */
    public function data(Branch $branch, User $user, array $known = []): array
    {
        $products = $this->products($branch->id);
        $customers = $this->customers();
        $productsHash = md5(json_encode($products));
        $customersHash = md5(json_encode($customers));
        $since = ! empty($known['sales_since']) ? rescue(fn () => Carbon::parse($known['sales_since']), null, false) : null;
        $now = now();

        return [
            'server_time' => $now->toIso8601String(),
            'products' => ($known['products'] ?? null) === $productsHash ? null : $products,
            'products_hash' => $productsHash,
            'customers' => ($known['customers'] ?? null) === $customersHash ? null : $customers,
            'customers_hash' => $customersHash,
            'sales' => $this->sales($branch->id, $since),
            'sales_full' => $since === null,
            'sales_since' => $now->copy()->subSeconds(5)->toIso8601String(), // a little overlap: nothing slips between two downloads
            'sales_days' => self::SALES_DAYS,
            'settings' => $this->settings($branch, $user),
        ];
    }

    /** Shop settings, deals and accounts the till sells with. */
    public function settings(Branch $branch, User $user): array
    {
        $tenant = tenant();

        return [
            'currency' => $tenant->currency_symbol,
            'taxRate' => (float) $tenant->tax_rate,
            'canEditPrice' => $user->canManage(),
            'autoPrint' => (bool) $tenant->setting('auto_print', true),
            'deals' => $this->dealCards(),
            'autoDeals' => $this->autoDeals(),
            'categories' => Catalog::categories(),
            'colors' => Catalog::colors(),
            'sizes' => Catalog::sizes(),
            'accounts' => $this->accounts($branch->id),
            'cashAccountId' => $this->cashAccountId($branch->id),
            'receipt' => $this->receipt($branch, $user),
        ];
    }

    /** Whole sellable catalogue for the branch. */
    public function products(int $branchId): array
    {
        return Product::query()->active()
            ->with(['variants' => fn ($q) => $q
                ->select('product_variants.id', 'product_id', 'color_id', 'size_id', 'sku', 'barcode', 'retail_price', 'wholesale_price')
                ->withStock($branchId)])
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'category_id', 'image'])
            ->filter(fn ($p) => $p->variants->isNotEmpty())
            ->map(fn ($p) => $this->productPayload($p, $p->variants))
            ->values()
            ->all();
    }

    /** One code not in the downloaded catalogue (e.g. an inactive product). */
    public function findByCode(int $branchId, string $code): ?array
    {
        $variant = ProductVariant::query()
            ->select('product_variants.*')
            ->withStock($branchId)
            ->with('product')
            ->where(fn ($q) => $q->where('barcode', $code)->orWhere('sku', $code))
            ->first();

        if (! $variant || ! $variant->product) {
            return null;
        }

        $payload = $this->productPayload($variant->product, collect([$variant]));

        return ['p' => array_diff_key($payload, ['v' => 1]), 'v' => $payload['v'][0]];
    }

    public function productPayload(Product $product, Collection $variants): array
    {
        return [
            'id' => $product->id,
            'n' => $product->name,
            'sku' => $product->sku,
            'c' => $product->category_id,
            'img' => $product->image_url,
            'v' => $variants->map(fn ($v) => [
                'id' => $v->id,
                's' => $v->sku,
                'bc' => $v->barcode,
                'co' => $v->color_id,
                'sz' => $v->size_id,
                'p' => (float) $v->retail_price,
                'w' => (float) $v->wholesale_price,
                'q' => (int) $v->stock,
            ])->values()->all(),
        ];
    }

    /** Active customers: [id, name, phone, balance]. */
    public function customers(): array
    {
        return Customer::query()->where('status', 'active')->orderBy('name')
            ->get(['id', 'name', 'phone', 'current_balance'])
            ->map(fn (Customer $c) => [$c->id, $c->name, $c->phone, (float) $c->current_balance])
            ->all();
    }

    public function customerPayload(Customer $customer): array
    {
        $balance = (float) $customer->current_balance;

        return [
            'id' => $customer->id,
            'label' => $customer->name,
            'phone' => $customer->phone,
            'balance' => $balance,
        ];
    }

    /** The branch's sales since $since (or the last 30 days), with what each line can still return. */
    public function sales(int $branchId, ?Carbon $since): array
    {
        return Sale::query()
            ->where('branch_id', $branchId)
            ->where('sale_date', '>=', now()->subDays(self::SALES_DAYS)->startOfDay())
            ->when($since, fn ($q) => $q->where('updated_at', '>=', $since))
            ->with(['customer:id,name,phone', 'items.variant' => fn ($q) => $q->withTrashed()->with('product:id,name', 'color:id,name', 'size:id,code,name')])
            ->orderBy('id')
            ->get()
            ->map(fn (Sale $sale) => $this->salePayload($sale))
            ->all();
    }

    public function salePayload(Sale $sale): array
    {
        return [
            'id' => $sale->id,
            'ref' => $sale->client_ref,
            'n' => $sale->invoice_number,
            'at' => $sale->sale_date->toIso8601String(),
            'cid' => $sale->customer_id,
            'cn' => $sale->customer?->name,
            'sub' => (float) $sale->subtotal,
            'disc' => (float) $sale->discount,
            'coupon' => (float) $sale->coupon_discount,
            'tax' => (float) $sale->tax,
            'ship' => (float) $sale->shipping_fee,
            'total' => (float) $sale->total_amount,
            'paid' => (float) $sale->paid_amount,
            'due' => (float) $sale->due_amount,
            'ret' => (float) $sale->returned_amount,
            'items' => $sale->items->map(fn ($item) => [
                'id' => $item->id,
                'v' => $item->product_variant_id,
                'name' => $item->variant?->product?->name ?? 'Item',
                'var' => $item->variant?->variant_name ?? '',
                'q' => (int) $item->quantity,
                'rq' => (int) $item->returned_quantity,
                'up' => (float) $item->unit_price,
                'd' => (float) $item->discount,
                'tp' => (float) $item->total_price,
                'deal' => $item->deal_id,
                'g' => $item->deal_group,
                'dn' => $item->deal_name,
            ])->values()->all(),
        ];
    }

    /** Payment accounts the branch can take money into / pay refunds from. */
    public function accounts(int $branchId): array
    {
        return $this->accountQuery($branchId)->get()
            ->map(fn ($a) => ['id' => $a->id, 'name' => $a->account_name, 'type' => $a->account_type, 'icon' => $a->icon])
            ->values()->all();
    }

    public function cashAccountId(int $branchId): ?int
    {
        return $this->accountQuery($branchId)->get()
            ->first(fn ($a) => $a->account_type === PaymentAccount::TYPE_CASH && $a->branch_id === $branchId)?->id;
    }

    protected function accountQuery(int $branchId)
    {
        return PaymentAccount::query()->active()->usableAt($branchId)
            ->orderByRaw("FIELD(account_type, 'cash_drawer', 'bank', 'wallet')");
    }

    /** Live POS deals that cut prices by themselves (percent / amount off each piece). */
    public function liveAutoDeals(): Collection
    {
        return $this->engine->liveDeals('pos')->reject(fn (Deal $deal) => $deal->isSet())->values();
    }

    /** Rules for the till's own deal maths (pos-offline.js), same as DealEngine::apply(). */
    public function autoDeals(): array
    {
        return $this->liveAutoDeals()->map(fn (Deal $deal) => [
            'id' => $deal->id,
            'name' => $deal->name,
            'offer' => $deal->offer,
            'products' => $deal->parts->isNotEmpty() ? Deal::partProductIds($deal->parts->first()) : [],
            'percent' => $deal->discount_type === 'percent',
            'value' => (float) $deal->discount_value,
            'max' => $deal->max_per_bill,
            'ends' => $deal->expires_at?->toDateString(),
        ])->all();
    }

    /**
     * Deal cards for the POS grid: one step per piece of a set, each with
     * the products that can fill it (categories expanded).
     */
    public function dealCards(): array
    {
        $categories = collect(Catalog::categories())->pluck('name', 'id');
        $names = Product::query()->pluck('name', 'id');

        return $this->engine->liveDeals('pos')->filter(fn (Deal $deal) => $deal->isSet())->map(function (Deal $deal) use ($categories, $names) {
            $products = [];
            $hints = [];

            $steps = array_map(function ($part) use (&$products, &$hints, $categories, $names) {
                $products[$part->id] ??= Deal::partProductIds($part);
                $hints[$part->id] ??= collect($part->category_ids ?? [])->map(fn ($id) => isset($categories[(int) $id]) ? 'any '.$categories[(int) $id] : null)
                    ->merge(collect($part->product_ids ?? [])->map(fn ($id) => $names[(int) $id] ?? null))
                    ->filter()->implode(', ');

                return ['products' => $products[$part->id], 'hint' => $hints[$part->id]];
            }, $deal->slots());

            return [
                'id' => $deal->id,
                'name' => $deal->name,
                'offer' => $deal->offer,
                'type' => $deal->type,
                'price' => $deal->price !== null ? (float) $deal->price : null,
                'free' => (int) $deal->get_qty,
                'max' => $deal->max_per_bill,
                'ends' => $deal->expires_at?->toDateString(),
                'steps' => $steps,
            ];
        })->values()->all();
    }

    /** What the till prints on a receipt it makes by itself (offline). */
    protected function receipt(Branch $branch, User $user): array
    {
        $tenant = tenant();

        return [
            'shop' => $tenant->name,
            'branch' => $branch->name,
            'address' => $branch->address,
            'phone' => $branch->phone ?? $tenant->phone,
            'footer' => $tenant->setting('receipt_footer', 'Thank you for shopping with us!'),
            'width' => (string) $tenant->setting('receipt_width', '80'),
            'cashier' => $user->name,
        ];
    }
}
