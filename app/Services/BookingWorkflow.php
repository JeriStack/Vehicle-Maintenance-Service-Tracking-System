<?php
declare(strict_types=1);

namespace VMS\Services;

/**
 * Class BookingWorkflow
 *
 * Domain state machine and validation engine for advance customer service bookings
 * and real-time service progress tracking.
 */
class BookingWorkflow
{
    public const STATUSES = [
        'Pending',
        'Confirmed',
        'Checked In',
        'In Progress',
        'Quality Check',
        'Ready for Pickup',
        'Completed',
        'Cancelled',
    ];

    /** Ordered active progress milestones (excluding Cancelled) */
    public const PROGRESS_STAGES = [
        'Pending'          => 10,
        'Confirmed'        => 25,
        'Checked In'       => 40,
        'In Progress'      => 65,
        'Quality Check'    => 85,
        'Ready for Pickup' => 95,
        'Completed'        => 100,
    ];

    public const TIME_SLOTS = [
        '08:00' => '8:00 AM',
        '09:00' => '9:00 AM',
        '10:00' => '10:00 AM',
        '11:00' => '11:00 AM',
        '13:00' => '1:00 PM',
        '14:00' => '2:00 PM',
        '15:00' => '3:00 PM',
        '16:00' => '4:00 PM',
    ];

    /**
     * Generate a unique booking tracking code (BK-YYYYMMDD-XXXXXX).
     */
    public static function generateBookingCode(?string $dateYmd = null): string
    {
        $datePart = $dateYmd ?? date('Ymd');
        $rand = strtoupper(bin2hex(random_bytes(3)));
        return sprintf('BK-%s-%s', $datePart, $rand);
    }

    /**
     * Map booking status to progress percentage (0-100).
     */
    public static function progressForStatus(string $status): int
    {
        if ($status === 'Cancelled') {
            return 0;
        }
        return self::PROGRESS_STAGES[$status] ?? 10;
    }

    /**
     * Return 0-based index of a stage in the active timeline (-1 if Cancelled/unknown).
     */
    public static function stageIndex(string $status): int
    {
        $keys = array_keys(self::PROGRESS_STAGES);
        $idx = array_search($status, $keys, true);
        return $idx === false ? -1 : (int) $idx;
    }

    /**
     * Return the immediate next stage in the active workflow, or null if terminal/unknown.
     */
    public static function nextStage(string $status): ?string
    {
        $keys = array_keys(self::PROGRESS_STAGES);
        $idx = array_search($status, $keys, true);
        if ($idx === false || $idx >= count($keys) - 1) {
            return null;
        }
        return $keys[$idx + 1];
    }

    /**
     * Determine if a customer can still cancel their own booking.
     */
    public static function canCustomerCancel(string $status): bool
    {
        return in_array($status, ['Pending', 'Confirmed'], true);
    }

    /**
     * Determine if a customer can reschedule their appointment date/time.
     */
    public static function canCustomerReschedule(string $status): bool
    {
        return in_array($status, ['Pending', 'Confirmed'], true);
    }

    /**
     * Determine if a customer can post a follow-up message/note to the shop on this booking.
     */
    public static function canCustomerMessage(string $status): bool
    {
        return in_array($status, ['Pending', 'Confirmed', 'Checked In', 'In Progress', 'Quality Check', 'Ready for Pickup'], true);
    }

    /**
     * Validate a customer reschedule request (date + time slot).
     *
     * @return string[]
     */
    public static function validateReschedulePayload(string $preferredDate, string $preferredTime): array
    {
        $errors = [];
        $preferredDate = trim($preferredDate);
        $preferredTime = trim($preferredTime);

        if (!TransactionCalculator::isValidCalendarDate($preferredDate)) {
            $errors[] = 'Please select a valid appointment date.';
        }
        if ($preferredTime === '' || !array_key_exists($preferredTime, self::TIME_SLOTS)) {
            $errors[] = 'Please select a valid appointment time slot.';
        }

        return $errors;
    }

    /**
     * Allowed next statuses a shop owner can transition a booking into.
     *
     * @return string[]
     */
    public static function allowedOwnerStatuses(string $currentStatus): array
    {
        if ($currentStatus === 'Completed' || $currentStatus === 'Cancelled') {
            return [$currentStatus];
        }
        return self::STATUSES;
    }

    /**
     * Validate customer booking submission payload.
     *
     * @param array<string, mixed> $input
     * @return string[]
     */
    public static function validateBookingPayload(array $input): array
    {
        $errors = [];

        if ((int) ($input['shop_owner_id'] ?? 0) <= 0) {
            $errors[] = 'Please select a shop owner to book with.';
        }

        $serviceType = trim((string) ($input['service_type'] ?? ''));
        if ($serviceType === '') {
            $errors[] = 'Please select or enter a service type.';
        } elseif (mb_strlen($serviceType) > 120) {
            $errors[] = 'Service type must not exceed 120 characters.';
        }

        if (trim((string) ($input['vehicle_make'] ?? '')) === '') {
            $errors[] = 'Vehicle make is required.';
        }
        if (trim((string) ($input['vehicle_model'] ?? '')) === '') {
            $errors[] = 'Vehicle model is required.';
        }
        if (trim((string) ($input['plate_number'] ?? '')) === '') {
            $errors[] = 'Vehicle plate number is required.';
        }

        $year = $input['vehicle_year'] ?? null;
        if ($year !== null && $year !== '') {
            $y = (int) $year;
            if ($y < 1950 || $y > ((int) date('Y') + 2)) {
                $errors[] = 'Please enter a valid vehicle year.';
            }
        }

        $preferredDate = trim((string) ($input['preferred_date'] ?? ''));
        if (!TransactionCalculator::isValidCalendarDate($preferredDate)) {
            $errors[] = 'Please select a valid preferred appointment date.';
        }

        $preferredTime = trim((string) ($input['preferred_time'] ?? ''));
        if ($preferredTime === '' || !array_key_exists($preferredTime, self::TIME_SLOTS)) {
            $errors[] = 'Please select a valid appointment time slot.';
        }

        return $errors;
    }

    /**
     * Bootstrap badge class for booking status.
     */
    public static function statusBadgeClass(string $status): string
    {
        return match ($status) {
            'Pending'          => 'bg-secondary',
            'Confirmed'        => 'bg-info text-dark',
            'Checked In'       => 'bg-primary',
            'In Progress'      => 'bg-warning text-dark',
            'Quality Check'    => 'bg-primary',
            'Ready for Pickup' => 'bg-success',
            'Completed'        => 'bg-success',
            'Cancelled'        => 'bg-danger',
            default            => 'bg-secondary',
        };
    }

    /**
     * Bootstrap icon class for each stage.
     */
    public static function stageIcon(string $status): string
    {
        return match ($status) {
            'Pending'          => 'bi-clock-history',
            'Confirmed'        => 'bi-calendar-check',
            'Checked In'       => 'bi-box-arrow-in-right',
            'In Progress'      => 'bi-wrench-adjustable',
            'Quality Check'    => 'bi-shield-check',
            'Ready for Pickup' => 'bi-bell-fill',
            'Completed'        => 'bi-check-circle-fill',
            'Cancelled'        => 'bi-x-circle-fill',
            default            => 'bi-circle',
        };
    }
}
