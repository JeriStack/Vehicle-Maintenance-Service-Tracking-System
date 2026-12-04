<?php
declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;
use VMS\Services\BookingWorkflow;

class BookingWorkflowTest extends TestCase
{
    public function testGenerateBookingCodeFormat(): void
    {
        $code = BookingWorkflow::generateBookingCode('20261204');
        $this->assertTrue((bool) preg_match('/^BK-20261204-[A-F0-9]{6}$/', $code));

        $code2 = BookingWorkflow::generateBookingCode('20261204');
        $this->assertTrue($code !== $code2, 'Generated booking codes should be unique');
    }

    public function testProgressForStatusMapping(): void
    {
        $this->assertSame(10, BookingWorkflow::progressForStatus('Pending'));
        $this->assertSame(25, BookingWorkflow::progressForStatus('Confirmed'));
        $this->assertSame(40, BookingWorkflow::progressForStatus('Checked In'));
        $this->assertSame(65, BookingWorkflow::progressForStatus('In Progress'));
        $this->assertSame(85, BookingWorkflow::progressForStatus('Quality Check'));
        $this->assertSame(95, BookingWorkflow::progressForStatus('Ready for Pickup'));
        $this->assertSame(100, BookingWorkflow::progressForStatus('Completed'));
        $this->assertSame(0, BookingWorkflow::progressForStatus('Cancelled'));
        $this->assertSame(10, BookingWorkflow::progressForStatus('Unknown'));
    }

    public function testStageIndexOrder(): void
    {
        $this->assertSame(0, BookingWorkflow::stageIndex('Pending'));
        $this->assertSame(3, BookingWorkflow::stageIndex('In Progress'));
        $this->assertSame(6, BookingWorkflow::stageIndex('Completed'));
        $this->assertSame(-1, BookingWorkflow::stageIndex('Cancelled'));
        $this->assertSame(-1, BookingWorkflow::stageIndex('Invalid'));
    }

    public function testCanCustomerCancelOnlyBeforeCheckIn(): void
    {
        $this->assertTrue(BookingWorkflow::canCustomerCancel('Pending'));
        $this->assertTrue(BookingWorkflow::canCustomerCancel('Confirmed'));
        $this->assertFalse(BookingWorkflow::canCustomerCancel('Checked In'));
        $this->assertFalse(BookingWorkflow::canCustomerCancel('In Progress'));
        $this->assertFalse(BookingWorkflow::canCustomerCancel('Quality Check'));
        $this->assertFalse(BookingWorkflow::canCustomerCancel('Ready for Pickup'));
        $this->assertFalse(BookingWorkflow::canCustomerCancel('Completed'));
        $this->assertFalse(BookingWorkflow::canCustomerCancel('Cancelled'));
    }

    public function testAllowedOwnerStatusesLocksTerminalStates(): void
    {
        $this->assertEquals(['Completed'], BookingWorkflow::allowedOwnerStatuses('Completed'));
        $this->assertEquals(['Cancelled'], BookingWorkflow::allowedOwnerStatuses('Cancelled'));
        $this->assertEquals(BookingWorkflow::STATUSES, BookingWorkflow::allowedOwnerStatuses('In Progress'));
    }

    public function testValidateBookingPayloadAcceptsValidRequest(): void
    {
        $errors = BookingWorkflow::validateBookingPayload([
            'shop_owner_id'  => 1,
            'service_type'   => 'Oil & Filter Change',
            'vehicle_make'   => 'Toyota',
            'vehicle_model'  => 'Vios',
            'vehicle_year'   => 2023,
            'plate_number'   => 'ABC-1234',
            'preferred_date' => '2026-12-10',
            'preferred_time' => '10:00',
        ]);

        $this->assertSame([], $errors);
    }

    public function testValidateBookingPayloadRejectsInvalidInputs(): void
    {
        $errors = BookingWorkflow::validateBookingPayload([
            'shop_owner_id'  => 0,
            'service_type'   => '',
            'vehicle_make'   => '',
            'vehicle_model'  => '',
            'vehicle_year'   => 1899,
            'plate_number'   => '',
            'preferred_date' => '2026-02-30',
            'preferred_time' => '23:00',
        ]);

        $this->assertTrue(count($errors) >= 7);
    }

    public function testStatusBadgeAndIconHelpers(): void
    {
        $this->assertSame('bg-warning text-dark', BookingWorkflow::statusBadgeClass('In Progress'));
        $this->assertSame('bg-danger', BookingWorkflow::statusBadgeClass('Cancelled'));
        $this->assertSame('bi-wrench-adjustable', BookingWorkflow::stageIcon('In Progress'));
        $this->assertSame('bi-check-circle-fill', BookingWorkflow::stageIcon('Completed'));
    }
}
