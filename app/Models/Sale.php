<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasBranchScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Sale extends Model
{
    use BelongsToTenant, HasBranchScope, HasFactory;

    protected $fillable = [
        'tenant_id', 'branch_id', 'customer_id', 'invoice_number', 'subtotal', 'discount', 'coupon_id', 'coupon_code', 'coupon_discount', 'tax', 'shipping_fee',
        'total_amount', 'paid_amount', 'due_amount', 'returned_amount', 'payment_status',
        'payment_method', 'channel', 'sale_date', 'notes', 'created_by',
        'till_id', 'client_ref', 'made_offline', 'review_flags', 'reviewed_at', 'reviewed_by',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'coupon_discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'due_amount' => 'decimal:2',
            'returned_amount' => 'decimal:2',
            'sale_date' => 'datetime',
            'made_offline' => 'boolean',
            'review_flags' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function till(): BelongsTo
    {
        return $this->belongsTo(Till::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Offline sales flagged at sync that nobody has checked yet. */
    public function scopeNeedsReview($query)
    {
        return $query->whereNotNull('review_flags')->whereNull('reviewed_at');
    }

    public function needsReview(): bool
    {
        return ! empty($this->review_flags) && $this->reviewed_at === null;
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CustomerLedger::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getCustomerNameAttribute(): string
    {
        return $this->customer?->name ?? 'Walk-in Customer';
    }

    public static function statusFor(float $total, float $paid): string
    {
        return match (true) {
            $total <= 0, $paid + 0.009 >= $total => 'paid',
            $paid <= 0 => 'unpaid',
            default => 'partial',
        };
    }

    /**
     * What a returned piece of each line is worth, as a multiplier on the
     * line's net unit price: the till discount is shared by every line, the
     * coupon only by lines outside deals (the only ones it discounted), and
     * tax follows. Delivery charges are not part of it. Over the whole bill
     * it adds up to total - delivery.
     *
     * @return array<int, float> sale_item_id => multiplier
     */
    public function returnFactors(): array
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        $subtotal = (float) $this->subtotal;
        $discount = (float) $this->discount;
        $coupon = min((float) $this->coupon_discount, $discount);
        $manual = $discount - $coupon;
        $eligible = (float) $items->whereNull('deal_id')->sum(fn ($item) => (float) $item->total_price);
        $base = $subtotal - $discount;
        $withTax = $base > 0 ? 1 + (float) $this->tax / $base : 0.0;

        return $items->mapWithKeys(function (SaleItem $item) use ($subtotal, $manual, $coupon, $eligible, $withTax) {
            $line = (float) $item->total_price;

            if ($line <= 0) {
                return [$item->id => 0.0];
            }

            $less = ($subtotal > 0 ? $manual * $line / $subtotal : 0)
                + ($item->deal_id === null && $eligible > 0 ? $coupon * $line / $eligible : 0);

            return [$item->id => max(0.0, ($line - $less) / $line) * $withTax];
        })->all();
    }
}
