<?php

namespace App\Models;

use App\Exceptions\BusinessException;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coupon extends Model
{
    use BelongsToTenant;

    public const TYPES = ['percent' => 'Percentage', 'fixed' => 'Fixed amount'];

    /** Where a code can be used. */
    public const CHANNELS = ['both' => 'Online store and POS', 'online' => 'Online store only', 'pos' => 'POS only'];

    protected $fillable = [
        'tenant_id', 'code', 'type', 'channel', 'value', 'min_order', 'max_discount',
        'starts_at', 'expires_at', 'usage_limit', 'used_count', 'is_active', 'created_by', 'updated_by',
    ];

    protected $attributes = ['type' => 'percent', 'channel' => 'both', 'min_order' => 0, 'used_count' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'min_order' => 'decimal:2',
            'max_discount' => 'decimal:2',
            'starts_at' => 'date',
            'expires_at' => 'date',
            'usage_limit' => 'integer',
            'used_count' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (Coupon $coupon) => $coupon->code = strtoupper(trim($coupon->code)));
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @param  string  $channel  online | pos */
    public function worksOn(string $channel): bool
    {
        return $this->channel === 'both' || $this->channel === $channel;
    }

    /** Why the code can't be used on this subtotal, or null when it can. */
    public function problemFor(float $subtotal, ?string $channel = null): ?string
    {
        return match (true) {
            ! $this->is_active => 'This code is no longer active.',
            $channel !== null && ! $this->worksOn($channel) => $channel === 'pos' ? 'This code only works in the online store.' : 'This code only works in our shops.',
            $this->starts_at && $this->starts_at->isFuture() => 'This code is not active yet.',
            $this->expires_at && $this->expires_at->copy()->endOfDay()->isPast() => 'This code has expired.',
            $this->usage_limit !== null && $this->used_count >= $this->usage_limit => 'This code has reached its usage limit.',
            $subtotal + 0.009 < (float) $this->min_order => 'Spend '.money($this->min_order).' or more to use this code.',
            default => null,
        };
    }

    /**
     * Discount this code gives on a bill. The whole bill must qualify (dates,
     * limits, minimum spend), but only items outside deals are discounted.
     *
     * @param  float  $subtotal  bill value after deals
     * @param  float  $eligible  value of the items that are not in a deal
     */
    public function quote(float $subtotal, float $eligible, string $channel): float
    {
        if ($problem = $this->problemFor($subtotal, $channel)) {
            throw new BusinessException($problem);
        }

        $discount = $this->discountFor(max(0, $eligible));

        if ($discount <= 0) {
            throw new BusinessException('This code does not apply to items that are already in a deal.');
        }

        return $discount;
    }

    public function discountFor(float $subtotal): float
    {
        // Percentage discounts are rounded down to whole rupees.
        $discount = $this->type === 'percent'
            ? floor($subtotal * (float) $this->value / 100)
            : (float) $this->value;

        if ($this->max_discount !== null && (float) $this->max_discount > 0) {
            $discount = min($discount, (float) $this->max_discount);
        }

        return round_money(min($subtotal, max(0, $discount)));
    }

    /** "15% off" / "Rs. 500.00 off" */
    public function getLabelAttribute(): string
    {
        return $this->type === 'percent'
            ? rtrim(rtrim(number_format((float) $this->value, 2), '0'), '.').'% off'
            : money($this->value, decimals: 0).' off';
    }
}
