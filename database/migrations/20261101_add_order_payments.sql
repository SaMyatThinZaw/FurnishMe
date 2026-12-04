-- FurnishMe additive order_payments migration (MariaDB 10.4 compatible)
-- Records a single full Cash on Delivery payment per order. Apply only through
-- scripts/migrate-order-payments.php after its check action.

CREATE TABLE `order_payments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `receipt_reference` VARCHAR(40) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `currency` CHAR(3) NOT NULL DEFAULT 'USD',
  `payment_method` ENUM('cash_on_delivery') NOT NULL DEFAULT 'cash_on_delivery',
  `recorded_by` INT UNSIGNED NOT NULL,
  `paid_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_payments_order_id` (`order_id`),
  UNIQUE KEY `uq_order_payments_receipt_reference` (`receipt_reference`),
  KEY `idx_order_payments_order_paid_at` (`order_id`, `paid_at`),
  CONSTRAINT `fk_order_payments_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_order_payments_recorded_by` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
