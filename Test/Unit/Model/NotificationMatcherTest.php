<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Test\Unit\Model;

use KnownOnline\MercadoPagoReconcile\Model\NotificationMatcher;
use PHPUnit\Framework\TestCase;

class NotificationMatcherTest extends TestCase
{
    private function approved(string $reference, float $amount): array
    {
        return ['status' => 'approved', 'external_reference' => $reference, 'total_approved' => $amount];
    }

    public function testMatchingApprovedPaymentIsAccepted(): void
    {
        $this->assertSame('', NotificationMatcher::mismatch('100000123', 129.90, 'PEN', $this->approved('100000123', 129.9)));
    }

    public function testNonApprovedStatusIsRejected(): void
    {
        $data = ['status' => 'pending', 'external_reference' => '100000123', 'total_approved' => 129.9];

        $this->assertNotSame('', NotificationMatcher::mismatch('100000123', 129.90, 'PEN', $data));
    }

    public function testReferenceOfAnotherOrderIsRejected(): void
    {
        $this->assertStringContainsString(
            'external_reference',
            NotificationMatcher::mismatch('100000123', 129.90, 'PEN', $this->approved('100000999', 129.9))
        );
    }

    public function testZeroApprovedAmountIsRejected(): void
    {
        $this->assertNotSame('', NotificationMatcher::mismatch('100000123', 129.90, 'PEN', $this->approved('100000123', 0.0)));
    }

    public function testCurrenciesWithDecimalsNeedAnExactAmount(): void
    {
        $this->assertSame('', NotificationMatcher::mismatch('1', 85.45, 'PEN', $this->approved('1', 85.45)));
        $this->assertNotSame('', NotificationMatcher::mismatch('1', 85.45, 'PEN', $this->approved('1', 85.0)));
        $this->assertNotSame('', NotificationMatcher::mismatch('1', 85.45, 'USD', $this->approved('1', 86.0)));
    }

    public function testChileanPesoAcceptsTheRoundedAmount(): void
    {
        // The order is 12,345.40 CLP but Mercado Pago charges (and reports) 12,345.
        $this->assertSame('', NotificationMatcher::mismatch('100000456', 12345.40, 'CLP', $this->approved('100000456', 12345.0)));
        $this->assertSame('', NotificationMatcher::mismatch('100000456', 12344.60, 'CLP', $this->approved('100000456', 12345.0)));
    }

    public function testChileanPesoStillRejectsARealDifference(): void
    {
        $this->assertNotSame('', NotificationMatcher::mismatch('100000456', 12345.40, 'CLP', $this->approved('100000456', 9000.0)));
    }
}
