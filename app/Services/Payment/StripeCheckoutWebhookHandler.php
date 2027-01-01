<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use Cms\Core\Contracts\WebhookHandler;
use Cms\Core\Facades\CMSLogger;
use Cms\Core\Services\Webhooks\WebhookInbox;
use Cms\Ecommerce\Models\Order;
use Cms\Ecommerce\Models\OrderPayment;
use Cms\Ecommerce\Services\Order\OrderInventorySettlementManager;
use Cms\Ecommerce\Services\Order\OrderStockRecovery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Books what Stripe says about a checkout session on its shop order: `checkout.session.completed` and, for payment methods
 * whose money comes later, `checkout.session.async_payment_succeeded` and `checkout.session.async_payment_failed`.
 *
 * The order is paid only when Stripe says `paid`, in the currency of the order and in exactly the amount that was still
 * open. Other money that has arrived is booked on its payment row only and waits for a person. So does a status that says
 * neither `paid` nor `unpaid`, but its payment row stays unpaid: nothing says that money has arrived.
 *
 * Runs from the webhook inbox, possibly more than once for one event, and for a completed session that a checkout has read
 * at Stripe itself: a repeat books nothing, and a stock settlement that failed is tried again. It lives in the app next to {@see \App\Http\Controllers\Webhook\StripeWebhookController}
 * because Ecommerce may be absent; nothing resolves this class before the controller has checked for that module.
 */
final class StripeCheckoutWebhookHandler implements WebhookHandler
{
    /** Inbox provider key of the shop's Stripe events. */
    public const PROVIDER = 'ecommerce.stripe';

    /** States of a payment whose money already arrived; a late event must not turn them back into `paid`. */
    private const MONEY_ARRIVED = [
        PaymentStatusEnum::PAYMENT_PAID->value,
        PaymentStatusEnum::PAYMENT_PARTIALLY_REFUNDED->value,
        PaymentStatusEnum::PAYMENT_REFUNDED->value,
    ];

