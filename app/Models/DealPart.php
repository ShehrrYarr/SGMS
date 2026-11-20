<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One slot of a deal: "N pieces of any of these products / categories". */
class DealPart extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'deal_id', 'quantity', 'product_ids', 'category_ids', 'sort'];

    protected $attributes = ['quantity' => 1, 'sort' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'product_ids' => 'array',
            'category_ids' => 'array',
        ];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function matches(int $productId, ?int $categoryId): bool
    {
        return in_array($productId, array_map('intval', $this->product_ids ?? []), true)
            || ($categoryId !== null && in_array($categoryId, array_map('intval', $this->category_ids ?? []), true));
    }
}
