<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Cms\Ecommerce\Models\Order;

/**
 * Money of an order in the unit that Stripe counts in: a whole number, so that two amounts are equal or not.
 *
 * Money columns hold two decimals. Stripe takes 66.30 USD as 6630, and 250000 VND as 250000
 * (https://docs.stripe.com/currencies, read 2026-12-29). An amount that has no exact value in that unit has none here
 * either: it is never rounded, so such an order cannot be paid by card and such a payment is never confirmed.
 */
final class StripeAmount
{
    /** Currencies without a smaller unit. */
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /** Whole currencies as well, but Stripe counts them with two decimals that must be 00. */
    private const WHOLE_IN_HUNDREDTHS = ['ISK', 'UGX'];

    /** Three decimals (ISO 4217). A money column cannot hold them, and Stripe gives no rule for them on that page. */
    private const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** Decimals that a price in this currency has in the shop. */
    public static function decimals(string $currency): int
    {
        return in_array(strtoupper($currency), [...self::ZERO_DECIMAL, ...self::WHOLE_IN_HUNDREDTHS], true) ? 0 : 2;
    }

    /** `XXX` is the ISO code for "no currency": the shop could not tell which one it is. */
    private static function isUnknown(string $currency): bool
    {
        return preg_match('/^[A-Z]{3}$/', strtoupper($currency)) !== 1 || strtoupper($currency) === 'XXX';
    }

    /** What Stripe has to charge for this amount; null when it cannot be charged exactly. */
    public static function of(string|int|float|null $amount, ?string $currency): ?int
    {
        $currency = strtoupper((string) $currency);
        if (self::isUnknown($currency) || in_array($currency, self::THREE_DECIMAL, true)) {
            return null;
        }

        // The value of a decimal(12,2) column: its text with two decimals is exact, also when a model has cast it to a float.
        $hundredths = (int) str_replace('.', '', number_format((float) $amount, 2, '.', ''));
        if (self::decimals($currency) === 0 && $hundredths % 100 !== 0) {
            return null;
        }

        return in_array($currency, self::ZERO_DECIMAL, true) ? intdiv($hundredths, 100) : $hundredths;
    }

    /**
     * The amount of a Stripe event as it is written in a money column. How many decimals an unknown currency has is unknown
     * too, so its amount stays the number that Stripe named.
     */
    public static function decimal(int $minor, string $currency): string
    {
        $divisor = match (true) {
            self::isUnknown($currency) || in_array(strtoupper($currency), self::ZERO_DECIMAL, true) => 1,
            in_array(strtoupper($currency), self::THREE_DECIMAL, true) => 1000,
            default => 100,
        };

        return number_format($minor / $divisor, 2, '.', '');
    }

    /** What is still open on the order: its total, less a deposit that a person has noted. Null when Stripe cannot charge it. */
    public static function open(Order $order): ?int
    {
        $total = self::of($order->total_amount, $order->currency_code);
        $paid = self::of($order->total_paid ?? 0, $order->currency_code);

        return $total === null || $paid === null || $paid > $total ? null : $total - $paid;
    }

    /**
     * The `line_items` of a Checkout Session that add up to exactly what is open on the order: its articles, then tax and
     * shipping when they come on top. An order whose lines do not add up to it (a discount, a deposit, a price with a
     * fraction that Stripe cannot take) is one line for the whole amount.
     *
     * @return list<array<string, mixed>>|null Null when Stripe cannot charge the order exactly.
     */
    public static function lineItems(Order $order): ?array
    {
        $open = self::open($order);
        if ($open === null) {
            return null;
        }

        $item = static fn (string $name, int $amount, int $quantity = 1): array => [
            'price_data' => ['currency' => strtolower((string) $order->currency_code), 'product_data' => ['name' => $name], 'unit_amount' => $amount],
            'quantity' => $quantity,
        ];
        $items = [];
        $rest = $open;
        foreach ($order->lines as $line) {
            $price = self::of($line->sell_price, $order->currency_code);
            $rest -= (int) $price * (int) $line->quantity;
            $items[] = $price === null ? null : $item((string) $line->name, $price, (int) $line->quantity);
        }
        foreach (['cart.estimated_tax' => $order->total_tax, 'cart.shipping_fee' => $order->total_shipping] as $name => $extra) {
            $amount = self::of($extra ?? 0, $order->currency_code);
            if ($amount > 0 && $amount <= $rest) {
                $rest -= $amount;
                $items[] = $item(__($name), $amount);
            }
        }

        // Stripe takes at most 100 lines.
        return $rest === 0 && $items !== [] && ! in_array(null, $items, true) && count($items) <= 100
            ? $items
            : [$item(__('cart.total_order') . ' ' . $order->order_code, $open)];
    }
}
