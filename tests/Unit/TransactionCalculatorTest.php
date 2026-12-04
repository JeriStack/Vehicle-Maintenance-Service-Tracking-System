<?php
declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;
use VMS\Services\TransactionCalculator;

class TransactionCalculatorTest extends TestCase
{
    public function testGenerateReferenceNoFormat(): void
    {
        $ref = TransactionCalculator::generateReferenceNo('20261202');
        $this->assertMatchesRegularExpression('/^TXN-20261202-[A-F0-9]{6}$/', $ref);
    }

    public function testResolvePaymentStatus(): void
    {
        $this->assertSame('Pending', TransactionCalculator::resolvePaymentStatus(1500.00, 0.00));
        $this->assertSame('Partial', TransactionCalculator::resolvePaymentStatus(1500.00, 500.00));
        $this->assertSame('Paid', TransactionCalculator::resolvePaymentStatus(1500.00, 1500.00));
        $this->assertSame('Paid', TransactionCalculator::resolvePaymentStatus(1500.00, 2000.00));
        $this->assertSame('Cancelled', TransactionCalculator::resolvePaymentStatus(1500.00, 500.00, true));
    }

    public function testCalculateBalanceAndNormalization(): void
    {
        $this->assertSame(1000.00, TransactionCalculator::calculateBalance(1500.00, 500.00, 'Partial'));
        $this->assertSame(0.00, TransactionCalculator::calculateBalance(1500.00, 1500.00, 'Paid'));
        $this->assertSame(0.00, TransactionCalculator::calculateBalance(1500.00, 0.00, 'Cancelled'));
        $this->assertSame(1500.00, TransactionCalculator::normalizeAmountPaid(1500.00, 1800.00));
        $this->assertSame(0.00, TransactionCalculator::normalizeAmountPaid(1500.00, -50.00));
    }

    public function testValidatePayloadValidAndInvalid(): void
    {
        $valid = [
            'customer_name'    => 'Juan Dela Cruz',
            'transaction_type' => 'Service Billing',
            'payment_method'   => 'GCash',
            'transaction_date' => '2026-12-02',
            'amount'           => 2500.00,
            'amount_paid'      => 1000.00,
        ];
        $this->assertEmpty(TransactionCalculator::validatePayload($valid));

        $invalid = [
            'customer_name'    => '',
            'transaction_type' => 'InvalidType',
            'payment_method'   => 'Barter',
            'transaction_date' => 'bad-date',
            'amount'           => 0,
            'amount_paid'      => -10,
        ];
        $errors = TransactionCalculator::validatePayload($invalid);
        $this->assertCount(6, $errors);

        $overpaid = $valid;
        $overpaid['amount_paid'] = 3000.00;
        $this->assertCount(1, TransactionCalculator::validatePayload($overpaid));
    }

    public function testStatusBadgeClass(): void
    {
        $this->assertSame('bg-success', TransactionCalculator::statusBadgeClass('Paid'));
        $this->assertSame('bg-warning text-dark', TransactionCalculator::statusBadgeClass('Partial'));
        $this->assertSame('bg-secondary', TransactionCalculator::statusBadgeClass('Pending'));
        $this->assertSame('bg-danger', TransactionCalculator::statusBadgeClass('Cancelled'));
    }

    public function testCalendarDateValidationRejectsImpossibleDates(): void
    {
        $this->assertTrue(TransactionCalculator::isValidCalendarDate('2026-12-04'));
        $this->assertTrue(TransactionCalculator::isValidCalendarDate('2024-02-29'));
        $this->assertFalse(TransactionCalculator::isValidCalendarDate('2026-02-31'));
        $this->assertFalse(TransactionCalculator::isValidCalendarDate('2026-13-01'));
        $this->assertFalse(TransactionCalculator::isValidCalendarDate('not-a-date'));
    }
}
