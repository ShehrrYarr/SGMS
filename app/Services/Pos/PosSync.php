<?php

namespace App\Services\Pos;

use App\Exceptions\BusinessException;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\PaymentAccount;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Till;
use App\Models\User;
use App\Services\DealEngine;
use App\Services\InventoryService;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Saves what a till sends: new customers, sales and returns, in the order
 * they were made. Each change carries the till's own id for it (ref), so a
 * change sent twice (a dropped connection, a retry) is saved once.
 *
 * Two modes:
 *  - live: the till is online and the cashier is waiting. Everything is
 *    checked as at any checkout (stock, prices, deals, accounts) and a
 *    problem is an error the cashier sees.
 *  - offline: the till sold with no internet and is catching up. The sale
 *    already happened, so it is saved anyway (stock may go below zero) and
 *    anything unusual is noted on it for a manager to review.
 */
class PosSync
{
    /** ref => id of what this batch saved, so later changes can point at it. */
    protected array $saved = ['customer' => [], 'sale' => [], 'return' => []];

    /** Customer refs matched to an existing customer by phone. */
    protected array $merged = [];

    public function __construct(
        protected SaleService $sales,
        protected SaleReturnService $returns,
        protected DealEngine $engine,
        protected PosCatalog $catalog,
        protected InventoryService $inventory,
    ) {}

    /**
     * @param  array<int, array>  $ops
     * @return array<int, array> one result per change, same order
     */
    public function run(Till $till, array $ops, bool $live): array
    {
        $results = [];

        foreach (array_values($ops) as $op) {
            $ref = is_array($op) ? ($op['ref'] ?? null) : null;

            try {
                $results[] = match (is_array($op) ? ($op['kind'] ?? null) : null) {
                    'customer' => $this->customer($op, $live),
                    'sale' => $this->sale($till, $op, $live),
                    'return' => $this->saleReturn($till, $op, $live),
                    default => throw new BusinessException('Unknown change.'),
                };
            } catch (ValidationException $e) {
                $results[] = ['ref' => $ref, 'ok' => false, 'message' => $e->validator->errors()->first()];
            } catch (BusinessException $e) {
                $results[] = ['ref' => $ref, 'ok' => false, 'message' => $e->getMessage()];
            } catch (Throwable $e) {
                report($e);
                $results[] = ['ref' => $ref, 'ok' => false, 'message' => 'The server could not save this. It will try again.'];
            }
        }

        $till->forceFill(['last_seen_at' => now()] + ($ops && ! $live ? ['last_synced_at' => now()] : []))->save();

        return $results;
    }

    /* Customers ------------------------------------------------------------ */

    protected function customer(array $op, bool $live): array
    {
        $data = Validator::make($op, [
            'ref' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
        ])->validate();

        $phone = preg_replace('/[^0-9+]/', '', $data['phone']);

        if (strlen($phone) < 7) {
            throw new BusinessException('Enter a valid phone number.');
        }

        if ($found = Customer::query()->where('client_ref', $data['ref'])->first()) {
            return $this->customerResult($data['ref'], $found, duplicate: true);
        }

        // Already registered under this phone: use that customer.
        if ($match = Customer::withTrashed()->where('phone', $phone)->first()) {
            if ($match->trashed()) {
                $match->restore();
            }

            if (! $match->client_ref) {
                $match->forceFill(['client_ref' => $data['ref']])->save();
            }

            $this->merged[$data['ref']] = true;

            return $this->customerResult($data['ref'], $match, merged: true);
        }

        $customer = Customer::create(['client_ref' => $data['ref'], 'name' => trim($data['name']), 'phone' => $phone]);

        return $this->customerResult($data['ref'], $customer);
    }

    protected function customerResult(string $ref, Customer $customer, bool $duplicate = false, bool $merged = false): array
    {
        $this->saved['customer'][$ref] = $customer->id;

        return ['ref' => $ref, 'ok' => true, 'duplicate' => $duplicate, 'merged' => $merged, 'id' => $customer->id, 'customer' => $this->catalog->customerPayload($customer)];
    }

    /* Sales ------------------------------------------------------------------ */

