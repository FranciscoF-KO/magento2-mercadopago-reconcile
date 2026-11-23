<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Test\Unit\Model;

use KnownOnline\MercadoPagoReconcile\Model\PaymentStatusClassifier;
use PHPUnit\Framework\TestCase;

class PaymentStatusClassifierTest extends TestCase
{
    public function testNoPaymentsMeansItIsSafeToCancel(): void
    {
        $this->assertSame(PaymentStatusClassifier::STATE_NONE, PaymentStatusClassifier::classify([]));
    }

    public function testRejectedAndCancelledPaymentsAreSafeToCancel(): void
    {
        $payments = [['status' => 'rejected'], ['status' => 'cancelled'], ['status' => 'expired']];

        $this->assertSame(PaymentStatusClassifier::STATE_NONE, PaymentStatusClassifier::classify($payments));
    }

    public function testApprovedPaymentWins(): void
    {
        $payments = [['status' => 'rejected'], ['status' => 'approved'], ['status' => 'pending']];

        $this->assertSame(PaymentStatusClassifier::STATE_APPROVED, PaymentStatusClassifier::classify($payments));
    }

    public function testPaymentsInProgressBlockCancellation(): void
    {
        foreach (['pending', 'in_process', 'authorized', 'in_mediation'] as $status) {
            $this->assertSame(
                PaymentStatusClassifier::STATE_IN_FLIGHT,
                PaymentStatusClassifier::classify([['status' => $status]]),
                $status
            );
        }
    }

    public function testRefundsAndChargebacksNeedAHumanSoTheyBlockCancellation(): void
    {
        foreach (['refunded', 'charged_back'] as $status) {
            $this->assertSame(
                PaymentStatusClassifier::STATE_IN_FLIGHT,
                PaymentStatusClassifier::classify([['status' => $status]]),
                $status
            );
        }
    }
}
