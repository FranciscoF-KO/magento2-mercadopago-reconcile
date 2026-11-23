<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Model;

/**
 * Checks that Mercado Pago's answer really belongs to the order before a payment is registered.
 *
 * Pure logic (no Magento dependencies) so it can be unit tested in isolation.
 */
class NotificationMatcher
{
    /** Currencies without decimals (e.g. CLP) are charged rounded to the unit by Mercado Pago. */
    private const TOLERANCE_NO_DECIMALS = 1.0;
    private const TOLERANCE_DEFAULT = 0.011;
    private const CURRENCIES_WITHOUT_DECIMALS = ['CLP'];

    /**
     * @param string $incrementId Magento order increment id.
     * @param float $grandTotal Order grand total.
     * @param string $currencyCode Order currency code.
     * @param array $data Mercado Pago answer (asgard notification).
     * @return string Empty when everything matches; otherwise the reason why the payment must NOT be registered.
     */
    public static function mismatch(string $incrementId, float $grandTotal, string $currencyCode, array $data): string
    {
        if (($data['status'] ?? '') !== 'approved') {
            return 'Mercado Pago does not confirm the approved status';
        }
        if ((string) ($data['external_reference'] ?? '') !== $incrementId) {
            return 'external_reference does not match the order increment id';
        }

        $tolerance = in_array($currencyCode, self::CURRENCIES_WITHOUT_DECIMALS, true)
            ? self::TOLERANCE_NO_DECIMALS
            : self::TOLERANCE_DEFAULT;
        $approved = (float) ($data['total_approved'] ?? 0);
        if (abs($approved - $grandTotal) >= $tolerance) {
            return sprintf('approved amount %s differs from the order total %s', $approved, $grandTotal);
        }

        return '';
    }
}
