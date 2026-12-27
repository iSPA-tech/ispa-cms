<?php

namespace App\Http\Controllers\Webhook;

use Throwable;
use Illuminate\Http\Request;
use App\Services\Payment\StripeCheckoutWebhookHandler;
use App\Support\Modules\ModuleStatus;
use Cms\Core\Facades\CMSLogger;
use Cms\Core\Models\WebhookReceipt;
use Cms\Core\Services\CMSSettingRuntime;
use Cms\Core\Services\Webhooks\WebhookInbox;
use Cms\Ecommerce\Models\Order;
use Stripe\Webhook as StripeWebhook;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Support\Responsable;
use Stripe\Exception\SignatureVerificationException;

/**
 * Stripe webhook entry point (`POST /api/stripe/webhook`), owned by the core app because Stripe calls one fixed URL.
 *
 * Every order, payment and settlement class belongs to the Ecommerce module, which may be absent or switched off on a
 * site (it is online-installable). Without an enabled Ecommerce module the endpoint answers 404 before
 * any Ecommerce class is loaded or resolved.
 */
class StripeWebhookController extends Controller
{
    /**
     * Verify the Stripe signature and apply `checkout.session.completed` to the order named in the session metadata.
     *
     * Answers 404 when Ecommerce is not enabled, 500 when no webhook secret is configured, 400 for a bad signature or
     * payload, and 200 `{received: true}` otherwise (also for event types it ignores, so Stripe stops retrying).
     *
     * Each event goes through the webhook inbox and is handled once. An event that could not be handled answers 500,
     * and one that another request is handling answers 409: both make Stripe send it again later.
     *
     * @param Request           $request  raw Stripe request
     * @param CMSSettingRuntime $settings settings runtime that reads the webhook secrets
     * @param WebhookInbox      $inbox    stores each event once and runs {@see StripeCheckoutWebhookHandler}
     *
     * @return Responsable
     */
    public function handle(Request $request, CMSSettingRuntime $settings, WebhookInbox $inbox): Responsable
    {
        if (! ModuleStatus::isEnabled('Ecommerce') || ! class_exists(Order::class)) {
            return ires()->notFound('Not found.');
        }

        // 1) Read raw payload + signature header
        $payload = $request->getContent();
        $signature = $request->header('Stripe-Signature');

        // 2) Resolve the webhook secret of the current mode. The secrets are private settings rows (`isPublic: false`),
        //    never written to config/setting.php, so they are read from the row. The test-mode switch is a boolean row
        //    (a PHP bool in config/setting.php, the string 'true' in older generated files).
        $endpointSecret = $settings->secret(
            filter_var(config('setting.order.payment.enable_test_mode'), FILTER_VALIDATE_BOOLEAN)
                ? 'order.payment.test_webhook_secret'
                : 'order.payment.webhook_secret'
        );

        if (empty($endpointSecret)) {
            CMSLogger::error([
                'message' => 'Stripe webhook secret is not configured',
            ]);
            return ires()->error()->code(500)->data(['error' => 'webhook secret not configured']);
        }

        try {
            // 3) Verify signature with secret BEFORE parsing/using data
            // If your StripeService::constructEvent can accept $secret, use that.
            // Otherwise, use Stripe\Webhook directly (shown here):
            $event = StripeWebhook::constructEvent($payload, $signature, $endpointSecret);
        } catch (SignatureVerificationException $e) {
            CMSLogger::warning([
                'message' => 'Stripe webhook invalid signature',
                'error' => $e->getMessage(),
            ]);
            return ires()->error()->code(400)->data(['error' => 'invalid signature']);
        } catch (Throwable $e) {
            CMSLogger::error([
                'message' => 'Stripe webhook constructEvent failed',
                'error' => $e->getMessage(),
            ]);
            return ires()->error()->code(400)->data(['error' => 'cannot parse event']);
        }

        // Debug (safe—`toArray()` only after verified)
        CMSLogger::info(['message' => 'Stripe event received', ...$event->toArray()]);

        // 4) Handle events
        if ($event->type === 'checkout.session.completed') {
            $session = $event->data->object;
            $orderId = $session->metadata->order_id ?? null;

            if ($orderId) {
                return $this->receive($inbox, (string) $event->id, [
                    'order_id' => (int) $orderId,
                    'session_id' => (string) $session->id,
                    'amount_total' => (int) $session->amount_total,
                ]);
            }
        }

        return ires()->data(['received' => true]);
    }

    /**
     * Put one event into the inbox, handle it, and answer what Stripe has to do next.
     *
     * @param array{order_id: int, session_id: string, amount_total: int} $payload only what the handler needs; the
     *                                                                             event also carries buyer data
     */
    private function receive(WebhookInbox $inbox, string $eventId, array $payload): Responsable
    {
        $receipt = $inbox->receive(StripeCheckoutWebhookHandler::PROVIDER, $eventId, $payload);

        if ($receipt === null) {
            $handled = WebhookReceipt::query()
                ->where('provider', StripeCheckoutWebhookHandler::PROVIDER)
                ->where('event_id', $eventId)
                ->value('status') === WebhookReceipt::STATUS_PROCESSED;

            return $handled
                ? ires()->data(['received' => true])
                : ires()->error()->code(409)->data(['error' => 'event is being handled']);
        }

        try {
            $inbox->dispatch($receipt);
        } catch (Throwable $e) {
            CMSLogger::error([
                'message' => 'Stripe event not handled; Stripe will send it again',
                'event_id' => $eventId,
                'order_id' => $payload['order_id'],
                'error' => $e->getMessage(),
            ]);

            return ires()->error()->code(500)->data(['error' => 'event not handled']);
        }

        return ires()->data(['received' => true]);
    }
}
