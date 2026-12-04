-- FurnishMe additive contact migration (MariaDB 10.4 compatible)
-- Creates the contact_messages table for public submissions and inbox review.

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
