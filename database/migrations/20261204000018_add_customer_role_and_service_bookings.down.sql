-- Reversible down migration for 20261204000018_add_customer_role_and_service_bookings.sql
DROP TABLE IF EXISTS `service_booking_updates`;
DROP TABLE IF EXISTS `service_bookings`;
ALTER TABLE `users` MODIFY COLUMN `role` ENUM('user', 'admin') NOT NULL DEFAULT 'user';
