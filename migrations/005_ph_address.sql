USE ecommerce_activity_db;

-- Structured Philippine addresses (PSGC codes and names from https://psgc.gitlab.io/api/).
-- `users.address` and `orders.delivery_address` keep the full composed address so receipts,
-- admin views and CSV exports continue to read one column.
-- Province columns stay NULL for places without a province (NCR, Isabela City, Cotabato City).
-- Safe to run more than once: each ALTER only runs when its columns are missing.

SET @users_has_psgc = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'region_code'
);
SET @users_sql = IF(@users_has_psgc = 0,
    'ALTER TABLE users
        ADD COLUMN street_address VARCHAR(255) NULL AFTER address,
        ADD COLUMN region_code VARCHAR(10) NULL AFTER street_address,
        ADD COLUMN region_name VARCHAR(100) NULL AFTER region_code,
        ADD COLUMN province_code VARCHAR(10) NULL AFTER region_name,
        ADD COLUMN province_name VARCHAR(100) NULL AFTER province_code,
        ADD COLUMN city_code VARCHAR(10) NULL AFTER province_name,
        ADD COLUMN city_name VARCHAR(100) NULL AFTER city_code,
        ADD COLUMN barangay_code VARCHAR(10) NULL AFTER city_name,
        ADD COLUMN barangay_name VARCHAR(100) NULL AFTER barangay_code',
    'SELECT 1');
PREPARE users_stmt FROM @users_sql;
EXECUTE users_stmt;
DEALLOCATE PREPARE users_stmt;

SET @orders_has_psgc = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'delivery_region_code'
);
SET @orders_sql = IF(@orders_has_psgc = 0,
    'ALTER TABLE orders
        ADD COLUMN delivery_street VARCHAR(255) NULL AFTER delivery_address,
        ADD COLUMN delivery_region_code VARCHAR(10) NULL AFTER delivery_street,
        ADD COLUMN delivery_region_name VARCHAR(100) NULL AFTER delivery_region_code,
        ADD COLUMN delivery_province_code VARCHAR(10) NULL AFTER delivery_region_name,
        ADD COLUMN delivery_province_name VARCHAR(100) NULL AFTER delivery_province_code,
        ADD COLUMN delivery_city_code VARCHAR(10) NULL AFTER delivery_province_name,
        ADD COLUMN delivery_city_name VARCHAR(100) NULL AFTER delivery_city_code,
        ADD COLUMN delivery_barangay_code VARCHAR(10) NULL AFTER delivery_city_name,
        ADD COLUMN delivery_barangay_name VARCHAR(100) NULL AFTER delivery_barangay_code',
    'SELECT 1');
PREPARE orders_stmt FROM @orders_sql;
EXECUTE orders_stmt;
DEALLOCATE PREPARE orders_stmt;
