-- Apply through scripts/migrate-stock-movements.php apply-provenance with stock writers paused.
-- The temporary default classifies rows from the original manual-only table.
ALTER TABLE `stock_movements`
  DROP FOREIGN KEY `fk_stock_movements_admin`,
  DROP INDEX `idx_stock_movements_admin_id`,
  CHANGE COLUMN `admin_id` `actor_user_id` INT UNSIGNED NOT NULL,
  CHANGE COLUMN `admin_username` `actor_username` VARCHAR(100) NOT NULL,
  ADD COLUMN `origin` VARCHAR(20) COLLATE utf8mb4_nopad_bin NOT NULL DEFAULT 'manual_adjustment' AFTER `actor_username`,
  ADD KEY `idx_stock_movements_actor_user_id` (`actor_user_id`),
  ADD CONSTRAINT `fk_stock_movements_actor_user` FOREIGN KEY (`actor_user_id`)
    REFERENCES `users` (`id`) ON UPDATE RESTRICT ON DELETE RESTRICT,
  ADD CONSTRAINT `ck_stock_movements_origin` CHECK (`origin` IN ('manual_adjustment','checkout','cancellation','admin_stock_edit','product_create')),
  ALGORITHM=COPY;

ALTER TABLE `stock_movements` ALTER COLUMN `origin` DROP DEFAULT;
