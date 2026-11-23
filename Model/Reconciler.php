<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Model;

use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use MercadoPago\AdbPayment\Model\Console\Command\Notification\FetchStatus;
use MercadoPago\AdbPayment\Model\MPApi\Notification;
use Psr\Log\LoggerInterface;

/**
 * Registers the payment of Mercado Pago orders that are approved in Mercado Pago but never received the
 * notification that would have moved them out of "pending".
 *
 * It reuses the AdbPayment plugin's own FetchStatus, i.e. the very same code path a real notification takes.
 */
class Reconciler
{
    public const LOG_PREFIX = '[KnownOnline_MercadoPagoReconcile] ';

    public const RESULT_SKIPPED = 'skipped';
    public const RESULT_WOULD_REGISTER = 'would_register';
    public const RESULT_REGISTERED = 'registered';
    public const RESULT_NOT_APPROVED = 'not_approved';
    public const RESULT_ERROR = 'error';

    private const METHOD_PREFIX = 'mercadopago_adbpayment%';
    /** Checkout Pro and Credits are notified per merchant order (M-<id>); the other methods per payment (P-<id>). */
    private const MERCHANT_ORDER_METHODS = [
        'mercadopago_adbpayment_checkout_pro',
        'mercadopago_adbpayment_checkout_credits',
    ];

    /**
     * @param CollectionFactory $collectionFactory
     * @param MpPayments $mpPayments
     * @param Notification $mpNotification
     * @param FetchStatus $fetchStatus
     * @param LoggerInterface $logger
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly MpPayments $mpPayments,
        private readonly Notification $mpNotification,
        private readonly FetchStatus $fetchStatus,
        private readonly LoggerInterface $logger,
        private readonly LockManagerInterface $lockManager
    ) {
    }

    /**
     * Mercado Pago orders in new/pending. When $incrementIds is given, the age filter is skipped.
     *
     * @param int $maxAgeHours
     * @param int $minAgeMinutes
     * @param int $limit
     * @param string[] $incrementIds
     * @return Collection
     */
    public function findCandidates(
        int $maxAgeHours,
        int $minAgeMinutes,
        int $limit,
        array $incrementIds = []
    ): Collection {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('main_table.state', Order::STATE_NEW);
        $collection->addFieldToFilter('main_table.status', 'pending');
        $collection->getSelect()
            ->join(
                ['sop' => $collection->getTable('sales_order_payment')],
                'main_table.entity_id = sop.parent_id',
                []
            )
            ->where('sop.method LIKE ?', self::METHOD_PREFIX);

        if ($incrementIds !== []) {
            $collection->addFieldToFilter('main_table.increment_id', ['in' => $incrementIds]);
        } else {
            $now = time();
            $collection->addFieldToFilter(
                'main_table.created_at',
                [
                    'gteq' => gmdate('Y-m-d H:i:s', $now - ($maxAgeHours * 3600)),
                    'lteq' => gmdate('Y-m-d H:i:s', $now - ($minAgeMinutes * 60)),
                ]
            );
        }

        $collection->setOrder('main_table.created_at', 'ASC');
        $collection->setPageSize(max(1, $limit));

        return $collection;
    }