    protected function sale(Till $till, array $op, bool $live): array
    {
        $data = Validator::make($op, [
            'ref' => ['required', 'string', 'max:40'],
            'seq' => ['required', 'integer', 'min:1'],
            'at' => ['nullable', 'date'],
            'user_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'customer_ref' => ['nullable', 'string', 'max:40'],
            'merged' => ['nullable', 'boolean'],
            'items' => ['array', 'max:300'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'deal_sets' => ['array', 'max:50'],
            'deal_sets.*.deal_id' => ['required', 'integer'],
            'deal_sets.*.pieces' => ['required', 'array', 'min:1', 'max:60'],
            'deal_sets.*.pieces.*' => ['integer'],
            'deal_sets.*.qty' => ['required', 'integer', 'min:1', 'max:100'],
            'lines' => ['array', 'max:400'],
            'lines.*.variant_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.discount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.deal_id' => ['nullable', 'integer'],
            'lines.*.deal_group' => ['nullable', 'integer', 'min:1', 'max:60000'],
            'lines.*.deal_name' => ['nullable', 'string', 'max:120'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'apply_tax' => ['nullable', 'boolean'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'payments' => ['array', 'max:6'],
            'payments.*.payment_account_id' => ['required', 'integer'],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.reference_no' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:255'],
            'exchange_return_id' => ['nullable', 'integer'],
            'exchange_ref' => ['nullable', 'string', 'max:40'],
            'total' => ['nullable', 'numeric'],
            'tendered' => ['nullable', 'numeric', 'min:0'],
            'change' => ['nullable', 'numeric', 'min:0'],
        ])->validate();

        if ($found = Sale::query()->where('client_ref', $data['ref'])->first()) {
            return $this->saleResult($data['ref'], $found, $live, $data, duplicate: true);
        }

        return $this->asSeller($till, $data, function (User $seller) use ($till, $data, $live) {
            $flags = [];
            $customer = $this->resolveCustomer($data, $live, $flags);
            $exchange = $this->resolveExchange($data);
            $payments = $this->payments($till->branch_id, $data['payments'] ?? [], $live, $flags);
            $lines = $live ? $this->liveLines($data, $seller) : $this->offlineLines($till, $data, $seller, $flags);
            $taxRate = $live ? (! empty($data['apply_tax']) ? (float) tenant()->tax_rate : 0.0) : (float) ($data['tax_rate'] ?? 0);

            if (! $live) {
                $payments = $this->matchTotal($lines, $data, $taxRate, $payments, $exchange, $flags);
            }

            return DB::transaction(function () use ($till, $data, $live, $seller, $customer, $exchange, $payments, $lines, $taxRate, $flags) {
                $till = Till::query()->lockForUpdate()->findOrFail($till->id);
                [$number, $seq, $renumbered] = $this->number($till, (int) $data['seq'], 'sale');

                if ($renumbered && ! $live) {
                    $flags[] = $this->flag('renumbered', 'The till printed '.$till->invoiceNumber((int) $data['seq']).". It was saved as {$number} because that number was already used.");
                }

                $sale = $this->sales->create([
                    'branch_id' => $till->branch_id,
                    'customer_id' => $customer?->id,
                    'items' => $lines,
                    'discount' => $data['discount'] ?? 0,
                    'tax_rate' => $taxRate,
                    'payments' => $payments,
                    'exchange_return_id' => $exchange?->id,
                    'notes' => $data['notes'] ?? null,
                    'sale_date' => $this->when($data['at'] ?? null),
                    'invoice_number' => $number,
                    'till_id' => $till->id,
                    'client_ref' => $data['ref'],
                    'created_by' => $seller->id,
                    'offline' => ! $live,
                    'review_flags' => $flags ?: null,
                ]);

                $till->forceFill(['last_sale_no' => max((int) $till->last_sale_no, $seq)])->save();
                $this->saved['sale'][$data['ref']] = $sale->id;

                return $this->saleResult($data['ref'], $sale, $live, $data) + ['seq' => $seq];
            }, 3);
        });
    }

    /** Lines the server prices itself: the till is online and the cashier is waiting. */
    protected function liveLines(array $data, User $seller): array
    {
        $items = $data['items'] ?? [];
        $sets = $data['deal_sets'] ?? [];

        if (! $items && ! $sets) {
            throw new BusinessException('The cart is empty.');
        }

        // Cashiers may sell at retail or wholesale price only; managers can override.
        if (! $seller->canManage()) {
            $prices = ProductVariant::query()->whereIn('id', collect($items)->pluck('variant_id'))->get(['id', 'retail_price', 'wholesale_price'])->keyBy('id');

            foreach ($items as $item) {
                $variant = $prices->get($item['variant_id']);
                $allowed = $variant ? [(float) $variant->retail_price, (float) $variant->wholesale_price] : [];

                if (! collect($allowed)->contains(fn ($p) => abs($p - (float) $item['unit_price']) < 0.01)) {
                    throw new BusinessException('Only managers can change item prices. Use a discount instead.');
                }
            }
        }

        // Price cuts that apply by themselves on the loose lines, then each
        // deal set as the cashier built it (every set is its own deal group).
        $lines = $this->engine->apply(self::dealLines($items), $this->catalog->liveAutoDeals())['lines'];
        $cards = $this->engine->liveDeals('pos')->filter(fn (Deal $deal) => $deal->isSet())->keyBy('id');
        $group = 0;
        $sold = [];

        foreach ($sets as $set) {
            $deal = $cards->get((int) $set['deal_id'])
                ?? throw new BusinessException('A deal on this bill has ended or was switched off. Remove it and add it again.');
            $sold[$deal->id] = ($sold[$deal->id] ?? 0) + (int) $set['qty'];

            if ($deal->max_per_bill && $sold[$deal->id] > $deal->max_per_bill) {
                throw new BusinessException("\"{$deal->name}\" can be sold {$deal->max_per_bill} ".($deal->max_per_bill === 1 ? 'time' : 'times').' per bill.');
            }

            for ($n = 0; $n < (int) $set['qty']; $n++) {
                array_push($lines, ...$this->engine->set($deal, $set['pieces'], ++$group));
            }
        }

        return $lines;
    }

    /** POS cart lines for the deal engine. Lines with their own discount stay out of deals. */
    public static function dealLines(array $items): array
    {
        return array_values(array_map(fn ($item) => [
            'key' => (int) $item['variant_id'],
            'variant_id' => (int) $item['variant_id'],
            'quantity' => (int) $item['quantity'],
            'unit_price' => round_money($item['unit_price']),
            'discount' => round_money($item['discount'] ?? 0),
            'eligible' => round_money($item['discount'] ?? 0) <= 0,
        ], $items));
    }

    /**
     * Lines as the till priced them when it was offline. Kept as they were
     * sold; what looks unusual now (stock, prices) is noted for review.
     */
    protected function offlineLines(Till $till, array $data, User $seller, array &$flags): array
    {
        $lines = $data['lines'] ?? [];

        if (! $lines) {
            throw new BusinessException('The sale has no items.');
        }

        $variants = ProductVariant::withTrashed()->with('product', 'color', 'size')->whereIn('id', array_column($lines, 'variant_id'))->get()->keyBy('id');
        $deals = Deal::query()->whereIn('id', array_filter(array_column($lines, 'deal_id')))->pluck('id')->flip();
        $priceFlags = [];

        foreach ($lines as &$line) {
            if (! empty($line['deal_id']) && ! $deals->has((int) $line['deal_id'])) {
                $line['deal_id'] = null; // the deal was deleted since; its name stays on the line
            }

            $variant = $variants->get((int) $line['variant_id']);

            if ($variant && ! $seller->canManage() && empty($line['deal_id'])) {
                $allowed = [(float) $variant->retail_price, (float) $variant->wholesale_price];

                if (! collect($allowed)->contains(fn ($p) => abs($p - (float) $line['unit_price']) < 0.01)) {
                    $priceFlags[$variant->id] = "{$variant->label} was sold at ".money($line['unit_price']).'; its price is now '.money($variant->retail_price).'.';
                }
            }
        }
        unset($line);

        foreach ($priceFlags as $message) {
            $flags[] = $this->flag('price', $message);
        }

        // Stock: the till could not see other tills or online orders.
        foreach (collect($lines)->groupBy('variant_id') as $variantId => $group) {
            $sold = (int) $group->sum('quantity');
            $available = $this->inventory->available($till->branch_id, (int) $variantId);

            if ($sold > $available) {
                $label = $variants->get((int) $variantId)?->label ?? 'An item';
                $flags[] = $this->flag('stock', "{$label}: sold {$sold}, only ".max(0, $available).' in stock. Stock is now '.($available - $sold).'.');
            }
        }

        return array_map(fn ($line) => [
            'variant_id' => (int) $line['variant_id'],
            'quantity' => (int) $line['quantity'],
            'unit_price' => round_money($line['unit_price']),
            'discount' => round_money($line['discount'] ?? 0),
            'deal_id' => ! empty($line['deal_id']) ? (int) $line['deal_id'] : null,
            'deal_group' => ! empty($line['deal_group']) ? (int) $line['deal_group'] : null,
            'deal_name' => $line['deal_name'] ?? null,
        ], $lines);
    }

    /**
     * The money taken offline is what it is. If the server's total comes out
     * a little different from the till's, payments over the total are cut
     * back to it and the sale is noted for review.
     */
    protected function matchTotal(array $lines, array $data, float $taxRate, array $payments, ?SaleReturn $exchange, array &$flags): array
    {
        $variants = ProductVariant::query()->with('product')->whereIn('id', array_column($lines, 'variant_id'))->get()->keyBy('id');
        $total = $this->sales->calculate(collect($lines), $variants, (float) ($data['discount'] ?? 0), $taxRate)['total'];

        if (isset($data['total']) && abs($total - (float) $data['total']) > 0.009) {
            $flags[] = $this->flag('total', 'The till worked out '.money($data['total']).'; the server makes it '.money($total).'.');
        }

        $over = round_money(array_sum(array_column($payments, 'amount')) + ($exchange ? min($exchange->exchange_credit, $total) : 0) - $total);

        for ($i = count($payments) - 1; $i >= 0 && $over > 0.009; $i--) {
            $cut = min($over, (float) $payments[$i]['amount']);
            $payments[$i]['amount'] = round_money($payments[$i]['amount'] - $cut);
            $over = round_money($over - $cut);
        }

        return array_values(array_filter($payments, fn ($p) => $p['amount'] > 0));
    }

    protected function resolveCustomer(array $data, bool $live, array &$flags): ?Customer
    {
        $customer = null;

        if (! empty($data['customer_ref'])) {
            $id = $this->saved['customer'][$data['customer_ref']] ?? Customer::withTrashed()->where('client_ref', $data['customer_ref'])->value('id');
            $customer = $id ? Customer::withTrashed()->find($id) : null;

            if (! $customer) {
                throw new BusinessException('Waiting for the new customer on this sale to be saved first.');
            }

            if (! empty($data['merged']) || isset($this->merged[$data['customer_ref']])) {
                $flags[] = $this->flag('customer', "The customer added on the till was already registered: the sale is on {$customer->name}'s account.");
            }
        } elseif (! empty($data['customer_id'])) {
            $customer = Customer::withTrashed()->find($data['customer_id']) ?? throw new BusinessException('The customer on this sale no longer exists.');
        }

        if ($customer && ! $live && ($customer->trashed() || $customer->status !== 'active')) {
            $flags[] = $this->flag('customer', "{$customer->name}'s account was switched off when this sale was saved.");
        }

        return $customer;
    }

    protected function resolveExchange(array $data): ?SaleReturn
    {
        if (! empty($data['exchange_ref'])) {
            $id = $this->saved['return'][$data['exchange_ref']] ?? SaleReturn::query()->where('client_ref', $data['exchange_ref'])->value('id');

            return $id ? SaleReturn::query()->find($id) : throw new BusinessException('Waiting for the return this exchange comes from to be saved first.');
        }

        return ! empty($data['exchange_return_id']) ? SaleReturn::query()->find($data['exchange_return_id']) : null;
    }

    /**
     * Accounts the money went into. Offline, an account switched off since
     * is replaced by the branch's cash drawer (noted for review).
     */
    protected function payments(int $branchId, array $payments, bool $live, array &$flags): array
    {
        $usable = PaymentAccount::query()->active()->usableAt($branchId)->get()->keyBy('id');

        foreach ($payments as &$payment) {
            $id = (int) $payment['payment_account_id'];

            if ($usable->has($id)) {
                continue;
            }

            if ($live) {
                throw new BusinessException('One of the selected payment accounts is not available at this branch.');
            }

            $drawer = $this->drawer($branchId);
            $name = PaymentAccount::query()->whereKey($id)->value('account_name') ?? 'An account';
            $flags[] = $this->flag('account', "{$name} could not take this payment any more; ".money($payment['amount'])." was put in {$drawer->account_name}.");
            $payment['payment_account_id'] = $drawer->id;
        }
        unset($payment);

        return array_map(fn ($p) => ['payment_account_id' => (int) $p['payment_account_id'], 'amount' => round_money($p['amount']), 'reference_no' => $p['reference_no'] ?? null], $payments);
    }

    protected function drawer(int $branchId): PaymentAccount
    {
        return PaymentAccount::query()->where('branch_id', $branchId)->where('account_type', PaymentAccount::TYPE_CASH)
            ->orderByDesc('is_default')->first()
            ?? throw new BusinessException('This branch has no cash drawer.');
    }

    protected function saleResult(string $ref, Sale $sale, bool $live, array $data, bool $duplicate = false): array
    {
        $this->saved['sale'][$ref] = $sale->id;
        $tendered = round((float) ($data['tendered'] ?? 0), 2);
        $change = round((float) ($data['change'] ?? 0), 2);

        return [
            'ref' => $ref,
            'ok' => true,
            'duplicate' => $duplicate,
            'id' => $sale->id,
            'number' => $sale->invoice_number,
            'flags' => $sale->review_flags ?? [],
            'sale' => [
                'id' => $sale->id,
                'invoice' => $sale->invoice_number,
                'total' => (float) $sale->total_amount,
                'paid' => (float) $sale->paid_amount,
                'due' => (float) $sale->due_amount,
                'customer' => $sale->customer_name,
            ],
            'receipt_url' => route('app.sales.receipt', array_filter(['sale' => $sale->id, 'autoprint' => 1, 'tendered' => $tendered ?: null, 'change' => $change ?: null])),
            'view_url' => route('app.sales.show', $sale),
            'stored' => $this->catalog->salePayload($sale->loadMissing(['customer', 'items.variant' => fn ($q) => $q->withTrashed()->with('product:id,name', 'color:id,name', 'size:id,code,name')])),
        ];
    }

    /* Returns ------------------------------------------------------------------ */

    protected function saleReturn(Till $till, array $op, bool $live): array
    {
        $data = Validator::make($op, [
            'ref' => ['required', 'string', 'max:40'],
            'seq' => ['required', 'integer', 'min:1'],
            'at' => ['nullable', 'date'],
            'user_id' => ['nullable', 'integer'],
            'sale_id' => ['nullable', 'integer'],
            'sale_ref' => ['nullable', 'string', 'max:40'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.item_id' => ['nullable', 'integer'],
            'items.*.line' => ['nullable', 'integer', 'min:0'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'method' => ['required', 'in:'.implode(',', array_keys(SaleReturn::METHODS))],
            'account_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:255'],
            'restock' => ['nullable', 'boolean'],
            'total' => ['nullable', 'numeric'],
        ])->validate();

        if ($found = SaleReturn::query()->where('client_ref', $data['ref'])->first()) {
            return $this->returnResult($data['ref'], $found, duplicate: true);
        }

        $sale = null;

        if (! empty($data['sale_ref'])) {
            $id = $this->saved['sale'][$data['sale_ref']] ?? Sale::query()->where('client_ref', $data['sale_ref'])->value('id');
            $sale = $id ? Sale::query()->find($id) : throw new BusinessException('Waiting for the sale this return comes from to be saved first.');
        } elseif (! empty($data['sale_id'])) {
            $sale = Sale::query()->find($data['sale_id']);
        }

        if (! $sale) {
            throw new BusinessException('The invoice for this return was not found.');
        }

        return $this->asSeller($till, $data, function () use ($till, $data, $live, $sale) {
            if (! tenancy()->canAccessBranch($sale->branch_id)) {
                throw new BusinessException('This invoice belongs to a branch you cannot access.');
            }

            $flags = [];
            $items = $sale->items()->orderBy('id')->pluck('id')->values();
            $quantities = [];

            foreach ($data['items'] as $row) {
                $itemId = $row['item_id'] ?? (isset($row['line']) ? $items->get((int) $row['line']) : null);

                if (! $itemId || ! $items->contains((int) $itemId)) {
                    throw new BusinessException('An item on this return is not on its invoice.');
                }

                $quantities[(int) $itemId] = ($quantities[(int) $itemId] ?? 0) + (int) $row['quantity'];
            }

            $accountId = ! empty($data['account_id']) ? (int) $data['account_id'] : null;

            if (in_array($data['method'], ['cash', 'bank', 'wallet'], true) && ! $live) {
                $usable = PaymentAccount::query()->active()->usableAt($sale->branch_id)->whereKey($accountId)->exists();

                if (! $usable) {
                    $drawer = $this->drawer($sale->branch_id);
                    $name = $accountId ? PaymentAccount::query()->whereKey($accountId)->value('account_name') : null;
                    $flags[] = $this->flag('account', ($name ?? 'The refund account').' could not pay this refund any more; it was paid from '.$drawer->account_name.'.');
                    $accountId = $drawer->id;
                }
            }

            return DB::transaction(function () use ($till, $data, $live, $sale, $quantities, $accountId, $flags) {
                $till = Till::query()->lockForUpdate()->findOrFail($till->id);
                [$number, $seq, $renumbered] = $this->number($till, (int) $data['seq'], 'return');

                if ($renumbered && ! $live) {
                    $flags[] = $this->flag('renumbered', 'The till printed '.$till->returnNumber((int) $data['seq']).". It was saved as {$number} because that number was already used.");
                }

                $return = $this->returns->create($sale, $quantities, $data['method'], $accountId, $data['reason'] ?? null, (bool) ($data['restock'] ?? true), [
                    'return_number' => $number,
                    'till_id' => $till->id,
                    'client_ref' => $data['ref'],
                    'created_by' => tenancy()->user()?->id,
                    'return_date' => $this->when($data['at'] ?? null),
                    'offline' => ! $live,
                    'review_flags' => $flags ?: null,
                ]);

                if (! $live && isset($data['total']) && abs((float) $return->total_amount - (float) $data['total']) > 0.009) {
                    $return->forceFill(['review_flags' => [...($return->review_flags ?? []), $this->flag('total', 'The till worked out '.money($data['total']).'; the server makes it '.money($return->total_amount).'.')]])->save();
                }

                $till->forceFill(['last_return_no' => max((int) $till->last_return_no, $seq)])->save();

                return $this->returnResult($data['ref'], $return) + ['seq' => $seq];
            }, 3);
        });
    }

    protected function returnResult(string $ref, SaleReturn $return, bool $duplicate = false): array
    {
        $this->saved['return'][$ref] = $return->id;

        return [
            'ref' => $ref,
            'ok' => true,
            'duplicate' => $duplicate,
            'id' => $return->id,
            'number' => $return->return_number,
            'flags' => $return->review_flags ?? [],
            'total' => (float) $return->total_amount,
            'refunded' => (float) $return->refunded_amount,
            'credit' => $return->isPendingExchange() ? $return->exchange_credit : 0.0,
            'pending_exchange' => $return->isPendingExchange(),
            'sale_id' => $return->sale_id,
        ];
    }

    /* Helpers ------------------------------------------------------------------ */

    /**
     * Run as the staff member who made the change on the till (their name on
     * the bill, their branch rights), when they belong to this shop and can
     * use the till's branch. Otherwise the signed-in user must be able to.
     */
    protected function asSeller(Till $till, array $data, callable $callback): mixed
    {
        $context = tenancy();
        $current = $context->user();
        $seller = ! empty($data['user_id']) ? User::query()->whereKey($data['user_id'])->first() : null;

        if (! $seller || ! $this->canUseBranch($seller, $till->branch_id)) {
            $seller = $current;
        }

        if (! $seller || ! $this->canUseBranch($seller, $till->branch_id)) {
            throw new BusinessException('You cannot sell at this branch.');
        }

        $context->setUser($seller);

        try {
            return $callback($seller);
        } finally {
            $context->setUser($current);
        }
    }

    protected function canUseBranch(User $user, int $branchId): bool
    {
        return $user->isActive() && ($user->isOwner() || (int) $user->branch_id === $branchId);
    }

    /**
     * The till's number for its next sale or return, unless another document
     * already has it (then the next free one).
     *
     * @return array{0: string, 1: int, 2: bool}
     */
    protected function number(Till $till, int $seq, string $kind): array
    {
        [$model, $column, $last] = $kind === 'sale'
            ? [Sale::class, 'invoice_number', 'last_sale_no']
            : [SaleReturn::class, 'return_number', 'last_return_no'];
        $format = fn (int $n) => $kind === 'sale' ? $till->invoiceNumber($n) : $till->returnNumber($n);

        $n = max(1, $seq);
        $renumbered = false;

        while ($model::query()->where($column, $format($n))->exists()) {
            $n = max($n + 1, (int) $till->{$last} + 1);
            $renumbered = true;
        }

        return [$format($n), $n, $renumbered];
    }

    /** When it happened on the till; never in the future. */
    protected function when(?string $at): Carbon
    {
        $time = $at ? rescue(fn () => Carbon::parse($at)->setTimezone(config('app.timezone')), null, false) : null;

        return $time && $time->lessThanOrEqualTo(now()) ? $time : now();
    }

    protected function flag(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
