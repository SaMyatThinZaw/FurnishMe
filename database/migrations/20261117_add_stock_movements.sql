-- FurnishMe additive stock_movements migration (MariaDB 10.4 compatible)
-- Apply only through scripts/migrate-stock-movements.php after its check action.

CREATE TABLE `stock_movements` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` INT UNSIGNED NOT NULL,
  `admin_id` INT UNSIGNED NOT NULL,
  `product_name` VARCHAR(180) NOT NULL,
  `sku` VARCHAR(50) NOT NULL,
  `admin_username` VARCHAR(100) NOT NULL,
  `delta` BIGINT SIGNED NOT NULL,
  `quantity_before` INT UNSIGNED NOT NULL,
  `quantity_after` INT UNSIGNED NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `reference` VARCHAR(255) NULL,
  `operation_id` CHAR(64) COLLATE utf8mb4_bin NOT NULL,
  `request_hash` CHAR(64) COLLATE utf8mb4_bin NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stock_movements_operation` (`operation_id`),
  KEY `idx_stock_movements_product_id` (`product_id`, `id`),
  KEY `idx_stock_movements_admin_id` (`admin_id`),
  CONSTRAINT `fk_stock_movements_product` FOREIGN KEY (`product_id`)
    REFERENCES `products` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_stock_movements_admin` FOREIGN KEY (`admin_id`)
    REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `ck_stock_movements_delta` CHECK (`delta` BETWEEN -4294967295 AND 4294967295 AND `delta` <> 0),
  CONSTRAINT `ck_stock_movements_balance` CHECK (CAST(`quantity_after` AS SIGNED) = CAST(`quantity_before` AS SIGNED) + `delta`),
  CONSTRAINT `ck_stock_movements_reason` CHECK (CHAR_LENGTH(TRIM(`reason`)) BETWEEN 1 AND 255)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
