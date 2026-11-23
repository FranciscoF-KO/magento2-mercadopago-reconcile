<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Model;

use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Psr\Log\LoggerInterface;

/**
 * Cancels Mercado Pago orders whose payment preference has expired, but only if Mercado Pago confirms there is no
 * payment for them.
 *
 * Replaces the plugin's native crons (mercadopago_cancel_checkout_pro / _credits), which cancel without asking
 * Mercado Pago and therefore cancel paid orders whenever Mercado Pago's notifications do not arrive.
 */
class GuardedCanceller
{
    /** Orders examined per run; the rest wait for the next run instead of exhausting memory. */
    private const BATCH_LIMIT = 500;
    private const MAX_SECONDS = 300;
    private const MAX_CONSECUTIVE_ERRORS = 5;

    /** Same condition the plugin's native cron uses to decide that a preference has expired. */
    private const EXPIRED_CONDITION = "sop.method = ? AND TIME_TO_SEC(TIMEDIFF(CURRENT_TIMESTAMP(), "
        . "STR_TO_DATE(REPLACE(SUBSTRING_INDEX(JSON_UNQUOTE(JSON_EXTRACT("
        . "sop.additional_information, '$.date_of_expiration')), '.', 1), 'T', ' '), '%Y-%m-%d %H:%i:%s'))) >= 0";

    /**
     * @param CollectionFactory $collectionFactory
     * @param MpPayments $mpPayments
     * @param Reconciler $reconciler
     * @param OrderManagementInterface $orderManagement
     * @param OrderRepositoryInterface $orderRepository
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly MpPayments $mpPayments,
        private readonly Reconciler $reconciler,
        private readonly OrderManagementInterface $orderManagement,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param string $paymentMethod Payment method code (checkout_pro or checkout_credits).
     * @return array<string, int> Number of orders per outcome.
     */
    public function run(string $paymentMethod): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('main_table.state', Order::STATE_NEW);
        $collection->getSelect()
            ->join(
                ['sop' => $collection->getTable('sales_order_payment')],
                'main_table.entity_id = sop.parent_id',
                []
            )
            ->where($collection->getConnection()->quoteInto(self::EXPIRED_CONDITION, $paymentMethod));

        $collection->setPageSize(self::BATCH_LIMIT)->setCurPage(1);

        $counts = ['canceled' => 0, 'registered' => 0, 'skipped' => 0, 'error' => 0];
        $budget = new RunBudget(self::MAX_SECONDS, self::MAX_CONSECUTIVE_ERRORS);
        foreach ($collection->getItems() as $order) {
            if ($budget->isExhausted()) {
                $this->logger->warning(
                    Reconciler::LOG_PREFIX . 'Guarded cancellation stopped early: ' . $budget->getReason()
                );
                break;
            }

            $outcome = $this->process($order);
            $counts[$outcome]++;
            $outcome === 'error' ? $budget->recordError() : $budget->recordSuccess();
        }

        return $counts;
    }

    /**
     * @param Order $order
     * @return string canceled, registered, skipped or error
     */
    private function process(Order $order): string
    {
        $incrementId = (string) $order->getIncrementId();

        try {
            $state = $this->mpPayments->classify(
                $this->mpPayments->search($incrementId, (int) $order->getStoreId())
            );

            if ($state === MpPayments::STATE_APPROVED) {
                $result = $this->reconciler->reconcile($order)['result'];
                return $result === Reconciler::RESULT_REGISTERED ? 'registered' : 'skipped';
            }
            if ($state === MpPayments::STATE_IN_FLIGHT) {
                $this->logger->info(
                    Reconciler::LOG_PREFIX . "Order {$incrementId} is not cancelled: a payment is in progress in MP."
                );
                return 'skipped';
            }

            $this->orderManagement->cancel((int) $order->getEntityId());
            $canceled = $this->orderRepository->get((int) $order->getEntityId());
            $canceled->addCommentToStatusHistory(
                __('Order cancelled: the Mercado Pago preference expired and Mercado Pago has no payment for it.')
            )->setIsCustomerNotified(false);
            $this->orderRepository->save($canceled);

            return 'canceled';
        } catch (\Throwable $e) {
            // Whenever in doubt (API down, missing credentials) the order is NOT cancelled.
            $this->logger->error(
                Reconciler::LOG_PREFIX . "Order {$incrementId} is not cancelled because of an error: " . $e->getMessage()
            );
            return 'error';
        }
    }
}
