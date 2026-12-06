<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Sale;
use App\Models\Till;
use App\Services\Pos\PosCatalog;
use App\Services\Pos\PosSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * JSON endpoints of the POS. The POS page keeps working with no internet
 * (pos-offline.js + pos-sw.js); these are what it talks to when it is online:
 * register the device as a till, download what it needs to sell offline,
 * and send what it sold.
 */
class PosController extends Controller
{
    /** Register this device as a till of the branch (or find its till). */
    public function till(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'device_id' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'device_label' => ['nullable', 'string', 'max:120'],
        ]);

        $branch = $this->branch((int) $data['branch_id']);

        $till = DB::transaction(function () use ($branch, $data) {
            $till = Till::query()->where('branch_id', $branch->id)->where('device_id', $data['device_id'])
                ->whereNull('retired_at')->first();

            if (! $till) {
                $number = (int) Till::query()->where('branch_id', $branch->id)->lockForUpdate()->max('number') + 1;
                $till = Till::create([
                    'branch_id' => $branch->id,
                    'number' => $number,
                    'device_id' => $data['device_id'],
                    'device_label' => $data['device_label'] ?? null,
                ]);
            }

            $till->forceFill(['last_seen_at' => now()])->save();

            return $till;
        });

        return response()->json(['till' => $till->load('branch')->payload()]);
    }

    /** Everything the till keeps on the device to sell offline. */
    public function data(Request $request, PosCatalog $catalog): JsonResponse
    {
        $till = $this->ownTill($request);
        $till->forceFill(['last_seen_at' => now()])->save();

        return response()->json([
            'till' => $till->load('branch')->payload(),
            ...$catalog->data($till->branch, $request->user('web'), [
                'products' => $request->query('products'),
                'customers' => $request->query('customers'),
                'sales_since' => $request->query('sales_since'),
            ]),
        ]);
    }

    /** Save customers, sales and returns made on the till, in order. */
    public function sync(Request $request, PosSync $sync): JsonResponse
    {
        $request->validate([
            'till_id' => ['required', 'integer'],
            'live' => ['boolean'],
            'ops' => ['required', 'array', 'min:1', 'max:50'],
            'ops.*' => ['array'],
        ]);

        $till = Till::query()->with('branch')->findOrFail($request->integer('till_id'));

        return response()->json([
            'results' => $sync->run($till, $request->input('ops'), $request->boolean('live')),
            'till' => $till->fresh('branch')->payload(),
        ]);
    }

    /** A barcode / SKU that is not in the downloaded catalogue. */
    public function lookup(Request $request, PosCatalog $catalog): JsonResponse
    {
        $till = $this->ownTill($request);

        return response()->json(['found' => $catalog->findByCode($till->branch_id, trim((string) $request->query('code', '')))]);
    }

    /** An invoice older than the sales kept on the device (for returns). */
    public function invoice(Request $request, PosCatalog $catalog): JsonResponse
    {
        $term = strtoupper(trim((string) $request->query('number', '')));

        if ($term === '') {
            return response()->json(['sale' => null]);
        }

        if (ctype_digit($term)) {
            $term = 'INV-'.str_pad($term, 6, '0', STR_PAD_LEFT);
        }

        $sale = Sale::query()->where('invoice_number', $term)
            ->with(['customer:id,name,phone', 'items.variant' => fn ($q) => $q->withTrashed()->with('product:id,name', 'color:id,name', 'size:id,code,name')])
            ->first();

        if (! $sale || ! tenancy()->canAccessBranch($sale->branch_id)) {
            return response()->json(['sale' => null]);
        }

        return response()->json(['sale' => $catalog->salePayload($sale)]);
    }

    protected function ownTill(Request $request): Till
    {
        $till = Till::query()->with('branch')->findOrFail($request->integer('till'));
        abort_unless(tenancy()->canAccessBranch($till->branch_id), 403, 'You cannot use this till.');

        return $till;
    }

    protected function branch(int $id): Branch
    {
        abort_unless(tenancy()->canAccessBranch($id), 403, 'You cannot sell at this branch.');

        return Branch::query()->findOrFail($id);
    }
}
