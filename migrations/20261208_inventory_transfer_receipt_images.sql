-- Track whether each inventory transfer image was attached by the sender or uploaded
-- as the receiver's signed printed receipt form, and allow optional receiver notes.

SET @db_name := DATABASE();

SET @sql := (
  SELECT IF(COUNT(*) = 0,
    "ALTER TABLE `inventory_transfer_images` ADD COLUMN `stage` enum('transfer','receipt') NOT NULL DEFAULT 'transfer' AFTER `original_name`",
    'SELECT 1')
  FROM information_schema.columns
  WHERE table_schema = @db_name AND table_name = 'inventory_transfer_images' AND column_name = 'stage'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `inventory_transfers` ADD COLUMN `receiver_notes` text DEFAULT NULL AFTER `notes`',
    'SELECT 1')
  FROM information_schema.columns
  WHERE table_schema = @db_name AND table_name = 'inventory_transfers' AND column_name = 'receiver_notes'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
