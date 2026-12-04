-- FurnishMe database schema
-- MariaDB 10.4 compatible
--
-- Current fresh-install schema: eleven tables, including commerce, stock, Cashbook compatibility and refunds.
-- Six triggers protect Cashbook and refund records against updates and deletes.

-- --------------------------------------------------------
-- Table: users
-- --------------------------------------------------------
CREATE TABLE `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(100) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('admin','customer') NOT NULL DEFAULT 'customer',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table: categories
-- --------------------------------------------------------
CREATE TABLE `categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `slug` VARCHAR(150) NOT NULL,
  `description` TEXT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table: products
-- --------------------------------------------------------
CREATE TABLE `products` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id` INT UNSIGNED NOT NULL,
  `sku` VARCHAR(50) NOT NULL,
  `name` VARCHAR(180) NOT NULL,
  `slug` VARCHAR(200) NOT NULL,
  `description` TEXT NULL,
  `price` DECIMAL(10,2) NOT NULL,
  `stock_quantity` INT UNSIGNED NOT NULL DEFAULT 0,
  `image_path` VARCHAR(255) NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_sku` (`sku`),
  UNIQUE KEY `uq_products_slug` (`slug`),
  KEY `idx_products_category_id` (`category_id`),
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`)
    REFERENCES `categories` (`id`)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table: contact_messages
-- --------------------------------------------------------
CREATE TABLE `contact_messages` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sender_name` VARCHAR(100) NOT NULL,
  `sender_email` VARCHAR(190) NOT NULL,
  `phone_number` VARCHAR(32) NULL,
  `subject` VARCHAR(180) NOT NULL,
  `message_body` TEXT NOT NULL,
  `status` ENUM('new','read','archived') NOT NULL DEFAULT 'new',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_contact_messages_status_created` (`status`, `created_at`),
  KEY `idx_contact_messages_email` (`sender_email`),
  KEY `idx_contact_messages_subject` (`subject`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table: orders
-- --------------------------------------------------------
CREATE TABLE `orders` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_reference` VARCHAR(40) NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `recipient_name` VARCHAR(180) NOT NULL,
  `phone_number` VARCHAR(50) NOT NULL,
  `delivery_address` TEXT NOT NULL,
  `delivery_notes` TEXT NULL,
  `currency` CHAR(3) NOT NULL DEFAULT 'USD',
  `order_total` DECIMAL(12,2) NOT NULL,
  `payment_method` ENUM('cash_on_delivery') NOT NULL DEFAULT 'cash_on_delivery',
  `status` ENUM('pending','processing','completed','cancelled') NOT NULL DEFAULT 'pending',
  `checkout_token` CHAR(64) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_orders_reference` (`order_reference`),
  UNIQUE KEY `uq_orders_checkout_token` (`checkout_token`),
  KEY `idx_orders_user_created` (`user_id`, `created_at`),
  KEY `idx_orders_status_created` (`status`, `created_at`),
  CONSTRAINT `fk_orders_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`id`)
    ON UPDATE RESTRICT
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table: order_payments
-- --------------------------------------------------------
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

