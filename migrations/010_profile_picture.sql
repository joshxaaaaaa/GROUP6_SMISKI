USE db_smiski;

SET @users_has_profile_picture = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'profile_picture'
);
SET @users_sql = IF(@users_has_profile_picture = 0,
    'ALTER TABLE users ADD COLUMN profile_picture VARCHAR(255) NULL AFTER address',
    'SELECT 1');
PREPARE users_stmt FROM @users_sql;
EXECUTE users_stmt;
DEALLOCATE PREPARE users_stmt;
