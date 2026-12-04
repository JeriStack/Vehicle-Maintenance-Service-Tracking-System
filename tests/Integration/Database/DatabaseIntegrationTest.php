<?php
declare(strict_types=1);

namespace Tests\Integration\Database;

use PDO;
use PDOException;
use Tests\TestCase;
use VMS\Core\Config;
use VMS\Core\MigrationRunner;
use Database\Seeders\MaintenanceTypeSeeder;

/**
 * Class DatabaseIntegrationTest
 *
 * Dedicated database integration test suite verifying schema migrations, referential integrity,
 * unique constraints, indexing, and seed idempotency against a disposable test database.
 */
class DatabaseIntegrationTest extends TestCase
{
    private static ?PDO $testDb = null;
    private static ?PDO $serverDb = null;
    private static string $testDbName = 'vms_disposable_test_db';
    private static bool $dbAvailable = false;

    public static function setUpBeforeClass(): void
    {
        $host = (string) Config::get('database.host', '127.0.0.1');
        $port = (int) Config::get('database.port', 3306);
        $user = (string) Config::get('database.username', 'root');
        $pass = (string) Config::get('database.password', '');

        try {
            self::$serverDb = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 3,
            ]);

            // Create disposable test database
            self::$serverDb->exec("CREATE DATABASE IF NOT EXISTS `" . self::$testDbName . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");

            self::$testDb = new PDO("mysql:host={$host};port={$port};dbname=" . self::$testDbName . ";charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            self::$dbAvailable = true;
        } catch (PDOException $e) {
            self::$dbAvailable = false;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$serverDb !== null && self::$dbAvailable) {
            try {
                self::$serverDb->exec("DROP DATABASE IF EXISTS `" . self::$testDbName . "`;");
            } catch (PDOException $e) {
                // Ignore cleanup error
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$dbAvailable) {
            $this->markTestSkipped("Database server is not accessible in this execution context.");
        }
    }

    /**
     * 1. Test Clean Migration Execution & Table Existence (13.1)
     */
    public function testFreshDatabaseMigrationsAndTableEngines(): void
    {
        $migrationsPath = dirname(__DIR__, 3) . '/database/migrations';
        $runner = new MigrationRunner(self::$testDb, $migrationsPath);

        $executed = $runner->migrate();
        $this->assertTrue(count($executed) >= 12, "All migrations should execute against empty database");

        $expectedTables = [
            'users',
            'maintenance_types',
            'vehicles',
            'vehicle_mileage_logs',
            'service_records',
            'maintenance_schedules',
            'notifications',
            'notification_settings',
            'vehicle_preferences',
            'audit_logs',
            'remember_tokens',
            'password_resets',
            'realtime_events',
        ];

        foreach ($expectedTables as $table) {
            $stmt = self::$testDb->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . self::$testDbName . "' AND TABLE_NAME = '{$table}'");
            $engine = $stmt->fetchColumn();
            $this->assertTrue($engine === 'InnoDB', "Table '{$table}' must exist and use InnoDB engine");
        }

        // Verify migrations tracking table
        $applied = $runner->getAppliedMigrations();
        $this->assertTrue(count($applied) === count($executed), "Migrations table must record all applied migrations");
    }

