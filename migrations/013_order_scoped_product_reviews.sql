USE db_smiski;

SET @has_order_column := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'product_reviews'
      AND COLUMN_NAME = 'order_id'
);
SET @sql := IF(
    @has_order_column = 0,
    'ALTER TABLE product_reviews ADD COLUMN order_id INT NULL AFTER customer_id',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE product_reviews r
INNER JOIN (
    SELECT r2.id AS review_id, MIN(o.id) AS matched_order_id
    FROM product_reviews r2
    INNER JOIN orders o ON o.customer_id = r2.customer_id AND o.status = 'delivered'
    INNER JOIN order_items oi ON oi.order_id = o.id AND oi.product_id = r2.product_id
    WHERE r2.order_id IS NULL
    GROUP BY r2.id
) matches ON matches.review_id = r.id
SET r.order_id = matches.matched_order_id;

SET @has_old_unique := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'product_reviews'
      AND INDEX_NAME = 'uniq_review_product_customer'
);
SET @sql := IF(
    @has_old_unique > 0,
    'ALTER TABLE product_reviews DROP INDEX uniq_review_product_customer',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_order_unique := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'product_reviews'
      AND INDEX_NAME = 'uniq_review_order_customer_product'
);
SET @sql := IF(
    @has_order_unique = 0,
    'ALTER TABLE product_reviews ADD UNIQUE KEY uniq_review_order_customer_product (order_id, customer_id, product_id)',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_order_fk := (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'product_reviews'
      AND CONSTRAINT_NAME = 'fk_product_reviews_order'
);
SET @sql := IF(
    @has_order_fk = 0,
    'ALTER TABLE product_reviews ADD CONSTRAINT fk_product_reviews_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT INTO system_settings (setting_key, setting_value)
VALUES ('store_schema_version', '3')
ON DUPLICATE KEY UPDATE setting_value = '3';
