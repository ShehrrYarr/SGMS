<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Deal;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/**
 * Works out which pieces of a bill or bag fall into which deal, and the
 * discount on each piece. Used by the POS (deals the cashier picked), the
 * online bag and checkout (every live online deal, best saving first).
 *
 * Each line is expanded into single pieces. Deals are applied greedily: the
 * deal that saves the most on the remaining pieces wins, its pieces are used
 * up, and the next deal is tried on what is left. Within a deal the most
 * expensive pieces are grouped first; in "buy X get Y" the cheapest pieces of
 * each group are the free ones.
 *
 * Output lines are the input lines split by deal: a line of 4 T-shirts in a
 * "buy 2 get 1" deal becomes 3 pieces in deal group 1 and 1 piece outside.
 * Pieces that share a deal group were sold together and return together.
 */
class DealEngine
{
    /** Live deals for a channel (online | pos), parts loaded. */
    public function liveDeals(string $channel): Collection
    {
        return Deal::query()->live()->on($channel)->with('parts')->orderBy('id')->get();
    }

    /**
     * @param  array<int, array{key?:mixed, variant_id:int, quantity:int, unit_price:float, eligible?:bool}>  $lines
     * @param  iterable<Deal>  $deals
     * @return array{
     *   lines: array<int, array{key:mixed, variant_id:int, quantity:int, unit_price:float, discount:float, deal_id:?int, deal_group:?int, deal_name:?string}>,
     *   applied: array<int, array{deal_id:int, name:string, offer:string, times:int, saving:float}>,
     *   saving: float
     * }
     */
    public function apply(array $lines, iterable $deals): array
    {
        $lines = array_values($lines);
        $units = $this->units($lines);
        $candidates = collect($deals)->keyBy('id');

        $taken = [];       // unit id => [deal_id, group, discount]
        $applied = [];
        $groupNo = 0;

        while ($candidates->isNotEmpty() && count($taken) < count($units)) {
            $free = array_diff_key($units, $taken);
            $best = null;

            foreach ($candidates as $deal) {
                $plan = $this->plan($deal, $free);

                if ($plan['saving'] > 0.009 && (! $best || $plan['saving'] > $best['plan']['saving'] + 0.009)) {
                    $best = ['deal' => $deal, 'plan' => $plan];
                }
            }

            if (! $best) {
                break;
            }

            $deal = $best['deal'];

            foreach ($best['plan']['groups'] as $group) {
                $number = $deal->bindsItems() ? ++$groupNo : null;

                foreach ($group as $unitId => $discount) {
                    $taken[$unitId] = [$deal->id, $number, $discount];
                }
            }

            $applied[] = [
                'deal_id' => $deal->id,
                'name' => $deal->name,
                'offer' => $deal->offer,
                'times' => count($best['plan']['groups']),
                'saving' => round_money($best['plan']['saving']),
            ];
            $candidates->forget($deal->id);
        }

        return [
            'lines' => $this->split($lines, $units, $taken, collect($deals)->keyBy('id')),
            'applied' => $applied,
            'saving' => round_money(array_sum(array_column($applied, 'saving'))),
        ];
    }

