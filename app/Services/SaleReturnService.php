<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\PaymentAccount;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use Illuminate\Support\Facades\DB;

/**
 * Returns & exchanges against an invoice.
 *
 * The value of returned goods first clears any unpaid due on the invoice;
 * the remainder is refunded (cash/bank/wallet), credited to the customer
 * account (ledger) or held as exchange credit for a new POS sale.
 */
class SaleReturnService
{
    public function __construct(
        protected AccountService $accounts,
        protected InventoryService $inventory,
        protected LedgerService $ledger,
    ) {}

    /**
     * @param  array<int,int>  $quantities  sale_item_id => quantity to return
     * @param  array{return_number?:string, till_id?:int, client_ref?:string, created_by?:int, return_date?:mixed, offline?:bool, review_flags?:array|null}  $extra
     *         Set by the POS for returns made on a till (see PosSync).
     */
    public function create(Sale $sale, array $quantities, string $method, ?int $accountId = null, ?string $reason = null, bool $restock = true, array $extra = []): SaleReturn
    {
        $quantities = array_filter(array_map('intval', $quantities), fn ($q) => $q > 0);

        if (! $quantities) {
            throw new BusinessException('Select at least one item to return.');
        }

        if (! array_key_exists($method, SaleReturn::METHODS)) {
            throw new BusinessException('Invalid refund method.');
        }

        if ($method === 'ledger' && ! $sale->customer_id) {
            throw new BusinessException('Account credit is only available for registered customers.');
        }

        return DB::transaction(function () use ($sale, $quantities, $method, $accountId, $reason, $restock, $extra) {
            $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            $items = SaleItem::query()->where('sale_id', $sale->id)->whereIn('id', array_keys($quantities))->lockForUpdate()->get()->keyBy('id');
            $this->ensureWholeDeals($sale, $items, $quantities);

            // Each line's share of the till discount, the coupon (lines outside deals only) and tax; delivery excluded.
            $factors = $sale->returnFactors();
            $lines = [];
            $total = 0.0;

            foreach ($quantities as $itemId => $quantity) {
                $item = $items->get($itemId) ?? throw new BusinessException('Item does not belong to this invoice.');

                if ($quantity > $item->returnable_quantity) {
                    throw new BusinessException("Only {$item->returnable_quantity} unit(s) of an item can still be returned.");
                }

                $unit = round_money($item->net_unit_price * ($factors[$item->id] ?? 0));
                $lineTotal = round_money($unit * $quantity);
                $lines[] = compact('item', 'quantity', 'unit', 'lineTotal');
                $total += $lineTotal;
            }

            $total = round_money($total);

            // The last return of an invoice refunds exactly what is left of it, so
            // per-unit rounding never over-refunds (or strands) a few paisa.
            $stillReturnable = (int) SaleItem::query()->where('sale_id', $sale->id)->sum(DB::raw('quantity - returned_quantity'));

            if (array_sum($quantities) >= $stillReturnable && $lines) {
                $exact = round_money((float) $sale->total_amount - (float) $sale->shipping_fee - (float) $sale->returned_amount);
                $difference = round_money($exact - $total);

                if ($difference != 0.0 && abs($difference) < 1) {
                    $last = array_key_last($lines);
                    $lines[$last]['lineTotal'] = round_money($lines[$last]['lineTotal'] + $difference);
                    $total = $exact;
                }
            }

            $adjusted = round_money(min((float) $sale->due_amount, $total));
            $remaining = round_money($total - $adjusted);

            $account = null;

            if (in_array($method, ['cash', 'bank', 'wallet'], true) && $remaining > 0) {
                $account = PaymentAccount::usableOrFail($accountId, $sale->branch_id, 'Choose the account to refund from.');
            }

            $return = SaleReturn::create([
                'branch_id' => $sale->branch_id,
                'sale_id' => $sale->id,
                'customer_id' => $sale->customer_id,
                'return_number' => $extra['return_number'] ?? DocumentNumber::next('return'),
                'till_id' => $extra['till_id'] ?? null,
                'client_ref' => $extra['client_ref'] ?? null,
                'made_offline' => ! empty($extra['offline']),
                'review_flags' => ! empty($extra['review_flags']) ? array_values($extra['review_flags']) : null,
                'total_amount' => $total,
                'refund_method' => $method,
                'payment_account_id' => $account?->id,
                'adjusted_amount' => $adjusted,
                'refunded_amount' => 0,
                'status' => $method === 'exchange' && $remaining > 0 ? 'pending_exchange' : 'completed',
                'reason' => $reason,
                'return_date' => $extra['return_date'] ?? now(),
                'created_by' => $extra['created_by'] ?? auth('web')->id(),
            ]);

            foreach ($lines as $line) {
                $return->items()->create([
                    'tenant_id' => $return->tenant_id,
                    'sale_item_id' => $line['item']->id,
                    'product_variant_id' => $line['item']->product_variant_id,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit'],
                    'total_price' => $line['lineTotal'],
                    'restock' => $restock,
                ]);

                $line['item']->increment('returned_quantity', $line['quantity']);

                if ($restock) {
                    $this->inventory->adjust($sale->branch_id, $line['item']->product_variant_id, $line['quantity'], 'sale_return', 'sale_return', $return->id, (float) $line['item']->cost_price, 'Return '.$return->return_number);
                }
            }

            // 1) Clear the unpaid part of the invoice.
            if ($adjusted > 0 && $sale->customer_id) {
                $this->ledger->postCustomer($sale->customer_id, 'return', 0, $adjusted, [
                    'sale_id' => $sale->id,
                    'sale_return_id' => $return->id,
                    'reference_no' => $return->return_number,
                    'note' => 'Returned goods against '.$sale->invoice_number,
                ]);
            }

            // 2) Settle the remainder.
            $this->settle($return, $sale, $method, $remaining, $account);

            $netTotal = round_money((float) $sale->total_amount - (float) $sale->returned_amount - $total);
            $sale->forceFill([
                'returned_amount' => round_money((float) $sale->returned_amount + $total),
                'due_amount' => round_money(max(0, (float) $sale->due_amount - $adjusted)),
                'payment_status' => Sale::statusFor(max(0, $netTotal), (float) $sale->paid_amount),
            ])->save();

            return $return->fresh(['items.variant.product', 'sale', 'customer']);
        }, 3);
    }

