USE db_smiski;

SET @db = DATABASE();

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'user_id') = 0,
              'ALTER TABLE contact_messages ADD COLUMN user_id INT NULL AFTER id', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sender_type_missing = (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'sender_type');
SET @sql = IF(@sender_type_missing,
              "ALTER TABLE contact_messages ADD COLUMN sender_type ENUM('guest','registered_customer') NOT NULL DEFAULT 'guest' AFTER user_id", 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(@sender_type_missing,
              "UPDATE contact_messages AS m LEFT JOIN users AS u ON u.email = m.email AND u.role = 'customer' SET m.user_id = u.id, m.sender_type = IF(u.id IS NULL, 'guest', 'registered_customer') WHERE m.user_id IS NULL",
              'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contact_messages' AND INDEX_NAME = 'idx_contact_user') = 0,
              'CREATE INDEX idx_contact_user ON contact_messages (user_id)', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contact_messages' AND INDEX_NAME = 'idx_contact_sender_type') = 0,
              'CREATE INDEX idx_contact_sender_type ON contact_messages (sender_type)', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
               WHERE CONSTRAINT_SCHEMA = @db AND TABLE_NAME = 'contact_messages' AND CONSTRAINT_NAME = 'fk_contact_messages_user') = 0,
              'ALTER TABLE contact_messages ADD CONSTRAINT fk_contact_messages_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
