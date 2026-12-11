<?php

function getSetting($key, $default = null) {
    $stmt = getDB()->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $default : $value;
}

function setSetting($key, $value) {
    $db = getDB();
    $stmt = $db->prepare("SELECT id FROM system_settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    if ($stmt->fetchColumn() !== false) {
        $db->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?")->execute([(string)$value, $key]);
    } else {
        $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$key, (string)$value]);
    }
}

function ordersHaveDiscountColumn($refresh = false) {
    static $has = null;
    if ($has === null || $refresh) {
        try {
            getDB()->query("SELECT discount_id FROM orders LIMIT 0");
            $has = true;
        } catch (Exception $e) {
            $has = false;
        }
    }
    return $has;
}

function ensureStoreSchema() {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    $db = getDB();

    try {
        if ((int)getSetting('store_schema_version', 0) >= STORE_SCHEMA_VERSION) {
            return;
        }
    } catch (Exception $e) {
        logAppError('Reading store schema version failed', $e);
        return;
    }

    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS discounts (
                id INT PRIMARY KEY AUTO_INCREMENT,
                name VARCHAR(100) NOT NULL,
                description VARCHAR(500) NULL,
                discount_type VARCHAR(20) NOT NULL,
                discount_value DECIMAL(10,2) NOT NULL,
                min_purchase DECIMAL(10,2) NOT NULL DEFAULT 0,
                min_completed_orders INT NOT NULL DEFAULT 0,
                usage_limit INT NULL,
                start_date DATE NULL,
                end_date DATE NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_discount_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $db->exec("
            CREATE TABLE IF NOT EXISTS product_reviews (
                id INT PRIMARY KEY AUTO_INCREMENT,
                product_id INT NOT NULL,
                customer_id INT NOT NULL,
                order_id INT NULL,
                rating TINYINT NOT NULL,
                review_title VARCHAR(120) NULL,
                review_text TEXT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                moderated_by INT NULL,
                moderated_at DATETIME NULL,
                deleted_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_review_order_customer_product (order_id, customer_id, product_id),
                KEY idx_review_product_status_rating_created (product_id, status, deleted_at, rating, created_at, id),
                FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
                FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
                FOREIGN KEY (moderated_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $db->exec("
            CREATE TABLE IF NOT EXISTS product_review_images (
                id INT PRIMARY KEY AUTO_INCREMENT,
                review_id INT NOT NULL,
                image_path VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_review_images_review_id (review_id),
                FOREIGN KEY (review_id) REFERENCES product_reviews(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Exception $e) {
        logAppError('Creating store tables failed', $e);
        return;
    }

    try {
        $columns = [];
        $columnStmt = $db->query("SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_reviews'");
        foreach ($columnStmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $columns[$column['COLUMN_NAME']] = $column['IS_NULLABLE'];
        }
        if (!isset($columns['review_title'])) {
            $db->exec("ALTER TABLE product_reviews ADD COLUMN review_title VARCHAR(120) NULL AFTER rating");
        }
        if (($columns['review_text'] ?? 'YES') !== 'YES') {
            $db->exec("ALTER TABLE product_reviews MODIFY review_text TEXT NULL");
        }
        if (!isset($columns['order_id'])) {
            $db->exec("ALTER TABLE product_reviews ADD COLUMN order_id INT NULL AFTER customer_id");
        }

        $db->exec("
            UPDATE product_reviews r
            INNER JOIN (
                SELECT r2.id AS review_id, MIN(o.id) AS order_id
                FROM product_reviews r2
                INNER JOIN orders o ON o.customer_id = r2.customer_id AND o.status = 'delivered'
                INNER JOIN order_items oi ON oi.order_id = o.id AND oi.product_id = r2.product_id
                WHERE r2.order_id IS NULL
                GROUP BY r2.id
            ) matches ON matches.review_id = r.id
            SET r.order_id = matches.order_id
        ");

        $oldIndexStmt = $db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_reviews' AND INDEX_NAME = 'uniq_review_product_customer'");
        if ((int)$oldIndexStmt->fetchColumn() > 0) {
            $db->exec("ALTER TABLE product_reviews DROP INDEX uniq_review_product_customer");
        }
        $newIndexStmt = $db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_reviews' AND INDEX_NAME = 'uniq_review_order_customer_product'");
        if ((int)$newIndexStmt->fetchColumn() === 0) {
            $db->exec("ALTER TABLE product_reviews ADD UNIQUE KEY uniq_review_order_customer_product (order_id, customer_id, product_id)");
        }

        $indexStmt = $db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_reviews' AND INDEX_NAME = 'idx_review_product_status_rating_created'");
        if ((int)$indexStmt->fetchColumn() === 0) {
            $db->exec("CREATE INDEX idx_review_product_status_rating_created ON product_reviews (product_id, status, deleted_at, rating, created_at, id)");
        }
    } catch (Exception $e) {
        logAppError('Upgrading product review schema failed', $e);
        return;
    }

    if (!ordersHaveDiscountColumn(true)) {
        try {
            $db->exec("ALTER TABLE orders ADD COLUMN discount_id INT NULL");
            ordersHaveDiscountColumn(true);
        } catch (Exception $e) {
            logAppError('Adding orders.discount_id failed', $e);
        }
        try {
            $db->exec("ALTER TABLE orders ADD CONSTRAINT fk_orders_discount FOREIGN KEY (discount_id) REFERENCES discounts(id) ON DELETE SET NULL");
        } catch (Exception $e) {
        }
    }
    try {
        $db->exec("ALTER TABLE orders MODIFY discount_type VARCHAR(100) DEFAULT NULL");
    } catch (Exception $e) {
    }

    try {
        if ((int)$db->query("SELECT COUNT(*) FROM discounts")->fetchColumn() === 0) {
            $rate = (float)getSetting('loyalty_discount_rate', 5);
            $minOrders = max(1, (int)getSetting('loyalty_min_purchases', 5));
            $stmt = $db->prepare("INSERT INTO discounts (name, description, discount_type, discount_value, min_purchase, min_completed_orders, usage_limit, start_date, end_date, is_active) VALUES (?, ?, 'percentage', ?, 0, ?, NULL, NULL, NULL, 1)");
            $stmt->execute(['Loyal Customer Discount', 'Automatic reward for customers with at least ' . $minOrders . ' completed (delivered) orders.', $rate > 0 && $rate <= 100 ? $rate : 5, $minOrders]);
        }
        setSetting('store_schema_version', STORE_SCHEMA_VERSION);
    } catch (Exception $e) {
        logAppError('Seeding discounts failed', $e);
    }
}
