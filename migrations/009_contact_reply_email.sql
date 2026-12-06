USE ecommerce_activity_db;

-- Admin replies to guest Contact Us messages are emailed (guests have no My Messages page).
-- reply_emailed_at records when the latest reply was emailed. Safe to run more than once.

SET @db = DATABASE();

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'reply_emailed_at') = 0,
              'ALTER TABLE contact_messages ADD COLUMN reply_emailed_at DATETIME NULL AFTER replied_at', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