-- --------------------------------------------------------
-- Table: order_items
-- --------------------------------------------------------
CREATE TABLE `order_items` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `product_name` VARCHAR(180) NOT NULL,
  `sku` VARCHAR(50) NOT NULL,
  `unit_price` DECIMAL(10,2) NOT NULL,
  `quantity` INT UNSIGNED NOT NULL,
  `line_total` DECIMAL(12,2) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_items_order_product` (`order_id`, `product_id`),
  KEY `idx_order_items_order_id` (`order_id`),
  KEY `idx_order_items_product_id` (`product_id`),
  CONSTRAINT `fk_order_items_order` FOREIGN KEY (`order_id`)
    REFERENCES `orders` (`id`)
    ON UPDATE RESTRICT
    ON DELETE RESTRICT,
  CONSTRAINT `fk_order_items_product` FOREIGN KEY (`product_id`)
    REFERENCES `products` (`id`)
    ON UPDATE RESTRICT
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table: stock_movements
-- --------------------------------------------------------
CREATE TABLE `stock_movements` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` INT UNSIGNED NOT NULL,
  `actor_user_id` INT UNSIGNED NOT NULL,
  `product_name` VARCHAR(180) NOT NULL,
  `sku` VARCHAR(50) NOT NULL,
  `actor_username` VARCHAR(100) NOT NULL,
  `origin` VARCHAR(20) COLLATE utf8mb4_nopad_bin NOT NULL,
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
  KEY `idx_stock_movements_actor_user_id` (`actor_user_id`),
  CONSTRAINT `fk_stock_movements_product` FOREIGN KEY (`product_id`)
    REFERENCES `products` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_stock_movements_actor_user` FOREIGN KEY (`actor_user_id`)
    REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `ck_stock_movements_delta` CHECK (`delta` BETWEEN -4294967295 AND 4294967295 AND `delta` <> 0),
  CONSTRAINT `ck_stock_movements_balance` CHECK (CAST(`quantity_after` AS SIGNED) = CAST(`quantity_before` AS SIGNED) + `delta`),
  CONSTRAINT `ck_stock_movements_reason` CHECK (CHAR_LENGTH(TRIM(`reason`)) BETWEEN 1 AND 255),
  CONSTRAINT `ck_stock_movements_origin` CHECK (`origin` IN ('manual_adjustment','checkout','cancellation','admin_stock_edit','product_create'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Keep these six definitions in sync with database/migrations/20261118_add_cashbook.sql.
-- Add empty Cashbook tables without activating Cashbook or importing payments.
CREATE TABLE `cashbooks` (
  `id` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `name` VARCHAR(80) NOT NULL DEFAULT 'Operating Cash',
  `currency` CHAR(3) COLLATE utf8mb4_bin NOT NULL DEFAULT 'USD',
  `business_timezone` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
  `start_date` DATE NOT NULL,
  `start_at_utc` DATETIME NOT NULL,
  `created_by` INT UNSIGNED NOT NULL,
  `created_by_username` VARCHAR(100) NOT NULL,
  `created_at_utc` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cashbooks_created_by` (`created_by`),
  CONSTRAINT `fk_cashbooks_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `ck_cashbooks_singleton` CHECK (`id` = 1),
  CONSTRAINT `ck_cashbooks_currency` CHECK (`currency` = 'USD'),
  CONSTRAINT `ck_cashbooks_name` CHECK (CHAR_LENGTH(TRIM(`name`)) BETWEEN 1 AND 80),
  CONSTRAINT `ck_cashbooks_timezone` CHECK (CHAR_LENGTH(TRIM(`business_timezone`)) BETWEEN 1 AND 64),
  CONSTRAINT `ck_cashbooks_creator_name` CHECK (CHAR_LENGTH(TRIM(`created_by_username`)) BETWEEN 1 AND 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cashbook_entries` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `cashbook_id` TINYINT UNSIGNED NOT NULL,
  `entry_type` ENUM('opening_balance','operating_expense','inventory_purchase','owner_contribution','owner_withdrawal') NOT NULL,
  `expense_category` ENUM('delivery_transport','rent','utilities','supplies','marketing','other') DEFAULT NULL,
  `direction` ENUM('in','out') NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `business_date` DATE NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `reference` VARCHAR(100) DEFAULT NULL,
  `recorded_by` INT UNSIGNED NOT NULL,
  `recorded_by_username` VARCHAR(100) NOT NULL,
  `recorded_at_utc` DATETIME NOT NULL,
  `reverses_entry_id` INT UNSIGNED DEFAULT NULL,
  `replaces_entry_id` INT UNSIGNED DEFAULT NULL,
  `operation_id` CHAR(64) COLLATE utf8mb4_bin NOT NULL,
  `operation_part` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `request_hash` CHAR(64) COLLATE utf8mb4_bin NOT NULL,
  `opening_root_key` TINYINT UNSIGNED GENERATED ALWAYS AS (
    CASE WHEN `entry_type` = 'opening_balance' AND `reverses_entry_id` IS NULL AND `replaces_entry_id` IS NULL THEN `cashbook_id` ELSE NULL END
  ) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cashbook_entries_operation` (`operation_id`, `operation_part`),
  UNIQUE KEY `uq_cashbook_entries_reversal` (`reverses_entry_id`),
  UNIQUE KEY `uq_cashbook_entries_replacement` (`replaces_entry_id`),
  UNIQUE KEY `uq_cashbook_entries_opening_root` (`opening_root_key`),
  KEY `idx_cashbook_entries_book_date` (`cashbook_id`, `business_date`, `id`),
  KEY `idx_cashbook_entries_recorded_by` (`recorded_by`),
  CONSTRAINT `fk_cashbook_entries_book` FOREIGN KEY (`cashbook_id`) REFERENCES `cashbooks` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_cashbook_entries_admin` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_cashbook_entries_reversal` FOREIGN KEY (`reverses_entry_id`) REFERENCES `cashbook_entries` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `fk_cashbook_entries_replacement` FOREIGN KEY (`replaces_entry_id`) REFERENCES `cashbook_entries` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT `ck_cashbook_entries_amount` CHECK (
    `amount` BETWEEN 0 AND 9999999999.99 AND (`entry_type` = 'opening_balance' OR `amount` > 0)
  ),
  CONSTRAINT `ck_cashbook_entries_expense_category` CHECK (
    (`entry_type` = 'operating_expense' AND `expense_category` IS NOT NULL
      AND `expense_category` IN ('delivery_transport','rent','utilities','supplies','marketing','other'))
    OR (`entry_type` <> 'operating_expense' AND `expense_category` IS NULL)
  ),
  CONSTRAINT `ck_cashbook_entries_description` CHECK (CHAR_LENGTH(TRIM(`description`)) BETWEEN 1 AND 255),
  CONSTRAINT `ck_cashbook_entries_reference` CHECK (`reference` IS NULL OR CHAR_LENGTH(TRIM(`reference`)) BETWEEN 1 AND 100),
  CONSTRAINT `ck_cashbook_entries_admin_name` CHECK (CHAR_LENGTH(TRIM(`recorded_by_username`)) BETWEEN 1 AND 100),
  CONSTRAINT `ck_cashbook_entries_links` CHECK (`reverses_entry_id` IS NULL OR `replaces_entry_id` IS NULL),
  CONSTRAINT `ck_cashbook_entries_part` CHECK (
    (`operation_part` = 1 AND `replaces_entry_id` IS NULL)
    OR (`operation_part` = 2 AND `replaces_entry_id` IS NOT NULL AND `reverses_entry_id` IS NULL)
  ),
  CONSTRAINT `ck_cashbook_entries_direction` CHECK (
    CASE
      WHEN `entry_type` = 'opening_balance' THEN `direction` IN ('in','out')
      WHEN `entry_type` = 'owner_contribution' THEN
        `direction` = CASE WHEN `reverses_entry_id` IS NULL THEN 'in' ELSE 'out' END
      WHEN `entry_type` IN ('operating_expense','inventory_purchase','owner_withdrawal') THEN
        `direction` = CASE WHEN `reverses_entry_id` IS NULL THEN 'out' ELSE 'in' END
      ELSE 0
    END
  ),
  CONSTRAINT `ck_cashbook_entries_operation` CHECK (
    CHAR_LENGTH(`operation_id`) = 64 AND `operation_id` = LOWER(`operation_id`) AND `operation_id` REGEXP '^[0-9a-f]{64}$'
  ),
  CONSTRAINT `ck_cashbook_entries_hash` CHECK (
    CHAR_LENGTH(`request_hash`) = 64 AND `request_hash` = LOWER(`request_hash`) AND `request_hash` REGEXP '^[0-9a-f]{64}$'
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TRIGGER `cashbooks_no_update` BEFORE UPDATE ON `cashbooks` FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cashbook records are immutable';
CREATE TRIGGER `cashbooks_no_delete` BEFORE DELETE ON `cashbooks` FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cashbook records are immutable';
CREATE TRIGGER `cashbook_entries_no_update` BEFORE UPDATE ON `cashbook_entries` FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cashbook records are immutable';
CREATE TRIGGER `cashbook_entries_no_delete` BEFORE DELETE ON `cashbook_entries` FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cashbook records are immutable';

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
