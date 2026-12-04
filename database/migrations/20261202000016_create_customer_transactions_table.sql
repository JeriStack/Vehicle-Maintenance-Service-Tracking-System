-- Migration: 20261202000016_create_customer_transactions_table.sql
-- Description: Creates owner-scoped customer_transactions table for billing, rentals, parts sales, and receipts.
-- Compatibility: MySQL 8.0+ and MariaDB 10.4+

CREATE TABLE IF NOT EXISTS `customer_transactions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `vehicle_id` INT NULL,
    `service_record_id` INT NULL,
    `reference_no` VARCHAR(40) NOT NULL,
    `customer_name` VARCHAR(150) NOT NULL,
    `customer_contact` VARCHAR(120) NULL,
    `transaction_type` VARCHAR(60) NOT NULL DEFAULT 'Service Billing',
    `description` TEXT NULL,
    `amount` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `amount_paid` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Cash',
    `payment_status` ENUM('Pending', 'Partial', 'Paid', 'Cancelled') NOT NULL DEFAULT 'Pending',
    `transaction_date` DATE NOT NULL,
    `notes` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_ct_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_ct_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_ct_service_record` FOREIGN KEY (`service_record_id`) REFERENCES `service_records` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    UNIQUE KEY `uk_ct_reference_no` (`reference_no`),
    INDEX `idx_ct_user_date` (`user_id`, `transaction_date`),
    INDEX `idx_ct_user_status` (`user_id`, `payment_status`),
    INDEX `idx_ct_vehicle_id` (`vehicle_id`),
    INDEX `idx_ct_service_id` (`service_record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
