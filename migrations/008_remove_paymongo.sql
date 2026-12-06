USE ecommerce_activity_db;

-- Removes the PayMongo payment gateway (migration 006, which is no longer in the project).
-- Checkout is back to Cash on Delivery, GCash receipt upload and the card form.
-- Only drops what exists, so it is safe on databases that never ran 006, and safe to run more than once.

DROP TABLE IF EXISTS payment_checkouts;
DROP TABLE IF EXISTS payment_webhook_events;

SET @db = DATABASE();

SET @sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'orders' AND INDEX_NAME = 'uq_orders_checkout_session') > 0,
              'ALTER TABLE orders DROP INDEX uq_orders_checkout_session', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'checkout_session_id') > 0,
              'ALTER TABLE orders DROP COLUMN checkout_session_id', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'payment_reference') > 0,
              'ALTER TABLE orders DROP COLUMN payment_reference', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'payment_provider') > 0,
              'ALTER TABLE orders DROP COLUMN payment_provider', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
