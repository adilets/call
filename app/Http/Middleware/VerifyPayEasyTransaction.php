<?php

namespace App\Http\Middleware;

use App\Models\Order;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Payment notifications from PayEasy only name an order and a PayEasy transaction id.
 * Any PayEasy merchant can create a transaction that notifies us (pp=cc) with any
 * order number, so before trusting a notification we ask PayEasy, with the order's
 * own client key, whether that transaction belongs to the client's site and what
 * its status is. A foreign transaction gets 404 there and is refused here.
 *
 * The status from PayEasy replaces the one in the notification.
 */
class VerifyPayEasyTransaction
{
    private const STATUS_MAP = [
        'paid' => 'CAPTURED',
        'partially_paid' => 'PARTIALLY_PAID',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $orderId = $request->input('orderId');
        $transactionId = $request->input('id');

        if (!ctype_digit((string) $orderId) || !ctype_digit((string) $transactionId)) {
            return $this->refuse($request, 'invalid_payload', 422);
        }

        $order = Order::query()->with('client')->find((int) $orderId);
        $client = $order?->client;
        $path = trim((string) ($client?->path ?? ''));
        $token = (string) ($client?->api_key ?: config('services.payeasy.token'));

        if (!$order || $path === '' || $token === '') {
            return $this->refuse($request, 'order_or_client_unknown', 422);
        }

        $url = rtrim((string) config('services.payeasy.base_url', 'https://payeasy.pro'), '/')
            . '/api/transactions/' . rawurlencode($path) . '/status/' . (int) $transactionId;

        try {
            $response = Http::withToken($token)->acceptJson()->timeout(15)->get($url);
        } catch (\Throwable $e) {
            Log::warning('PAYEASY_VERIFY_UNAVAILABLE', ['order_id' => $order->id, 'transaction_id' => $transactionId, 'error' => $e->getMessage()]);

            // PayEasy retries the notification later.
            return response()->json(['success' => false, 'message' => 'Verification unavailable.'], 503);
        }

        if (in_array($response->status(), [401, 403, 404], true)) {
            return $this->refuse($request, 'transaction_not_owned_' . $response->status(), 403, $order->id);
        }

        if (!$response->successful()) {
            Log::warning('PAYEASY_VERIFY_UNAVAILABLE', ['order_id' => $order->id, 'transaction_id' => $transactionId, 'http' => $response->status()]);

            return response()->json(['success' => false, 'message' => 'Verification unavailable.'], 503);
        }

        $remote = (string) $response->json('status');
        $status = self::STATUS_MAP[$remote] ?? null;

        if ($status === null) {
            return $this->refuse($request, 'transaction_not_paid_' . $remote, 409, $order->id);
        }

        // The card notification carries no status: it is only a "paid" event.
        if ($request->routeIs('webhooks.card') && $status !== 'CAPTURED') {
            return $this->refuse($request, 'card_not_fully_paid', 409, $order->id);
        }

        $request->merge(['status' => $status]);

        return $next($request);
    }

    private function refuse(Request $request, string $reason, int $code, ?int $orderId = null): Response
    {
        Log::warning('PAYEASY_WEBHOOK_REFUSED', [
            'reason' => $reason,
            'path' => $request->path(),
            'order_id' => $orderId ?? $request->input('orderId'),
            'transaction_id' => $request->input('id'),
            'payload_status' => $request->input('status'),
            'ip' => $request->ip(),
        ]);

        return response()->json(['success' => false, 'message' => 'Refused.'], $code);
    }
}
