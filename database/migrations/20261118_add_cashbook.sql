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