    /**
     * @param Order $order
     * @param bool $dryRun Only asks Mercado Pago; the order is never modified.
     * @return array{increment_id: string, mp_payment_id: string, mp_status: string, result: string, detail: string}
     */
    public function reconcile(Order $order, bool $dryRun = false): array
    {
        $incrementId = (string) $order->getIncrementId();
        // One order is processed by one process at a time (cron, CLI and the guarded crons share this lock), so the
        // same payment cannot be registered twice from this module.
        $lockName = 'kmpr_' . substr(md5($incrementId), 0, 16);
        if (!$this->lockManager->lock($lockName, 0)) {
            $this->logger->info(self::LOG_PREFIX . "Order {$incrementId} skipped: another process is handling it.");
            return [
                'increment_id' => $incrementId,
                'mp_payment_id' => '',
                'mp_status' => '',
                'result' => self::RESULT_SKIPPED,
                'detail' => 'another process is handling this order',
            ];
        }

        try {
            return $this->doReconcile($order, $dryRun);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    /**
     * @param Order $order
     * @param bool $dryRun
     * @return array{increment_id: string, mp_payment_id: string, mp_status: string, result: string, detail: string}
     */
    private function doReconcile(Order $order, bool $dryRun): array
    {
        $incrementId = (string) $order->getIncrementId();
        $report = [
            'increment_id' => $incrementId,
            'mp_payment_id' => '',
            'mp_status' => '',
            'result' => self::RESULT_SKIPPED,
            'detail' => '',
        ];

        try {
            $payments = $this->mpPayments->search($incrementId, (int) $order->getStoreId());
            $approved = array_values(array_filter(
                $payments,
                static fn(array $payment): bool => ($payment['status'] ?? '') === 'approved'
            ));
            $report['mp_status'] = $approved !== [] ? 'approved' : (string) ($payments[0]['status'] ?? 'no_payments');

            if ($approved === []) {
                $report['result'] = self::RESULT_NOT_APPROVED;
                return $report;
            }
            if (count($approved) !== 1) {
                $report['detail'] = count($approved) . ' approved payments: manual review needed';
                $this->logger->warning(self::LOG_PREFIX . "Order {$incrementId} skipped: " . $report['detail']);
                return $report;
            }

            $paymentId = (string) $approved[0]['id'];
            $report['mp_payment_id'] = $paymentId;
            $notificationId = $this->resolveNotificationId($order, $approved[0]);
            if ($notificationId === '') {
                $report['detail'] = 'The payment carries no merchant order';
                return $report;
            }

            $data = $this->mpNotification->get($notificationId, (string) $order->getStoreId());
            $mismatch = $this->detectMismatch($order, $data);
            if ($mismatch !== '') {
                $report['detail'] = $mismatch;
                $this->logger->warning(self::LOG_PREFIX . "Order {$incrementId} skipped: {$mismatch}");
                return $report;
            }

            if ($dryRun) {
                $report['result'] = self::RESULT_WOULD_REGISTER;
                return $report;
            }

            $updated = $this->fetchStatus->fetch((int) $order->getEntityId(), $notificationId);
            $report['result'] = self::RESULT_REGISTERED;
            $report['detail'] = sprintf('final state %s/%s', $updated->getState(), $updated->getStatus());
            $this->logger->info(
                self::LOG_PREFIX . "Order {$incrementId} (MP {$paymentId}) registered: " . $report['detail']
            );
        } catch (\Throwable $e) {
            $report['result'] = self::RESULT_ERROR;
            $report['detail'] = $e->getMessage();
            $this->logger->error(self::LOG_PREFIX . "Order {$incrementId}: " . $e->getMessage());
        }

        return $report;
    }

    /**
     * @param Order $order
     * @param array $payment Approved Mercado Pago payment.
     * @return string P-<payment id>, M-<merchant order id>, or empty when it cannot be determined.
     */
    private function resolveNotificationId(Order $order, array $payment): string
    {
        if (in_array($order->getPayment()->getMethod(), self::MERCHANT_ORDER_METHODS, true)) {
            $merchantOrderId = (string) ($payment['order']['id'] ?? '');
            return $merchantOrderId !== '' ? 'M-' . $merchantOrderId : '';
        }

        return 'P-' . $payment['id'];
    }

    /**
     * @param Order $order
     * @param array $data
     * @return string Empty when everything matches; otherwise the reason.
     */
    private function detectMismatch(Order $order, array $data): string
    {
        return NotificationMatcher::mismatch(
            (string) $order->getIncrementId(),
            (float) $order->getGrandTotal(),
            (string) $order->getOrderCurrencyCode(),
            $data
        );
    }
}
