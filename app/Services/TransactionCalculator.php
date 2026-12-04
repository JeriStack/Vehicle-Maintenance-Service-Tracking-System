<?php
declare(strict_types=1);

namespace VMS\Services;

/**
 * Class TransactionCalculator
 *
 * Pure domain logic for owner-to-customer transactions, payment status resolution,
 * balance computation, reference number generation, and payload validation.
 */
class TransactionCalculator
{
    public const TRANSACTION_TYPES = [
        'Service Billing',
        'Vehicle Rental',
        'Parts Sale',
        'Transport / Delivery',
        'Other',
    ];

    public const PAYMENT_METHODS = [
        'Cash',
        'GCash',
        'Maya',
        'Bank Transfer',
        'Credit/Debit Card',
        'Check',
    ];

    public const PAYMENT_STATUSES = [
        'Pending',
        'Partial',
        'Paid',
        'Cancelled',
    ];

    /**
     * Generate a unique human-readable receipt reference number (TXN-YYYYMMDD-XXXXXX).
     */
    public static function generateReferenceNo(?string $dateYmd = null): string
    {
        $datePart = $dateYmd ?? date('Ymd');
        $randomPart = strtoupper(bin2hex(random_bytes(3)));
        return sprintf('TXN-%s-%s', $datePart, $randomPart);
    }

    /**
     * Resolve payment status deterministically from total amount and amount paid.
     */
    public static function resolvePaymentStatus(float $amount, float $amountPaid, bool $isCancelled = false): string
    {
        if ($isCancelled) {
            return 'Cancelled';
        }

        $amount = round(max(0.0, $amount), 2);
        $amountPaid = round(max(0.0, $amountPaid), 2);

        if ($amount <= 0.0 || $amountPaid >= $amount) {
            return 'Paid';
        }

        if ($amountPaid > 0.0) {
            return 'Partial';
        }

        return 'Pending';
    }

    /**
     * Calculate remaining balance owed by customer (never negative; 0 when cancelled).
     */
    public static function calculateBalance(float $amount, float $amountPaid, string $status = ''): float
    {
        if ($status === 'Cancelled') {
            return 0.0;
        }
        return round(max(0.0, $amount - max(0.0, $amountPaid)), 2);
    }

    /**
     * Clamp amount paid so it cannot be negative or exceed the billed amount.
     */
    public static function normalizeAmountPaid(float $amount, float $amountPaid): float
    {
        $amount = round(max(0.0, $amount), 2);
        $paid = round(max(0.0, $amountPaid), 2);
        return min($amount, $paid);
    }

    /**
     * Validate a customer transaction input payload and return an array of error messages.
     *
     * @param array<string, mixed> $input
     * @return string[]
     */
    public static function validatePayload(array $input): array
    {
        $errors = [];

        $customerName = trim((string) ($input['customer_name'] ?? ''));
        if ($customerName === '') {
            $errors[] = 'Customer name is required.';
        } elseif (mb_strlen($customerName) > 150) {
            $errors[] = 'Customer name must not exceed 150 characters.';
        }

        $txType = trim((string) ($input['transaction_type'] ?? ''));
        if (!in_array($txType, self::TRANSACTION_TYPES, true)) {
            $errors[] = 'Please select a valid transaction type.';
        }

        $method = trim((string) ($input['payment_method'] ?? ''));
        if (!in_array($method, self::PAYMENT_METHODS, true)) {
            $errors[] = 'Please select a valid payment method.';
        }

        $date = trim((string) ($input['transaction_date'] ?? ''));
        if (!self::isValidCalendarDate($date)) {
            $errors[] = 'A valid calendar transaction date (YYYY-MM-DD) is required.';
        }

        $amount = (float) ($input['amount'] ?? -1);
        if ($amount <= 0.0) {
            $errors[] = 'Transaction amount must be greater than ₱0.00.';
        }

        $amountPaid = (float) ($input['amount_paid'] ?? 0);
        if ($amountPaid < 0.0) {
            $errors[] = 'Amount paid cannot be negative.';
        } elseif ($amount > 0.0 && round($amountPaid, 2) > round($amount, 2)) {
            $errors[] = 'Amount paid cannot exceed the total transaction amount.';
        }

        return $errors;
    }

    /**
     * Verify a YYYY-MM-DD string represents an actual calendar date (rejects e.g. 2026-02-31).
     */
    public static function isValidCalendarDate(string $date): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Map payment status to a Bootstrap badge CSS class.
     */
    public static function statusBadgeClass(string $status): string
    {
        return match ($status) {
            'Paid'      => 'bg-success',
            'Partial'   => 'bg-warning text-dark',
            'Pending'   => 'bg-secondary',
            'Cancelled' => 'bg-danger',
            default     => 'bg-secondary',
        };
    }
}
