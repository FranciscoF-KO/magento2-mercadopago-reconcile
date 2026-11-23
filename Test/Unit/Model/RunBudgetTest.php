<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Test\Unit\Model;

use KnownOnline\MercadoPagoReconcile\Model\RunBudget;
use PHPUnit\Framework\TestCase;

class RunBudgetTest extends TestCase
{
    public function testFreshBudgetIsNotExhausted(): void
    {
        $now = 1000;
        $budget = new RunBudget(60, 3, static function () use (&$now): int {
            return $now;
        });

        $this->assertSame(false, $budget->isExhausted());
        $this->assertSame('', $budget->getReason());
    }

    public function testStopsWhenTheTimeBudgetIsReached(): void
    {
        $now = 1000;
        $budget = new RunBudget(60, 3, static function () use (&$now): int {
            return $now;
        });

        $now = 1059;
        $this->assertSame(false, $budget->isExhausted());

        $now = 1060;
        $this->assertSame(true, $budget->isExhausted());
        $this->assertStringContainsString('time budget', $budget->getReason());
    }

    public function testStopsAfterTooManyConsecutiveErrors(): void
    {
        $budget = new RunBudget(600, 3, static function (): int {
            return 1000;
        });

        $budget->recordError();
        $budget->recordError();
        $this->assertSame(false, $budget->isExhausted());

        $budget->recordError();
        $this->assertSame(true, $budget->isExhausted());
        $this->assertStringContainsString('consecutive errors', $budget->getReason());
    }

    public function testASuccessResetsTheConsecutiveErrorCount(): void
    {
        $budget = new RunBudget(600, 3, static function (): int {
            return 1000;
        });

        $budget->recordError();
        $budget->recordError();
        $budget->recordSuccess();
        $budget->recordError();
        $budget->recordError();

        $this->assertSame(false, $budget->isExhausted());
    }
}
