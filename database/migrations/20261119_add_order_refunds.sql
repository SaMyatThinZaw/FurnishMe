-- Additive migration for MariaDB. Run once with deployment credentials.
-- If DDL is interrupted, inspect the table and both triggers before proceeding.
-- Cashbook runtime needs SELECT; the order runtime needs SELECT and INSERT.
CREATE TABLE `order_refunds` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payment_id` INT UNSIGNED NOT NULL,
  `operation_id` CHAR(64) COLLATE utf8mb4_bin NOT NULL,
  `recorded_by` INT UNSIGNED NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `currency` CHAR(3) COLLATE utf8mb4_bin NOT NULL,
  `paid_out_at_utc` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_refunds_payment` (`payment_id`),
  UNIQUE KEY `uq_order_refunds_operation` (`operation_id`),
  KEY `idx_order_refunds_payout` (`paid_out_at_utc`),
  CONSTRAINT `fk_order_refunds_payment` FOREIGN KEY (`payment_id`) REFERENCES `order_payments` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_order_refunds_admin` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `ck_order_refunds_amount` CHECK (`amount` > 0),
  CONSTRAINT `ck_order_refunds_currency` CHECK (BINARY `currency` REGEXP '^[A-Z]{3}$'),
  CONSTRAINT `ck_order_refunds_reason` CHECK (CHAR_LENGTH(TRIM(`reason`)) > 0),
  CONSTRAINT `ck_order_refunds_operation` CHECK (BINARY `operation_id` REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TRIGGER `order_refunds_no_update` BEFORE UPDATE ON `order_refunds` FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order refunds are append-only';
CREATE TRIGGER `order_refunds_no_delete` BEFORE DELETE ON `order_refunds` FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order refunds are append-only';
