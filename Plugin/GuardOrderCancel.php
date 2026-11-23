<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Plugin;

use KnownOnline\MercadoPagoReconcile\Model\MpPayments;
use KnownOnline\MercadoPagoReconcile\Model\Reconciler;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

/**
 * Prevents cancelling a Mercado Pago order that is paid (or has a payment in progress) in Mercado Pago.
 *
 * Protects every path that cancels without asking Mercado Pago: pending-order cleanup crons, manual cancellation in
 * the admin and CLI commands. If Mercado Pago cannot be reached, the order is not cancelled either.
 */
class GuardOrderCancel
{
    private const METHOD_PREFIX = 'mercadopago_adbpayment';
    /** Brand-new orders (checkout placement failures) are cancelled without asking. */
    private const MIN_AGE_SECONDS = 600;

    /**
     * @param MpPayments $mpPayments
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly MpPayments $mpPayments,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param Order $subject
     * @param callable $proceed
     * @return Order
     * @throws LocalizedException When Mercado Pago has an approved or in-progress payment, or cannot be queried.
     */
    public function aroundCancel(Order $subject, callable $proceed)
    {
        if (!$this->mustCheck($subject)) {
            return $proceed();
        }

        $incrementId = (string) $subject->getIncrementId();
        try {
            $state = $this->mpPayments->classify(
                $this->mpPayments->search($incrementId, (int) $subject->getStoreId())
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                Reconciler::LOG_PREFIX . "Order {$incrementId} is not cancelled, the MP lookup failed: " . $e->getMessage()
            );
            throw new LocalizedException(
                __('Mercado Pago could not be queried; order %1 is not cancelled.', $incrementId)
            );
        }

        if ($state !== MpPayments::STATE_NONE) {
            $this->logger->warning(
                Reconciler::LOG_PREFIX . "Order {$incrementId} is not cancelled: Mercado Pago has a payment ({$state})."
            );
            throw new LocalizedException(
                __('Order %1 is not cancelled: Mercado Pago has an approved or in-progress payment for it.', $incrementId)
            );
        }

        return $proceed();
    }

    /**
     * @param Order $order
     * @return bool
     */
    private function mustCheck(Order $order): bool
    {
        $payment = $order->getPayment();
        if ($order->getEntityId() === null || $order->getState() !== Order::STATE_NEW || $payment === null) {
            return false;
        }
        if (!str_starts_with((string) $payment->getMethod(), self::METHOD_PREFIX)) {
            return false;
        }

        $createdAt = strtotime((string) $order->getCreatedAt() . ' UTC');

        return $createdAt === false || (time() - $createdAt) > self::MIN_AGE_SECONDS;
    }
}