    /** Turn an unused exchange credit into a refund or account credit. */
    public function settlePendingExchange(SaleReturn $return, string $method, ?int $accountId = null): SaleReturn
    {
        return DB::transaction(function () use ($return, $method, $accountId) {
            $return = SaleReturn::query()->lockForUpdate()->findOrFail($return->id);

            if (! $return->isPendingExchange()) {
                throw new BusinessException('This return is already settled.');
            }

            if (! in_array($method, ['cash', 'bank', 'wallet', 'ledger'], true)) {
                throw new BusinessException('Invalid refund method.');
            }

            if ($method === 'ledger' && ! $return->customer_id) {
                throw new BusinessException('Account credit is only available for registered customers.');
            }

            $account = $method === 'ledger' ? null : PaymentAccount::usableOrFail($accountId, $return->branch_id, 'Choose the account to refund from.');

            $this->settle($return, $return->sale, $method, $return->exchange_credit, $account);
            $return->forceFill(['status' => 'completed', 'refund_method' => $method, 'payment_account_id' => $account?->id])->save();

            return $return;
        }, 3);
    }

    /**
     * Pieces sold together in a deal (bundle, buy X get Y, multi-buy) come
     * back together: every piece of the deal group, all at once.
     *
     * @param  \Illuminate\Support\Collection<int, SaleItem>  $items
     * @param  array<int,int>  $quantities
     */
    protected function ensureWholeDeals(Sale $sale, $items, array $quantities): void
    {
        $groups = $items->whereNotNull('deal_group')->pluck('deal_group')->unique();

        if ($groups->isEmpty()) {
            return;
        }

        $members = SaleItem::query()->where('sale_id', $sale->id)->whereIn('deal_group', $groups)
            ->with('variant.product:id,name', 'variant.color:id,name', 'variant.size:id,code')->get();

        foreach ($members->groupBy('deal_group') as $group) {
            $whole = $group->every(fn (SaleItem $m) => $m->returnable_quantity > 0 && (int) ($quantities[$m->id] ?? 0) === (int) $m->returnable_quantity);

            if (! $whole) {
                $pieces = $group->map(fn (SaleItem $m) => $m->quantity.' × '.$m->variant?->label)->implode(', ');

                throw new BusinessException("\"{$group->first()->deal_name}\" was sold as a deal. Return all of it together: {$pieces}.");
            }
        }
    }

    protected function settle(SaleReturn $return, Sale $sale, string $method, float $amount, ?PaymentAccount $account): void
    {
        if ($amount <= 0 || $method === 'exchange') {
            return;
        }

        $attributes = [
            'sale_id' => $sale->id,
            'sale_return_id' => $return->id,
            'reference_no' => $return->return_number,
        ];

        if ($method === 'ledger') {
            $this->ledger->postCustomer($return->customer_id, 'return', 0, $amount, $attributes + ['note' => 'Return credited to account']);

            return;
        }

        $this->accounts->debit($account->id, $amount, 'sale_return', $return->id, 'Refund '.$return->return_number.' ('.$sale->invoice_number.')', $sale->branch_id);

        if ($return->customer_id) {
            // Show both sides on the customer statement: goods returned, money refunded.
            $this->ledger->postCustomer($return->customer_id, 'return', 0, $amount, $attributes + ['note' => 'Returned goods']);
            $this->ledger->postCustomer($return->customer_id, 'refund', $amount, 0, $attributes + ['payment_account_id' => $account->id, 'note' => 'Refunded via '.$account->account_name]);
        }

        $return->forceFill(['refunded_amount' => round_money((float) $return->refunded_amount + $amount)])->save();
    }
}
