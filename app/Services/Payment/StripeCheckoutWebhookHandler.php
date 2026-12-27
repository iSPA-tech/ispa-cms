<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use Cms\Core\Contracts\WebhookHandler;
use Cms\Core\Facades\CMSLogger;
use Cms\Ecommerce\Models\Order;
use Cms\Ecommerce\Models\OrderPayment;
use Cms\Ecommerce\Services\Order\OrderInventorySettlementManager;
use Illuminate\Support\Facades\DB;

/**
 * Books a paid Stripe checkout session on its shop order (event `checkout.session.completed`).
 *
 * Runs from the webhook inbox, possibly more than once for one event: a repeat changes nothing, and a stock settlement
 * that failed is tried again. It lives in the app next to {@see \App\Http\Controllers\Webhook\StripeWebhookController}
 * because Ecommerce may be absent; nothing resolves this class before the controller has checked for that module.
 */
final class StripeCheckoutWebhookHandler implements WebhookHandler
{
    /** Inbox provider key of the shop's Stripe events. */
    public const PROVIDER = 'ecommerce.stripe';

    /** Payment states of an order whose money already arrived; a late event must not turn them back into `paid`. */
    private const MONEY_ARRIVED = [
        PaymentStatusEnum::PAYMENT_PAID->value,
        PaymentStatusEnum::PAYMENT_PARTIALLY_REFUNDED->value,
        PaymentStatusEnum::PAYMENT_REFUNDED->value,
    ];

    /**
     * @param array<string, mixed> $payload `order_id`, `session_id` and `amount_total` (smallest currency unit).
     */
    public function handle(array $payload): void
    {
        $order = DB::transaction(function () use ($payload): ?Order {
            $order = Order::query()->lockForUpdate()->find((int) ($payload['order_id'] ?? 0));

            return $order === null ? null : $this->book($order, (string) ($payload['session_id'] ?? ''), ((int) ($payload['amount_total'] ?? 0)) / 100);
        });

        if ($order === null) {
            CMSLogger::warning(['message' => 'Stripe event names an order that does not exist', 'order_id' => $payload['order_id'] ?? null]);

            return;
        }

        // After the commit: the money stays booked when the stock cannot be deducted. The exception marks the receipt
        // failed and makes Stripe send the event again, which then only settles.
        if ($order->inventory_settled_at === null
            && $order->payment_status === PaymentStatusEnum::PAYMENT_PAID->value
            && $order->order_status !== OrderStatusEnum::ORDER_CANCELED->value) {
            app(OrderInventorySettlementManager::class)->settlePaidOrder($order);
        }
    }

    /**
     * Mark the payment of this session paid, and the order too unless its money arrived before.
     */
    private function book(Order $order, string $sessionId, float $amount): Order
    {
        /** @var OrderPayment|null $payment A row without a session id is one whose session was never saved. */
        $payment = $order->payments()->where('transaction_id', $sessionId)->first()
            ?? $order->payments()->whereNull('transaction_id')->first();
        $orderWasPaid = in_array($order->payment_status, self::MONEY_ARRIVED, true);
        $paymentWasPaid = $payment !== null && in_array($payment->status, self::MONEY_ARRIVED, true);

        if ($payment !== null && ! $paymentWasPaid) {
            $payment->forceFill(['status' => PaymentStatusEnum::PAYMENT_PAID->value, 'amount' => $amount])->save();
        }

        if (! $orderWasPaid) {
            // Seeded enumerate keys: the status columns have a foreign key to enumerates on MySQL/MariaDB.
            $order->forceFill([
                'order_status' => OrderStatusEnum::ORDER_PROCESSING->value,
                'payment_status' => PaymentStatusEnum::PAYMENT_PAID->value,
                'total_paid' => $amount,
            ])->save();
        } elseif (! $paymentWasPaid) {
            CMSLogger::warning([
                'message' => 'A second Stripe payment arrived for an order that is already paid; it may need a refund',
                'order_id' => $order->id,
                'order_payment_id' => $payment?->id,
            ]);
        }

        return $order;
    }
}
