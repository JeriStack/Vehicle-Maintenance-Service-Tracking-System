-- Migration: 20261204000017_create_customer_transaction_payments_table.sql
-- Description: Creates itemized payment history ledger for owner-to-customer transactions.
-- Compatibility: MySQL 8.0+ and MariaDB 10.4+

CREATE TABLE IF NOT EXISTS `customer_transaction_payments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `transaction_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `amount` DECIMAL(10, 2) NOT NULL,
    `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Cash',
    `payment_reference` VARCHAR(100) NULL,
    `notes` VARCHAR(255) NULL,
    `paid_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_ctp_transaction` FOREIGN KEY (`transaction_id`) REFERENCES `customer_transactions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_ctp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    INDEX `idx_ctp_tx_paid` (`transaction_id`, `paid_at`),
    INDEX `idx_ctp_user_paid` (`user_id`, `paid_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
