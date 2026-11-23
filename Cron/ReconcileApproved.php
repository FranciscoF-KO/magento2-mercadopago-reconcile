<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Cron;

use KnownOnline\MercadoPagoReconcile\Model\Reconciler;
use KnownOnline\MercadoPagoReconcile\Model\RunBudget;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Every 10 minutes: asks Mercado Pago about the recent pending orders and registers the approved payments.
 */
class ReconcileApproved
{
    public const XML_PATH_ENABLED = 'knownonline_mp_reconcile/general/enabled';
    public const XML_PATH_MAX_AGE_HOURS = 'knownonline_mp_reconcile/general/max_age_hours';
    public const XML_PATH_MIN_AGE_MINUTES = 'knownonline_mp_reconcile/general/min_age_minutes';
    public const XML_PATH_BATCH_LIMIT = 'knownonline_mp_reconcile/general/batch_limit';

    private const LOCK_NAME = 'knownonline_mp_reconcile';
    private const LOCK_TIMEOUT = 0;
    /** A run must finish well before the next one (10 min) and must not hang on a failing API. */
    private const MAX_SECONDS = 420;
    private const MAX_CONSECUTIVE_ERRORS = 5;

    /**
     * @param Reconciler $reconciler
     * @param ScopeConfigInterface $scopeConfig
     * @param LockManagerInterface $lockManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Reconciler $reconciler,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LockManagerInterface $lockManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        if (!$this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED)) {
            return;
        }

        if (!$this->lockManager->lock(self::LOCK_NAME, self::LOCK_TIMEOUT)) {
            $this->logger->info(Reconciler::LOG_PREFIX . 'Previous run still in progress, skipping.');
            return;
        }

        try {
            $orders = $this->reconciler->findCandidates(
                max(1, (int) $this->scopeConfig->getValue(self::XML_PATH_MAX_AGE_HOURS)),
                max(0, (int) $this->scopeConfig->getValue(self::XML_PATH_MIN_AGE_MINUTES)),
                max(1, (int) $this->scopeConfig->getValue(self::XML_PATH_BATCH_LIMIT))
            );

            $counts = [];
            $budget = new RunBudget(self::MAX_SECONDS, self::MAX_CONSECUTIVE_ERRORS);
            foreach ($orders as $order) {
                if ($budget->isExhausted()) {
                    $this->logger->warning(Reconciler::LOG_PREFIX . 'Run stopped early: ' . $budget->getReason());
                    break;
                }

                $result = $this->reconciler->reconcile($order)['result'];
                $counts[$result] = ($counts[$result] ?? 0) + 1;
                $result === Reconciler::RESULT_ERROR ? $budget->recordError() : $budget->recordSuccess();
            }

            $this->logger->info(Reconciler::LOG_PREFIX . 'Cron finished: ' . (json_encode($counts) ?: '{}'));
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }
}
