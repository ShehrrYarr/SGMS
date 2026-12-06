<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A device that runs the POS at a branch. Registered by itself the first time
 * the POS opens on a device; the owner can rename or retire it. Every sale
 * and return made on a till uses the till's own number series, so a till
 * can number its bills while it is offline:
 *
 *   MAIN-T2-00042   sale 42 of till 2 at branch MAIN
 *   MAIN-T2-R00007  return 7 of the same till
 */
class Till extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'number', 'name', 'device_id', 'device_label',
        'last_sale_no', 'last_return_no', 'last_seen_at', 'last_synced_at', 'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    public function getLabelAttribute(): string
    {
        return $this->name ?: 'Till '.$this->number;
    }

    /** "Chrome on Windows" from the browser string the device sent. */
    public function getDeviceNameAttribute(): string
    {
        $agent = (string) $this->device_label;

        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => null,
        };

        $system = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') => 'Mac',
            str_contains($agent, 'CrOS') => 'Chromebook',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return match (true) {
            $browser && $system => "{$browser} on {$system}",
            (bool) ($browser ?: $system) => $browser ?: $system,
            default => 'Device',
        };
    }

    /** "MAIN-T2": branch code + till number, the start of every number this till gives out. */
    public function prefix(): string
    {
        $code = Str::upper(preg_replace('/[^A-Za-z0-9]/', '', (string) $this->branch?->code)) ?: 'B'.$this->branch_id;

        return $code.'-T'.$this->number;
    }

    public function invoiceNumber(int $sequence): string
    {
        return $this->prefix().'-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }

    public function returnNumber(int $sequence): string
    {
        return $this->prefix().'-R'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }

    /** What the POS keeps about its till. */
    public function payload(): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'number' => $this->number,
            'label' => $this->label,
            'prefix' => $this->prefix(),
            'last_sale_no' => (int) $this->last_sale_no,
            'last_return_no' => (int) $this->last_return_no,
            'retired' => $this->isRetired(),
        ];
    }
}
