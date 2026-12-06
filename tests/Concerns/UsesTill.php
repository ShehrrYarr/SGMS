<?php

namespace Tests\Concerns;

use App\Models\Till;
use Illuminate\Support\Str;

/**
 * Ring things up the way the POS does: as a till sending changes to
 * /app/pos/sync, live (online, checked like any checkout) or offline.
 */
trait UsesTill
{
    protected ?Till $testTill = null;

    protected int $tillSales = 0;

    protected int $tillReturns = 0;

    protected function till(?int $branchId = null): Till
    {
        $branchId ??= $this->main->id;

        if ($this->testTill?->branch_id !== $branchId) {
            $this->testTill = Till::create([
                'branch_id' => $branchId,
                'number' => (int) Till::query()->where('branch_id', $branchId)->max('number') + 1,
                'device_id' => 'test-device-'.Str::random(12),
            ]);
            $this->tillSales = 0;
            $this->tillReturns = 0;
        }

        return $this->testTill;
    }

    /** Send changes made on the till; returns one result per change. */
    protected function sendToTill(array $ops, bool $live): array
    {
        $response = $this->postJson(route('app.pos.sync'), ['till_id' => $this->till()->id, 'live' => $live, 'ops' => $ops]);
        $response->assertOk();

        return $response->json('results');
    }

    /** A sale op: ['items' => ..., 'deal_sets' => ..., 'payments' => ...] (live) or ['lines' => ...] (offline). */
    protected function saleOp(array $payload): array
    {
        return ['kind' => 'sale', 'ref' => (string) Str::uuid(), 'seq' => ++$this->tillSales, 'user_id' => auth('web')->id()] + $payload;
    }

    protected function returnOp(array $payload): array
    {
        return ['kind' => 'return', 'ref' => (string) Str::uuid(), 'seq' => ++$this->tillReturns, 'user_id' => auth('web')->id()] + $payload;
    }

    /** Online POS checkout (the cashier waits for the server). */
    protected function posCheckout(array $payload): array
    {
        return $this->sendToTill([$this->saleOp($payload)], live: true)[0];
    }
}
