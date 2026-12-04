-- Migration: 20261204000018_add_customer_role_and_service_bookings.sql
-- Description: Adds 'customer' role to users, creates service_bookings and service_booking_updates
--              tables for advance service booking and real-time progress tracking.
-- Compatibility: MySQL 8.0+ and MariaDB 10.4+

-- 1. Expand users.role ENUM to include 'customer'
ALTER TABLE `users`
    MODIFY COLUMN `role` ENUM('user', 'admin', 'customer') NOT NULL DEFAULT 'user';

-- 2. Create service_bookings table
CREATE TABLE IF NOT EXISTS `service_bookings` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `booking_code` VARCHAR(40) NOT NULL,
    `customer_id` INT NOT NULL,
    `shop_owner_id` INT NOT NULL,
    `maintenance_type_id` INT NULL,
    `service_type` VARCHAR(120) NOT NULL,
    `vehicle_make` VARCHAR(100) NOT NULL,
    `vehicle_model` VARCHAR(100) NOT NULL,
    `vehicle_year` INT NULL,
    `plate_number` VARCHAR(50) NOT NULL,
    `preferred_date` DATE NOT NULL,
    `preferred_time` VARCHAR(20) NOT NULL DEFAULT '09:00',
    `customer_notes` TEXT NULL,
    `status` ENUM('Pending', 'Confirmed', 'Checked In', 'In Progress', 'Quality Check', 'Ready for Pickup', 'Completed', 'Cancelled') NOT NULL DEFAULT 'Pending',
    `progress_percent` TINYINT UNSIGNED NOT NULL DEFAULT 10,
    `estimated_cost` DECIMAL(10, 2) NULL,
    `final_cost` DECIMAL(10, 2) NULL,
    `owner_notes` TEXT NULL,
    `estimated_completion` DATETIME NULL,
    `transaction_id` INT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_sb_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_sb_owner` FOREIGN KEY (`shop_owner_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_sb_mt` FOREIGN KEY (`maintenance_type_id`) REFERENCES `maintenance_types` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_sb_tx` FOREIGN KEY (`transaction_id`) REFERENCES `customer_transactions` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    UNIQUE KEY `uk_sb_booking_code` (`booking_code`),
    INDEX `idx_sb_customer_status` (`customer_id`, `status`),
    INDEX `idx_sb_owner_status` (`shop_owner_id`, `status`),
    INDEX `idx_sb_owner_date` (`shop_owner_id`, `preferred_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Create service_booking_updates timeline table
CREATE TABLE IF NOT EXISTS `service_booking_updates` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `booking_id` INT NOT NULL,
    `updated_by_user_id` INT NULL,
    `status` VARCHAR(40) NOT NULL,
    `progress_percent` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `note` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_sbu_booking` FOREIGN KEY (`booking_id`) REFERENCES `service_bookings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_sbu_user` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    INDEX `idx_sbu_booking_created` (`booking_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
