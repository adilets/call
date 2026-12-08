<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * Records a Zelle/Venmo payment reported by PayEasy and sets the order status.
 *
 * "Paid" needs the USD received so far to cover the amount the payer was asked for
 * (same 90% tolerance as PayEasy), not just a CAPTURED flag from the notification.
 */
class UsdPaymentSettlement
{
    public const TOLERANCE = 0.9;

    public static function apply(Order $order, string $method, string $status, float $amount, string|int $reference): void
    {
        $order->payments()->create([
            'reference' => $reference,
            'provider' => $method,
            'method' => $method,
            'amount' => $amount,
            'currency' => 'USD',
        ]);

        $paidUsd = round((float) $order->payments()->where('currency', 'USD')->sum('amount'), 2);

        $order->pay_method = $method;
        $order->paid_amount = $paidUsd;
        $order->paid_currency = 'USD';

        $target = strtoupper((string) $order->expected_currency) === 'USD' && (float) $order->expected_amount > 0
            ? (float) $order->expected_amount
            : null;

        if ($status === 'PARTIALLY_PAID') {
            $order->status = OrderStatus::PartiallyPaid;
        } elseif ($status === 'CAPTURED') {
            if ($target === null || $paidUsd >= $target * self::TOLERANCE) {
                $order->status = OrderStatus::Paid;
            } else {
                Log::warning('ORDER_UNDERPAID_CAPTURE', [
                    'order_id' => $order->id,
                    'method' => $method,
                    'paid_usd' => $paidUsd,
                    'expected_usd' => $target,
                    'reference' => $reference,
                ]);
                $order->status = OrderStatus::PartiallyPaid;
            }
        }

        $order->save();
    }
}