    /**
     * 2. Test User Constraints & Email Normalization (13.2)
     */
    public function testUserConstraintsAndNormalizedEmail(): void
    {
        $stmt = self::$testDb->prepare("
            INSERT INTO users (full_name, email, email_normalized, password, role, status)
            VALUES (?, ?, ?, ?, 'user', 'active')
        ");
        $stmt->execute(['John Doe', 'John.Doe@Example.com', 'john.doe@example.com', 'hashed_pass_123']);
        $userId = (int) self::$testDb->lastInsertId();
        $this->assertTrue($userId > 0, "User should be inserted successfully");

        // Duplicate normalized email must fail
        $duplicateRejected = false;
        try {
            $stmt->execute(['Johnny D', 'JOHN.DOE@example.com', 'john.doe@example.com', 'hashed_pass_456']);
        } catch (PDOException $e) {
            $duplicateRejected = true;
        }
        $this->assertTrue($duplicateRejected, "Duplicate normalized email must be rejected by unique constraint");
    }

    /**
     * 3. Test Vehicle Constraints & Owner-Scoped Plate Uniqueness (13.3)
     */
    public function testVehicleOwnerScopedPlateUniqueness(): void
    {
        $u1 = (int) self::$testDb->query("SELECT id FROM users LIMIT 1")->fetchColumn();

        // Create second user
        $ins = self::$testDb->prepare("INSERT INTO users (full_name, email, email_normalized, password) VALUES (?, ?, ?, ?)");
        $ins->execute(['Second User', 'user2@example.com', 'user2@example.com', 'pass123']);
        $u2 = (int) self::$testDb->lastInsertId();

        $vehIns = self::$testDb->prepare("
            INSERT INTO vehicles (user_id, plate_number, plate_number_normalized, vehicle_type, make, model, year, registration_expiry, current_mileage)
            VALUES (?, ?, ?, 'Sedan', 'Toyota', 'Corolla', 2022, '2027-01-01', 15000)
        ");

        // User 1 registers plate ABC-123
        $vehIns->execute([$u1, 'ABC-123', 'ABC123']);
        $v1 = (int) self::$testDb->lastInsertId();
        $this->assertTrue($v1 > 0, "Vehicle for User 1 must be inserted");

        // User 1 attempts to register same plate ABC 123 (same normalized plate) -> Must FAIL
        $ownerDupRejected = false;
        try {
            $vehIns->execute([$u1, 'ABC 123', 'ABC123']);
        } catch (PDOException $e) {
            $ownerDupRejected = true;
        }
        $this->assertTrue($ownerDupRejected, "Same owner registering duplicate normalized plate must be rejected");

        // User 2 registers SAME normalized plate -> Must SUCCEED (owner-scoped)
        $diffOwnerAccepted = false;
        try {
            $vehIns->execute([$u2, 'ABC-123', 'ABC123']);
            $diffOwnerAccepted = true;
        } catch (PDOException $e) {
            $diffOwnerAccepted = false;
        }
        $this->assertTrue($diffOwnerAccepted, "Different owner registering same plate must be accepted");

        // Invalid owner foreign key -> Must FAIL
        $invalidOwnerRejected = false;
        try {
            $vehIns->execute([999999, 'XYZ-999', 'XYZ999']);
        } catch (PDOException $e) {
            $invalidOwnerRejected = true;
        }
        $this->assertTrue($invalidOwnerRejected, "Vehicle with invalid user_id must be rejected by foreign key");
    }

    /**
     * 4. Test Vehicle Mileage History Logs (13.4)
     */
    public function testVehicleMileageHistoryLogging(): void
    {
        $vehId = (int) self::$testDb->query("SELECT id FROM vehicles LIMIT 1")->fetchColumn();
        $userId = (int) self::$testDb->query("SELECT id FROM users LIMIT 1")->fetchColumn();

        $stmt = self::$testDb->prepare("
            INSERT INTO vehicle_mileage_logs (vehicle_id, mileage, source, recorded_by_user_id)
            VALUES (?, ?, 'MANUAL', ?)
        ");
        $stmt->execute([$vehId, 16500, $userId]);
        $logId = (int) self::$testDb->lastInsertId();
        $this->assertTrue($logId > 0, "Mileage log entry must be created");

        // Foreign key to vehicle enforced
        $fkRejected = false;
        try {
            $stmt->execute([999999, 20000, $userId]);
        } catch (PDOException $e) {
            $fkRejected = true;
        }
        $this->assertTrue($fkRejected, "Mileage log with invalid vehicle_id must fail FK check");
    }

    /**
     * 5. Test Service Records & Financial Decimal Precision (13.5)
     */
    public function testServiceRecordsAndDecimalPrecision(): void
    {
        $seeder = new MaintenanceTypeSeeder(self::$testDb);
        $seeder->run();

        $vehId = (int) self::$testDb->query("SELECT id FROM vehicles LIMIT 1")->fetchColumn();
        $mtId = (int) self::$testDb->query("SELECT id FROM maintenance_types WHERE code = 'oil-change'")->fetchColumn();

        $stmt = self::$testDb->prepare("
            INSERT INTO service_records (vehicle_id, maintenance_type_id, service_type, service_date, mileage, cost, status)
            VALUES (?, ?, 'Oil Change', '2026-05-01', 17000, ?, 'Completed')
        ");
        $stmt->execute([$vehId, $mtId, 1250.75]);
        $srvId = (int) self::$testDb->lastInsertId();
        $this->assertTrue($srvId > 0, "Service record should be created");

        // Verify decimal precision preserved
        $cost = self::$testDb->query("SELECT cost FROM service_records WHERE id = {$srvId}")->fetchColumn();
        $this->assertTrue($cost === '1250.75', "Financial cost must preserve 2 decimal places in DECIMAL(10,2)");
    }

    /**
     * 6. Test Maintenance Schedules Lifecycle & Triggers (13.6)
     */
    public function testMaintenanceSchedulesTriggers(): void
    {
        $vehId = (int) self::$testDb->query("SELECT id FROM vehicles LIMIT 1")->fetchColumn();
        $mtId = (int) self::$testDb->query("SELECT id FROM maintenance_types WHERE code = 'tire-rotation'")->fetchColumn();

        $stmt = self::$testDb->prepare("
            INSERT INTO maintenance_schedules (vehicle_id, maintenance_type_id, title, next_service_date, next_service_mileage, status)
            VALUES (?, ?, ?, ?, ?, 'ACTIVE')
        ");

        // Date-only trigger
        $stmt->execute([$vehId, $mtId, 'Tire Rotation Date Only', '2026-12-01', null]);
        $s1 = (int) self::$testDb->lastInsertId();
        $this->assertTrue($s1 > 0, "Date-only schedule must succeed");

        // Mileage-only trigger
        $stmt->execute([$vehId, $mtId, 'Tire Rotation Mileage Only', null, 25000]);
        $s2 = (int) self::$testDb->lastInsertId();
        $this->assertTrue($s2 > 0, "Mileage-only schedule must succeed");

        // Combined trigger
        $stmt->execute([$vehId, $mtId, 'Tire Rotation Combined', '2026-12-01', 25000]);
        $s3 = (int) self::$testDb->lastInsertId();
        $this->assertTrue($s3 > 0, "Combined trigger schedule must succeed");
    }

    /**
     * 7. Test Notification Deduplication Constraint (13.7)
     */
    public function testNotificationDeduplicationConstraint(): void
    {
        $userId = (int) self::$testDb->query("SELECT id FROM users LIMIT 1")->fetchColumn();
        $dedupeKey = hash('sha256', 'schedule_1_reminder_7_days_2026-11-05');

        $stmt = self::$testDb->prepare("
            INSERT INTO notifications (user_id, type, title, message, dedupe_key, is_read)
            VALUES (?, 'REMINDER', 'Service Due', 'Your tire rotation is due soon', ?, 0)
        ");
        $stmt->execute([$userId, $dedupeKey]);
        $notifId = (int) self::$testDb->lastInsertId();
        $this->assertTrue($notifId > 0, "First notification must insert successfully");

        // Duplicate dedupe_key must be rejected
        $dupRejected = false;
        try {
            $stmt->execute([$userId, $dedupeKey]);
        } catch (PDOException $e) {
            $dupRejected = true;
        }
        $this->assertTrue($dupRejected, "Duplicate notification dedupe_key must be rejected by unique constraint");
    }

    /**
     * 8. Test One-to-One Settings & Preferences (13.8)
     */
    public function testOneToOneSettingsAndPreferences(): void
    {
        $userId = (int) self::$testDb->query("SELECT id FROM users LIMIT 1")->fetchColumn();

        $stmt = self::$testDb->prepare("
            INSERT INTO notification_settings (user_id, reminder_days) VALUES (?, 7)
        ");
        $stmt->execute([$userId]);
        $this->assertTrue((int) self::$testDb->lastInsertId() > 0, "Notification settings inserted");

        // Second insert for same user must FAIL
        $dupSettingsRejected = false;
        try {
            $stmt->execute([$userId]);
        } catch (PDOException $e) {
            $dupSettingsRejected = true;
        }
        $this->assertTrue($dupSettingsRejected, "Duplicate settings for same user must be rejected (1:1)");

        // Vehicle preferences 1:1
        $prefStmt = self::$testDb->prepare("
            INSERT INTO vehicle_preferences (user_id, default_service_interval, default_mileage_interval)
            VALUES (?, 6, 5000)
        ");
        $prefStmt->execute([$userId]);
        $this->assertTrue((int) self::$testDb->lastInsertId() > 0, "Vehicle preferences inserted");

        $dupPrefRejected = false;
        try {
            $prefStmt->execute([$userId]);
        } catch (PDOException $e) {
            $dupPrefRejected = true;
        }
        $this->assertTrue($dupPrefRejected, "Duplicate preferences for same user must be rejected (1:1)");
    }

    /**
     * 9. Test Audit Log Actor Preservation (13.9)
     */
    public function testAuditLogActorPreservation(): void
    {
        // System daemon event (NULL user_id)
        $stmt = self::$testDb->prepare("
            INSERT INTO audit_logs (user_id, actor_type, action, table_name)
            VALUES (NULL, 'SYSTEM_DAEMON', 'Automated Daily Reminder Run', 'notifications')
        ");
        $stmt->execute();
        $logId = (int) self::$testDb->lastInsertId();
        $this->assertTrue($logId > 0, "System daemon audit event with NULL user_id must succeed");

        $actorType = self::$testDb->query("SELECT actor_type FROM audit_logs WHERE id = {$logId}")->fetchColumn();
        $this->assertTrue($actorType === 'SYSTEM_DAEMON', "Actor type must be SYSTEM_DAEMON");
    }

    /**
     * 10. Test Foreign Key Deletion Integrity (13.10)
     */
    public function testForeignKeyDeletionIntegrity(): void
    {
        $vehId = (int) self::$testDb->query("SELECT id FROM vehicles LIMIT 1")->fetchColumn();

        // Soft-archiving a vehicle must preserve service records
        self::$testDb->exec("UPDATE vehicles SET status = 'archived' WHERE id = {$vehId}");
        $status = self::$testDb->query("SELECT status FROM vehicles WHERE id = {$vehId}")->fetchColumn();
        $this->assertTrue($status === 'archived', "Vehicle should be marked archived");

        $serviceCount = (int) self::$testDb->query("SELECT COUNT(*) FROM service_records WHERE vehicle_id = {$vehId}")->fetchColumn();
        $this->assertTrue($serviceCount > 0, "Vehicle archival must NOT delete service history");

        $mileageCount = (int) self::$testDb->query("SELECT COUNT(*) FROM vehicle_mileage_logs WHERE vehicle_id = {$vehId}")->fetchColumn();
        $this->assertTrue($mileageCount > 0, "Vehicle archival must NOT delete mileage logs");
    }

    /**
     * 11. Test Auth Security Tables and Composite Indexes (Migrations 14 & 15)
     */
    public function testAuthSecuritySchemaAndCompositeIndexes(): void
    {
        $authVersionCol = self::$testDb->query("
            SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'auth_version'
        ")->fetchColumn();
        $this->assertSame(1, (int) $authVersionCol, "users.auth_version column must exist");

        foreach (['login_attempts', 'system_settings'] as $table) {
            $exists = self::$testDb->query("SHOW TABLES LIKE '{$table}'")->fetchColumn();
            $this->assertSame($table, $exists, "Security table '{$table}' must exist");
        }

        $expectedIndexes = [
            ['vehicles', 'idx_vehicles_user_status'],
            ['notifications', 'idx_notif_user_read_created'],
            ['audit_logs', 'idx_audit_table_record'],
            ['audit_logs', 'idx_audit_user_created'],
        ];

        foreach ($expectedIndexes as [$table, $indexName]) {
            $idxCount = (int) self::$testDb->query("
                SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND INDEX_NAME = '{$indexName}'
            ")->fetchColumn();
            $this->assertTrue($idxCount > 0, "Composite index {$table}.{$indexName} must exist");
        }

        $redundantIdx = (int) self::$testDb->query("
            SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'system_settings' AND INDEX_NAME = 'idx_sys_key'
        ")->fetchColumn();
        $this->assertSame(0, $redundantIdx, "Redundant idx_sys_key index on system_settings must be removed");
    }

    /**
     * 12. Test Customer Transactions Table, FKs, and Unique Reference Constraint (Migration 16)
     */
    public function testCustomerTransactionsTableAndConstraints(): void
    {
        $exists = self::$testDb->query("SHOW TABLES LIKE 'customer_transactions'")->fetchColumn();
        $this->assertSame('customer_transactions', $exists, "Table 'customer_transactions' must exist");

        $userId = (int) self::$testDb->query("SELECT id FROM users LIMIT 1")->fetchColumn();
        $vehId = (int) self::$testDb->query("SELECT id FROM vehicles LIMIT 1")->fetchColumn();

        $ins = self::$testDb->prepare("
            INSERT INTO customer_transactions (
                user_id, vehicle_id, reference_no, customer_name, transaction_type,
                amount, amount_paid, payment_method, payment_status, transaction_date
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([$userId, $vehId, 'TXN-20261202-AABBCC', 'Maria Santos', 'Service Billing', 2500.50, 1000.00, 'GCash', 'Partial', '2026-12-02']);
        $txId = (int) self::$testDb->lastInsertId();
        $this->assertTrue($txId > 0, "Valid customer transaction insert must succeed");

        $dupRejected = false;
        try {
            $ins->execute([$userId, $vehId, 'TXN-20261202-AABBCC', 'Duplicate Ref', 'Parts Sale', 500.00, 500.00, 'Cash', 'Paid', '2026-12-02']);
        } catch (PDOException $e) {
            $dupRejected = true;
        }
        $this->assertTrue($dupRejected, "Duplicate reference_no must be rejected by unique constraint");
    }

    /**
     * 13. Test Customer Transaction Payments Ledger and Cascade Integrity (Migration 17)
     */
    public function testCustomerTransactionPaymentsLedger(): void
    {
        $exists = self::$testDb->query("SHOW TABLES LIKE 'customer_transaction_payments'")->fetchColumn();
        $this->assertSame('customer_transaction_payments', $exists, "Table 'customer_transaction_payments' must exist");

        $tx = self::$testDb->query("SELECT id, user_id FROM customer_transactions LIMIT 1")->fetch();
        $this->assertNotNull($tx, "Parent customer_transactions row should exist");

        $ins = self::$testDb->prepare("
            INSERT INTO customer_transaction_payments (transaction_id, user_id, amount, payment_method, payment_reference, notes)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([$tx['id'], $tx['user_id'], 1000.00, 'GCash', 'GCASH-998877', 'Initial installment']);
        $ins->execute([$tx['id'], $tx['user_id'], 1500.50, 'Cash', null, 'Final balance']);

        $sum = (float) self::$testDb->query("SELECT SUM(amount) FROM customer_transaction_payments WHERE transaction_id = " . (int) $tx['id'])->fetchColumn();
        $this->assertSame(2500.50, round($sum, 2), "Payment ledger sum must preserve decimal precision");

        // Deleting parent transaction must cascade delete payment ledger rows
        self::$testDb->exec("DELETE FROM customer_transactions WHERE id = " . (int) $tx['id']);
        $remaining = (int) self::$testDb->query("SELECT COUNT(*) FROM customer_transaction_payments WHERE transaction_id = " . (int) $tx['id'])->fetchColumn();
        $this->assertSame(0, $remaining, "Deleting parent transaction must cascade delete payment ledger entries");
    }

    /**
     * 14. Test Customer Role, Service Bookings, and Progress Timeline Cascade (Migration 18)
     */
    public function testServiceBookingsAndProgressTimeline(): void
    {
        foreach (['service_bookings', 'service_booking_updates'] as $table) {
            $exists = self::$testDb->query("SHOW TABLES LIKE '{$table}'")->fetchColumn();
            $this->assertSame($table, $exists, "Table '{$table}' must exist");
        }

        // Insert a customer user
        $uIns = self::$testDb->prepare("
            INSERT INTO users (full_name, email, email_normalized, password, role, status)
            VALUES (?, ?, ?, ?, 'customer', 'active')
        ");
        $uIns->execute(['Test Customer', 'cust@example.com', 'cust@example.com', 'hashed_pw']);
        $customerId = (int) self::$testDb->lastInsertId();
        $this->assertTrue($customerId > 0, "Customer role user must be accepted by users.role ENUM");

        $ownerId = (int) self::$testDb->query("SELECT id FROM users WHERE role = 'user' LIMIT 1")->fetchColumn();
        $this->assertTrue($ownerId > 0, "Shop owner user should exist");

        $bIns = self::$testDb->prepare("
            INSERT INTO service_bookings (
                booking_code, customer_id, shop_owner_id, service_type,
                vehicle_make, vehicle_model, vehicle_year, plate_number,
                preferred_date, preferred_time, status, progress_percent, estimated_cost
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $bIns->execute([
            'BK-20261204-TEST01', $customerId, $ownerId, 'Oil & Filter Change',
            'Toyota', 'Vios', 2023, 'ABC-9999',
            '2026-12-10', '10:00', 'Pending', 10, 2500.00
        ]);
        $bookingId = (int) self::$testDb->lastInsertId();
        $this->assertTrue($bookingId > 0, "Service booking must insert successfully");

        // Duplicate booking_code must fail
        $dupRejected = false;
        try {
            $bIns->execute([
                'BK-20261204-TEST01', $customerId, $ownerId, 'Brake Check',
                'Honda', 'City', 2022, 'XYZ-1111',
                '2026-12-11', '14:00', 'Pending', 10, 1800.00
            ]);
        } catch (PDOException $e) {
            $dupRejected = true;
        }
        $this->assertTrue($dupRejected, "Duplicate booking_code must be rejected by unique constraint");

        // Add timeline updates
        $updIns = self::$testDb->prepare("
            INSERT INTO service_booking_updates (booking_id, updated_by_user_id, status, progress_percent, note)
            VALUES (?, ?, ?, ?, ?)
        ");
        $updIns->execute([$bookingId, $customerId, 'Pending', 10, 'Booking submitted']);
        $updIns->execute([$bookingId, $ownerId, 'In Progress', 65, 'Oil change started']);

        $updCount = (int) self::$testDb->query("SELECT COUNT(*) FROM service_booking_updates WHERE booking_id = {$bookingId}")->fetchColumn();
        $this->assertSame(2, $updCount, "Both timeline entries must be persisted");

        // Deleting parent booking must cascade delete timeline updates
        self::$testDb->exec("DELETE FROM service_bookings WHERE id = {$bookingId}");
        $remainingUpdates = (int) self::$testDb->query("SELECT COUNT(*) FROM service_booking_updates WHERE booking_id = {$bookingId}")->fetchColumn();
        $this->assertSame(0, $remainingUpdates, "Deleting booking must cascade delete progress updates");
    }

    /**
     * 15. Test Remember Me Token Issue, Rolling Rotation, and Replay/Theft Revocation
     */
    public function testRememberMeIssueVerifyRotateAndTheftRevocation(): void
    {
        $userId = (int) self::$testDb->query("SELECT id FROM users WHERE status = 'active' LIMIT 1")->fetchColumn();
        $this->assertTrue($userId > 0, "An active user should exist");

        // 1. Issue token
        $issued = \VMS\Security\RememberMeService::issueToken(self::$testDb, $userId, 3600);
        $this->assertSame(1, \VMS\Security\RememberMeService::countActiveTokensForUser(self::$testDb, $userId));

        // 2. Verify and rotate token
        $restored = \VMS\Security\RememberMeService::verifyAndRotate(self::$testDb, $issued['cookie_value'], 3600);
        $this->assertNotNull($restored, "Valid Remember Me cookie must restore user");
        $this->assertSame($userId, $restored['user']['id']);
        $this->assertTrue($restored['new_cookie_value'] !== $issued['cookie_value'], "Validator must rotate on verification");

        // 3. Replaying the old (rotated-out) cookie must fail AND revoke all tokens for this user (theft protection)
        $replayed = \VMS\Security\RememberMeService::verifyAndRotate(self::$testDb, $issued['cookie_value'], 3600);
        $this->assertNull($replayed, "Replayed old validator must be rejected");
        $this->assertSame(0, \VMS\Security\RememberMeService::countActiveTokensForUser(self::$testDb, $userId), "Replay attempt must revoke all active remember tokens for user");
    }
}