    /**
     * Sale lines for one set of a deal picked piece by piece at the POS.
     * $variantIds follow Deal::slots(); every piece is sold at its retail
     * price and the deal's saving is shared out like apply() does (in buy X
     * get Y the cheapest pieces are free). Pieces of one set share $group.
     *
     * @param  array<int, int>  $variantIds
     * @return array<int, array{key:mixed, variant_id:int, quantity:int, unit_price:float, discount:float, deal_id:int, deal_group:int, deal_name:string}>
     */
    public function set(Deal $deal, array $variantIds, int $group): array
    {
        $slots = $deal->slots();
        $variantIds = array_values(array_map('intval', $variantIds));

        if (! $deal->isSet() || ! $slots || count($variantIds) !== count($slots)) {
            throw new BusinessException("Pick every piece of \"{$deal->name}\" ({$this->pieces(count($slots))}).");
        }

        $variants = ProductVariant::query()->with('product:id,name,category_id')->whereIn('id', $variantIds)->get()->keyBy('id');
        $units = [];

        foreach ($variantIds as $i => $id) {
            $variant = $variants->get($id) ?? throw new BusinessException('An item in the deal no longer exists.');

            if (! $slots[$i]->matches((int) $variant->product_id, $variant->product->category_id ? (int) $variant->product->category_id : null)) {
                throw new BusinessException("{$variant->label} is not part of \"{$deal->name}\".");
            }

            $units[$i] = ['variant' => $id, 'price' => round_money($variant->retail_price)];
        }

        if ($deal->type === 'bxgy') {
            $sorted = $this->sorted($units);
            $discounts = array_map(fn () => 0.0, $units);

            foreach (array_slice($sorted, -$deal->get_qty, null, true) as $i => $unit) {
                $discounts[$i] = $unit['price'];
            }
        } else {
            $saving = max(0.0, array_sum(array_column($units, 'price')) - (float) $deal->price);
            $discounts = $this->spread($units, $saving);
        }

        // One line per colour/size in the set.
        $lines = [];

        foreach ($units as $i => $unit) {
            $line = &$lines[$unit['variant']];
            $line ??= ['key' => $unit['variant'], 'variant_id' => $unit['variant'], 'quantity' => 0, 'unit_price' => $unit['price'], 'discount' => 0.0,
                'deal_id' => $deal->id, 'deal_group' => $group, 'deal_name' => $deal->name];
            $line['quantity']++;
            $line['discount'] = round_money($line['discount'] + $discounts[$i]);
            unset($line);
        }

        return array_values($lines);
    }

    protected function pieces(int $count): string
    {
        return $count === 1 ? '1 piece' : "{$count} pieces";
    }

    /**
     * What each deal would save on these lines on its own (POS deal picker).
     *
     * @return array<int, array{deal_id:int, saving:float, times:int}>
     */
    public function preview(array $lines, iterable $deals): array
    {
        $units = $this->units(array_values($lines));
        $result = [];

        foreach ($deals as $deal) {
            $plan = $this->plan($deal, $units);
            $result[$deal->id] = ['deal_id' => $deal->id, 'saving' => round_money($plan['saving']), 'times' => count($plan['groups'])];
        }

        return $result;
    }

    /* ------------------------------------------------------------------ */

    /** @return array<int, array{line:int, price:float, product:int, category:?int}> */
    protected function units(array $lines): array
    {
        $variants = ProductVariant::withTrashed()->with('product:id,category_id')
            ->whereIn('id', array_column($lines, 'variant_id'))->get(['id', 'product_id'])->keyBy('id');

        $units = [];
        $id = 0;

        foreach ($lines as $index => $line) {
            $variant = $variants->get((int) $line['variant_id']);

            if (! $variant || ! $variant->product || ($line['eligible'] ?? true) === false) {
                continue;
            }

            for ($i = 0; $i < (int) $line['quantity']; $i++) {
                $units[$id++] = [
                    'line' => $index,
                    'price' => round_money($line['unit_price']),
                    'product' => (int) $variant->product_id,
                    'category' => $variant->product->category_id ? (int) $variant->product->category_id : null,
                ];
            }
        }

        return $units;
    }

