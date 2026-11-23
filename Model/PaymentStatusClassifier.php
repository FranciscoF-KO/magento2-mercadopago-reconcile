<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Model;

/**
 * Decides, from the payments Mercado Pago returns for an order, whether cancelling that order is safe.
 *
 * Pure logic (no Magento dependencies) so it can be unit tested in isolation.
 */
class PaymentStatusClassifier
{
    public const STATE_APPROVED = 'approved';
    public const STATE_IN_FLIGHT = 'in_flight';
    public const STATE_NONE = 'none';

    /** Statuses that must block a cancellation: a payment is in progress or needs a human review. */
    private const IN_FLIGHT_STATUSES = ['pending', 'in_process', 'authorized', 'in_mediation', 'refunded', 'charged_back'];

    /**
     * @param array[] $payments Payments as returned by /v1/payments/search.
     * @return string STATE_APPROVED, STATE_IN_FLIGHT or STATE_NONE
     */
    public static function classify(array $payments): string
    {
        $statuses = array_column($payments, 'status');
        if (in_array('approved', $statuses, true)) {
            return self::STATE_APPROVED;
        }

        return array_intersect(self::IN_FLIGHT_STATUSES, $statuses) !== []
            ? self::STATE_IN_FLIGHT
            : self::STATE_NONE;
    }
}