    /**
     * What {@see handle()} needs to know about a session. The session comes from a signed event, or was read at Stripe with
     * the secret key of the shop; never from a browser.
     *
     * @return array<string, mixed>
     */
    public static function payload(string $type, object $session): array
    {
        return [
            'type' => $type,
            'order_id' => (int) ($session->metadata->order_id ?? 0),
            'session_id' => (string) $session->id,
            'amount_total' => (int) $session->amount_total,
            'currency' => $session->currency ?? null,
            'payment_status' => $session->payment_status ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $payload `type`, `order_id`, `session_id`, `amount_total` (in the unit of Stripe),
     *                                      `currency` and `payment_status`. An event that an earlier version has stored
     *                                      lacks the type, the currency and the payment status.
     */
    public function handle(array $payload): void
    {
        $sessionId = (string) ($payload['session_id'] ?? '');
        $reason = null;
        $order = DB::transaction(function () use ($payload, $sessionId, &$reason): ?Order {
            // Also a deleted order: its money has arrived all the same.
            $order = Order::withTrashed()->lockForUpdate()->find((int) ($payload['order_id'] ?? 0));
            $reason = $order === null ? null : $this->book($order, $sessionId, $payload);

            return $order;
        }, 3);

        if ($order === null) {
            CMSLogger::warning(['message' => 'Stripe event names an order that does not exist', 'order_id' => $payload['order_id'] ?? null]);

            return;
        }
        if ($reason !== null) {
            CMSLogger::warning(['message' => 'A Stripe payment arrived for an order that cannot take it; a person has to look at it', 'order_id' => $order->id, 'reason' => $reason]);
        }

        // After the commit: the money stays booked when the stock cannot be deducted. An exception marks the receipt failed
        // and makes Stripe send the event again; an order without its goods is also in the list of OrderStockRecovery.
        if ($this->waitsForStock($order)) {
            app(OrderInventorySettlementManager::class)->settlePaidOrder($order);
        }
    }

    /**
     * Mark the payment of this session paid, and the order too unless its money arrived before or does not match.
     *
     * A cancelled or deleted order stays as it is, and so does one that was paid already: the payment is booked and waits
     * for a person, who decides whether it is given back. A payment that is booked already changes nothing, except when
     * the attempt that booked it failed before its order was in the list of the stock recovery: it is put there now.
     *
     * @param array<string, mixed> $payload See {@see handle()}.
     *
     * @return string|null Why a person has to look at the payment.
     */
    private function book(Order $order, string $sessionId, array $payload): ?string
    {
        $received = (int) ($payload['amount_total'] ?? 0);
        $currency = strtoupper((string) ($payload['currency'] ?? ''));
        $payment = $this->payment($order, $sessionId, $received, $currency);
        if (in_array($payment->status, self::MONEY_ARRIVED, true)) {
            if ($payment->isDirty()) {
                $payment->save();
            }
            if ($order->overdue_at === null && $payment->review_reason === null && app(WebhookInbox::class)->repeatsUnfinished()) {
                $this->rememberStock($order);
            }

            return null;
        }

        // No money yet: only the state of the payment row changes, never what the order has been paid.
        $failed = ($payload['type'] ?? null) === 'checkout.session.async_payment_failed';
        $status = $payload['payment_status'] ?? null;
        if ($failed || $status === 'unpaid') {
            // `complete` keeps the shop from opening a second session next to one whose money is on its way.
            $payment->forceFill($failed
                ? ['status' => PaymentStatusEnum::PAYMENT_FAILED->value]
                : ['payment_info' => ['status' => 'complete'] + (array) $payment->payment_info]);
            $payment->status ??= PaymentStatusEnum::PAYMENT_UNPAID->value;
            $payment->amount ??= StripeAmount::decimal($received, $currency);
            $payment->save();
            $this->leaveCheckout($order);

            return null;
        }

        // Only `paid` is money. `no_payment_required` fits an order that costs nothing; any other status, also one that Stripe
        // may add one day, is a question for a person.
        $costsNothing = $status === 'no_payment_required' && $received === 0 && StripeAmount::open($order) === 0;
        if ($status !== 'paid' && ! $costsNothing) {
            $isNew = $payment->review_reason === null;
            if ($isNew) {
                $payment->forceFill(['payment_info' => ['status' => 'complete'] + (array) $payment->payment_info]
                    + $this->evidence($payment, 'payment_unverified', $received, $currency));
                $payment->status ??= PaymentStatusEnum::PAYMENT_UNPAID->value;
                // The shop's own amount says more than a number without a currency.
                if ($payment->amount === null || $currency !== '') {
                    $payment->amount = StripeAmount::decimal($received, $currency);
                }
                $payment->save();
            }
            $this->leaveCheckout($order);

            return $isNew ? 'payment_unverified' : null;
        }

        // `Partially paid` is an order whose checkout was paid a cent short, or one with a deposit that a person has noted.
        $isPartlyPaid = $order->payment_status === PaymentStatusEnum::PAYMENT_PARTIALLY_PAID->value;
        $orderWasPaid = in_array($order->payment_status, self::MONEY_ARRIVED, true)
            || ($isPartlyPaid && $order->payments()->where('payment_gateway', 'stripe')->whereIn('status', self::MONEY_ARRIVED)->exists());
        $mismatch = match (true) {
            $currency === '' => 'payment_unverified',
            $currency !== strtoupper((string) $order->currency_code) => 'currency_mismatch',
            $received !== StripeAmount::open($order) => 'amount_mismatch',
            default => null,
        };
        // An order shows itself that it is cancelled. When its money is wrong as well, the reason says that: a person who opens
        // the order again can only note it as paid when the shop knows that this money never paid it.
        $reason = match (true) {
            $order->trashed() => 'order_deleted',
            $mismatch !== null && ! $orderWasPaid => $mismatch,
            $order->order_status === OrderStatusEnum::ORDER_CANCELED->value => 'order_canceled',
            $orderWasPaid => 'second_payment',
            default => null,
        };

        // Seeded enumerate keys: the status columns have a foreign key to enumerates on MySQL/MariaDB.
        $payment->forceFill(['status' => PaymentStatusEnum::PAYMENT_PAID->value, 'amount' => StripeAmount::decimal($received, $currency)]
            + $this->evidence($payment, $reason, $received, $currency))->save();

        if (! $orderWasPaid && $mismatch !== null && $reason === $mismatch) {
            $this->leaveCheckout($order);
        } elseif (! $orderWasPaid && $mismatch === null) {
            // The payment was exactly what was still open.
            $order->forceFill(['payment_status' => PaymentStatusEnum::PAYMENT_PAID->value, 'total_paid' => $order->total_amount]
                + ($reason === null && $order->order_status !== OrderStatusEnum::ORDER_COMPLETED->value ? ['order_status' => OrderStatusEnum::ORDER_PROCESSING->value] : []))->save();
            if ($reason === null) {
                $this->rememberStock($order);
            }
        }

        return $reason;
    }

    /**
     * What Stripe said, and why a person has to look at it. What a person has looked at before was about an earlier event.
     * An Ecommerce module of an earlier version lacks these columns.
     *
     * @return array<string, mixed>
     */
    private function evidence(OrderPayment $payment, ?string $reason, int $received, string $currency): array
    {
        return array_intersect_key(
            ['review_reason' => $reason, 'reviewed_at' => null, 'reviewed_by' => null, 'received_minor' => $received, 'received_currency' => $currency ?: null],
            array_flip(Schema::getColumnListing($payment->getTable())),
        );
    }

    /** The buyer has finished the checkout: the order is no draft any more that the shop cancels or opens a new session for. */
    private function leaveCheckout(Order $order): void
    {
        if (! $order->trashed() && $order->order_status === OrderStatusEnum::ORDER_DRAFT->value) {
            $order->forceFill(['order_status' => OrderStatusEnum::ORDER_PENDING->value])->save();
        }
    }

    /** The payment row of a session, not saved when it is new. */
    private function payment(Order $order, string $sessionId, int $received, string $currency): OrderPayment
    {
        $payment = $order->payments()->where('transaction_id', $sessionId)->first();
        if ($payment !== null) {
            return $payment;
        }

        // A Stripe row without a session id is one whose session was never saved. A paid one is this payment only when the amount fits.
        $unnamed = $order->payments()->where('payment_gateway', 'stripe')->whereNull('transaction_id')->orderBy('id')->get()
            ->first(static fn (OrderPayment $row): bool => ! in_array($row->status, self::MONEY_ARRIVED, true) || StripeAmount::of($row->amount, $currency ?: $order->currency_code) === $received);

        return ($unnamed ?? new OrderPayment(['order_id' => $order->id, 'payment_method' => 'card', 'payment_gateway' => 'stripe']))
            ->forceFill(['transaction_id' => $sessionId]);
    }

    /**
     * Put the paid order in the list of the stock recovery. One whose stock a person looks after, or has corrected by hand,
     * stays as it is: the payment takes no goods a second time.
     */
    private function rememberStock(Order $order): void
    {
        $marker = $order->inventory_settled_at === null ? $this->stockMarker() : [];
        if ($marker !== [] && (int) $order->recover_attempts <= OrderStockRecovery::MAX_ATTEMPTS) {
            // Quietly: the marker is no change that belongs in the history of the order.
            $order->forceFill($marker)->saveQuietly();
        }
    }

    /** Whether this order was paid with a Stripe event of this version and its goods are still in the shop. */
    private function waitsForStock(Order $order): bool
    {
        return $order->inventory_settled_at === null
            && $order->payment_status === PaymentStatusEnum::PAYMENT_PAID->value
            && $order->order_status !== OrderStatusEnum::ORDER_CANCELED->value
            && ! $order->trashed()
            // An order without the marker was paid before this version, or a person has corrected its stock by hand.
            && ($order->overdue_at !== null || $this->stockMarker() === []);
    }

    /**
     * Columns that put the order in the list of the stock recovery; empty with an Ecommerce module that has none yet.
     *
     * @return array<string, mixed>
     */
    private function stockMarker(): array
    {
        return class_exists(OrderStockRecovery::class) ? OrderStockRecovery::waiting() : [];
    }
}