    /**
     * Groups this deal would form from the free pieces, each group mapping
     * unit id => discount on that piece.
     *
     * @return array{groups: array<int, array<int, float>>, saving: float}
     */
    protected function plan(Deal $deal, array $free): array
    {
        $parts = $deal->parts;
        $max = $deal->max_per_bill ?: PHP_INT_MAX;
        $groups = [];

        if ($parts->isEmpty()) {
            return ['groups' => [], 'saving' => 0.0];
        }

        $matching = fn ($part, array $pool) => $this->sorted(array_filter($pool, fn ($u) => $part->matches($u['product'], $u['category'])));

        switch ($deal->type) {
            case 'discount':
                foreach ($matching($parts->first(), $free) as $unitId => $unit) {
                    if (count($groups) >= $max) {
                        break;
                    }

                    $off = $deal->discount_type === 'percent'
                        ? round_money($unit['price'] * min(100, (float) $deal->discount_value) / 100)
                        : min($unit['price'], round_money($deal->discount_value));

                    if ($off > 0) {
                        $groups[] = [$unitId => $off];
                    }
                }
                break;

            case 'multibuy':
            case 'bxgy':
                $size = $deal->type === 'bxgy' ? (int) $deal->buy_qty + (int) $deal->get_qty : (int) $deal->buy_qty;
                $pool = $matching($parts->first(), $free);

                if ($size < 1 || ($deal->type === 'bxgy' && ((int) $deal->buy_qty < 1 || (int) $deal->get_qty < 1))) {
                    break;
                }

                foreach (array_chunk($pool, $size, true) as $chunk) {
                    if (count($chunk) < $size || count($groups) >= $max) {
                        break;
                    }

                    if ($deal->type === 'bxgy') {
                        // The cheapest pieces of the group are free.
                        $group = array_map(fn () => 0.0, $chunk);
                        foreach (array_slice($chunk, -$deal->get_qty, null, true) as $unitId => $unit) {
                            $group[$unitId] = $unit['price'];
                        }
                    } else {
                        $group = $this->spread($chunk, array_sum(array_column($chunk, 'price')) - (float) $deal->price);
                    }

                    if (array_sum($group) <= 0.009) {
                        break;
                    }

                    $groups[] = $group;
                }
                break;

            case 'bundle':
                // The part with the fewest candidates picks first, so overlapping
                // parts (a product that is also in a listed category) fill up.
                $order = $parts->sortBy(fn ($part) => count($matching($part, $free)))->values();

                while (count($groups) < $max) {
                    $chosen = [];

                    foreach ($order as $part) {
                        $pool = array_diff_key($matching($part, $free), $chosen);

                        if (count($pool) < $part->quantity) {
                            break 2;
                        }

                        $chosen += array_slice($pool, 0, $part->quantity, true);
                    }

                    $saving = array_sum(array_column($chosen, 'price')) - (float) $deal->price;

                    if ($saving <= 0.009) {
                        break;
                    }

                    $groups[] = $this->spread($chosen, $saving);
                    $free = array_diff_key($free, $chosen);
                }
                break;
        }

        return ['groups' => $groups, 'saving' => round_money(array_sum(array_map('array_sum', $groups)))];
    }

    /** Most expensive first; ties keep their order. */
    protected function sorted(array $units): array
    {
        uksort($units, fn ($a, $b) => [$units[$b]['price'], $a] <=> [$units[$a]['price'], $b]);

        return $units;
    }

    /** Share a group's saving over its pieces by price; the last piece takes the rounding. */
    protected function spread(array $units, float $saving): array
    {
        $saving = round_money($saving);
        $total = array_sum(array_column($units, 'price'));
        $shares = [];
        $given = 0.0;
        $last = array_key_last($units);

        foreach ($units as $unitId => $unit) {
            $share = $unitId === $last
                ? round_money($saving - $given)
                : ($total > 0 ? round_money($saving * $unit['price'] / $total) : 0.0);
            $shares[$unitId] = max(0.0, min($unit['price'], $share));
            $given = round_money($given + $shares[$unitId]);
        }

        return $shares;
    }

    /** Rebuild the lines, split by deal and group, with the discount on each part. */
    protected function split(array $lines, array $units, array $taken, Collection $deals): array
    {
        $out = [];

        foreach ($lines as $index => $line) {
            $buckets = [];

            foreach ($units as $unitId => $unit) {
                if ($unit['line'] !== $index || ! isset($taken[$unitId])) {
                    continue;
                }

                [$dealId, $group, $discount] = $taken[$unitId];
                $bucket = $dealId.'-'.($group ?? 'x');
                $buckets[$bucket] ??= ['deal_id' => $dealId, 'deal_group' => $group, 'quantity' => 0, 'discount' => 0.0];
                $buckets[$bucket]['quantity']++;
                $buckets[$bucket]['discount'] = round_money($buckets[$bucket]['discount'] + $discount);
            }

            $inDeals = array_sum(array_column($buckets, 'quantity'));
            $base = [
                'key' => $line['key'] ?? $index,
                'variant_id' => (int) $line['variant_id'],
                'unit_price' => round_money($line['unit_price']),
            ];

            if ((int) $line['quantity'] - $inDeals > 0) {
                $out[] = $base + [
                    'quantity' => (int) $line['quantity'] - $inDeals,
                    'discount' => round_money($line['discount'] ?? 0),
                    'deal_id' => null, 'deal_group' => null, 'deal_name' => null,
                ];
            }

            foreach ($buckets as $bucket) {
                $out[] = $base + [
                    'quantity' => $bucket['quantity'],
                    'discount' => $bucket['discount'],
                    'deal_id' => $bucket['deal_id'],
                    'deal_group' => $bucket['deal_group'],
                    'deal_name' => $deals->get($bucket['deal_id'])?->name,
                ];
            }
        }

        return $out;
    }
}
