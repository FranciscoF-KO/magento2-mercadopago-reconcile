<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Cron;

use KnownOnline\MercadoPagoReconcile\Model\GuardedCanceller;
use KnownOnline\MercadoPagoReconcile\Model\Reconciler;
use Psr\Log\LoggerInterface;

/**
 * Replaces MercadoPago\AdbPayment\Cron\CancelCheckoutCredits (same job name and schedule): it asks Mercado Pago
 * before cancelling anything.
 */
class GuardedCancelCheckoutCredits
{
    private const PAYMENT_METHOD = 'mercadopago_adbpayment_checkout_credits';

    /**
     * @param GuardedCanceller $canceller
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly GuardedCanceller $canceller,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $counts = $this->canceller->run(self::PAYMENT_METHOD);
        $this->logger->info(Reconciler::LOG_PREFIX . 'Guarded cancellation (credits): ' . (json_encode($counts) ?: '{}'));
    }
}
