<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A promotion that works in the online store, at the POS, or both.
 *
 *   bundle    one piece (or more) from each part for a fixed price
 *             e.g. any Polo + any Jeans for Rs. 2,999
 *   bxgy      buy X, get Y free; the cheapest pieces of each group are free
 *   multibuy  any N pieces for a fixed price, e.g. any 3 T-shirts for Rs. 2,500
 *   discount  percent or amount off every matching piece
 *
 * Parts list products and/or categories. Every type except bundle has one
 * part. The DealEngine does the matching and the money.
 */
class Deal extends Model
{
    use BelongsToTenant;

    public const TYPES = [
        'bundle' => 'Bundle at a fixed price',
        'bxgy' => 'Buy X, get Y free',
        'multibuy' => 'Multi-buy price',
        'discount' => 'Percent or amount off',
    ];

    public const CHANNELS = ['both' => 'Online store and POS', 'online' => 'Online store only', 'pos' => 'POS only'];

    protected $fillable = [
        'tenant_id', 'name', 'type', 'channel', 'price', 'buy_qty', 'get_qty', 'discount_type', 'discount_value',
        'max_per_bill', 'starts_at', 'expires_at', 'is_active', 'created_by', 'updated_by',
    ];

    protected $attributes = ['channel' => 'both', 'is_active' => true];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'buy_qty' => 'integer',
            'get_qty' => 'integer',
            'max_per_bill' => 'integer',
            'starts_at' => 'date',
            'expires_at' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function parts(): HasMany
    {
        return $this->hasMany(DealPart::class)->orderBy('sort')->orderBy('id');
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Switched on and inside its dates today. */
    public function scopeLive(Builder $query): Builder
    {
        $today = today()->toDateString();

        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $today))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $today));
    }

    /** @param  string  $channel  online | pos */
    public function scopeOn(Builder $query, string $channel): Builder
    {
        return $query->whereIn('channel', ['both', $channel]);
    }

    public function worksOn(string $channel): bool
    {
        return $this->channel === 'both' || $this->channel === $channel;
    }

    public function isLive(): bool
    {
        return $this->is_active
            && (! $this->starts_at || ! $this->starts_at->isFuture())
            && (! $this->expires_at || ! $this->expires_at->copy()->endOfDay()->isPast());
    }

    /** Pieces sold in a deal can only be returned together (except per-piece discounts). */
    public function bindsItems(): bool
    {
        return $this->type !== 'discount';
    }

    /**
     * Sold as a set (a card at the POS) rather than a price cut that applies
     * to single pieces by itself.
     */
    public function isSet(): bool
    {
        return $this->type !== 'discount';
    }

    /**
     * One part per piece of a set, in the order the cashier picks them:
     * a bundle repeats each part by its quantity, buy X get Y has X + Y
     * pieces and a multi-buy has its N pieces.
     *
     * @return array<int, DealPart>
     */
    public function slots(): array
    {
        $parts = $this->relationLoaded('parts') ? $this->parts : $this->parts()->get();

        return match ($this->type) {
            'bundle' => $parts->flatMap(fn (DealPart $part) => array_fill(0, max(1, $part->quantity), $part))->values()->all(),
            'bxgy' => $parts->isEmpty() ? [] : array_fill(0, max(1, (int) $this->buy_qty + (int) $this->get_qty), $parts->first()),
            'multibuy' => $parts->isEmpty() ? [] : array_fill(0, max(1, (int) $this->buy_qty), $parts->first()),
            default => [],
        };
    }

    /** Products a part covers, categories expanded. */
    public static function partProductIds(DealPart $part): array
    {
        $ids = array_map('intval', $part->product_ids ?? []);
        $categories = array_map('intval', $part->category_ids ?? []);

        if ($categories) {
            $ids = array_merge($ids, Product::query()->whereIn('category_id', $categories)->pluck('id')->all());
        }

        return array_values(array_unique($ids));
    }

    /** Short offer text, e.g. "Buy 2, get 1 free". */
    public function getOfferAttribute(): string
    {
        $price = fn ($v) => money($v, decimals: 0);

        return match ($this->type) {
            'bundle' => 'Bundle for '.$price($this->price),
            'bxgy' => "Buy {$this->buy_qty}, get {$this->get_qty} free",
            'multibuy' => "Any {$this->buy_qty} for ".$price($this->price),
            'discount' => $this->discount_type === 'percent'
                ? rtrim(rtrim(number_format((float) $this->discount_value, 2), '0'), '.').'% off'
                : $price($this->discount_value).' off each',
            default => $this->name,
        };
    }

    /** Ids of every product a part (or the whole deal) applies to, categories expanded. */
    public function productIds(): Collection
    {
        $parts = $this->relationLoaded('parts') ? $this->parts : $this->parts()->get();
        $ids = $parts->flatMap(fn (DealPart $p) => $p->product_ids ?? []);
        $categories = $parts->flatMap(fn (DealPart $p) => $p->category_ids ?? [])->unique()->values();

        if ($categories->isNotEmpty()) {
            $ids = $ids->merge(Product::query()->whereIn('category_id', $categories)->pluck('id'));
        }

        return $ids->map(fn ($id) => (int) $id)->unique()->values();
    }
}
