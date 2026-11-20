<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shows a shopper's payment receipt to shop staff. Receipts are stored
 * privately; this route is the only way to open one. Staff tied to a branch
 * see new orders and the orders their branch ships.
 */
class OrderProofController extends Controller
{
    public function __invoke(Order $order): StreamedResponse
    {
        abort_unless(! $order->branch_id || tenancy()->canAccessBranch($order->branch_id), 403);

        $disk = $order->proofDisk();
        abort_unless($disk, 404);

        return Storage::disk($disk)->response($order->payment_proof, $order->order_number.'-receipt.'.pathinfo($order->payment_proof, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
    }
}
