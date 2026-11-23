<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Model;

/**
 * Bounds one cron run: stops after a maximum time or after too many consecutive errors.
 *
 * Without it, a slow or unreachable Mercado Pago API (each lookup can take up to 20 s) would keep a single run busy
 * for hours. Pure logic (no Magento dependencies) so it can be unit tested in isolation.
 */
class RunBudget
{
    private int $startedAt;
    private int $consecutiveErrors = 0;
    private string $reason = '';

    /**
     * @param int $maxSeconds Maximum duration of the run.
     * @param int $maxConsecutiveErrors Stop after this many errors in a row.
     * @param \Closure|null $clock Returns the current Unix time; injectable for tests.
     */
    public function __construct(
        private readonly int $maxSeconds,
        private readonly int $maxConsecutiveErrors,
        private readonly ?\Closure $clock = null
    ) {
        $this->startedAt = $this->now();
    }

    /**
     * @return void
     */
    public function recordSuccess(): void
    {
        $this->consecutiveErrors = 0;
    }

    /**
     * @return void
     */
    public function recordError(): void
    {
        $this->consecutiveErrors++;
    }

    /**
     * @return bool
     */
    public function isExhausted(): bool
    {
        if ($this->consecutiveErrors >= $this->maxConsecutiveErrors) {
            $this->reason = sprintf(
                '%d consecutive errors (Mercado Pago or its credentials may be failing)',
                $this->consecutiveErrors
            );
            return true;
        }
        if ($this->now() - $this->startedAt >= $this->maxSeconds) {
            $this->reason = sprintf('time budget of %d s reached', $this->maxSeconds);
            return true;
        }

        return false;
    }

    /**
     * @return string Why the run stopped (empty if it has not).
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * @return int
     */
    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
