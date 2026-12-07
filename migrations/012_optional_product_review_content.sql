USE db_smiski;

SET @has_title_column := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'product_reviews'
      AND COLUMN_NAME = 'review_title'
);
SET @sql := IF(
    @has_title_column = 0,
    'ALTER TABLE product_reviews ADD COLUMN review_title VARCHAR(120) NULL AFTER rating',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @review_text_nullable := (
    SELECT IS_NULLABLE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'product_reviews'
      AND COLUMN_NAME = 'review_text'
);
SET @sql := IF(
    @review_text_nullable = 'NO',
    'ALTER TABLE product_reviews MODIFY review_text TEXT NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS product_review_images (
    id INT PRIMARY KEY AUTO_INCREMENT,
    review_id INT NOT NULL,
    image_path VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_review_images_review_id (review_id),
    FOREIGN KEY (review_id) REFERENCES product_reviews(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @has_review_index := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'product_reviews'
      AND INDEX_NAME = 'idx_review_product_status_rating_created'
);
SET @sql := IF(
    @has_review_index = 0,
    'CREATE INDEX idx_review_product_status_rating_created ON product_reviews (product_id, status, deleted_at, rating, created_at, id)',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT INTO system_settings (setting_key, setting_value)
VALUES ('store_schema_version', '2')
ON DUPLICATE KEY UPDATE setting_value = '2';
