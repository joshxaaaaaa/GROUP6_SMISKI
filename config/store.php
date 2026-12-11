<?php
const STORE_SCHEMA_VERSION = 3;

const REVIEW_STATUSES = ['pending', 'approved', 'rejected', 'hidden'];
const REVIEW_MAX_LENGTH = 1000;
const REVIEW_TITLE_MAX_LENGTH = 120;
const REVIEW_PHOTO_MAX_COUNT = 3;
const REVIEW_PHOTO_MAX_BYTES = 5242880;
const DISCOUNT_TYPES = ['percentage', 'fixed'];
const ADMIN_PAGE_SIZE = 10;

const MSG_PHONE_SHORT = 'Please enter a valid phone number.';
const MSG_CURRENT_PASSWORD = 'Your current password is incorrect.';
const MSG_PASSWORD_UNCHANGED = 'Your new password must be different from your current password.';
const MSG_RATING = 'Please select a star rating.';
const MSG_DISCOUNT_VALUE = 'Please enter a valid discount amount.';
const MSG_DISCOUNT_PERCENT = 'Discount percentage must be between 1% and 100%.';
const MSG_DISCOUNT_DATES = 'Please enter a valid discount date range.';
const MSG_DISCOUNT_EXPIRED = 'This discount has expired and can no longer be used.';
const MSG_DISCOUNT_UNAVAILABLE = 'This discount is not available for your order.';

const MAX_PRODUCT_ORDER_QUANTITY = 100000;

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

function discountUsageSql($alias = 'd') {
    return ordersHaveDiscountColumn()
        ? "(SELECT COUNT(*) FROM orders o WHERE o.discount_id = $alias.id AND o.status <> 'cancelled')"
        : "0";
}

function discountStatusSql($alias = 'd') {
    $used = discountUsageSql($alias);
    return "CASE
        WHEN $alias.is_active = 0 THEN 'inactive'
        WHEN $alias.end_date IS NOT NULL AND $alias.end_date < CURDATE() THEN 'expired'
        WHEN $alias.start_date IS NOT NULL AND $alias.start_date > CURDATE() THEN 'scheduled'
        WHEN $alias.usage_limit IS NOT NULL AND $used >= $alias.usage_limit THEN 'used_up'
        ELSE 'active' END";
}

function discountStatusLabel($status) {
    $labels = ['active' => 'Active', 'scheduled' => 'Scheduled', 'expired' => 'Expired', 'inactive' => 'Inactive', 'used_up' => 'Limit reached'];
    return $labels[$status] ?? ucfirst((string)$status);
}

function formatPercent($value) {
    return rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.') . '%';
}

function discountValueLabel(array $d) {
    return $d['discount_type'] === 'percentage'
        ? formatPercent($d['discount_value']) . ' off'
        : '₱' . number_format((float)$d['discount_value'], 2) . ' off';
}

function discountOrderLabel(array $d) {
    $suffix = $d['discount_type'] === 'percentage'
        ? ' (' . formatPercent($d['discount_value']) . ')'
        : ' (₱' . number_format((float)$d['discount_value'], 2) . ' off)';
    return mb_substr($d['name'] . $suffix, 0, 100, 'UTF-8');
}

function calculateDiscountAmount(array $d, $subtotal) {
    $subtotal = max(0, (float)$subtotal);
    $amount = $d['discount_type'] === 'percentage'
        ? $subtotal * ((float)$d['discount_value'] / 100)
        : min((float)$d['discount_value'], $subtotal);
    return round(max(0, $amount), 2);
}

function countCompletedOrders($customerId) {
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND status = 'delivered'");
    $stmt->execute([(int)$customerId]);
    return (int)$stmt->fetchColumn();
}

function fetchDiscountWithStatus($discountId, $forUpdate = false) {
    $sql = "SELECT d.*, " . discountStatusSql('d') . " AS computed_status, " . discountUsageSql('d') . " AS times_used FROM discounts d WHERE d.id = ?";
    if ($forUpdate) {
        $sql .= " FOR UPDATE";
    }
    $stmt = getDB()->prepare($sql);
    $stmt->execute([(int)$discountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function discountEligibilityError(array $d, $completedOrders, $subtotal) {
    switch ($d['computed_status']) {
        case 'expired':
            return MSG_DISCOUNT_EXPIRED;
        case 'inactive':
        case 'scheduled':
        case 'used_up':
            return MSG_DISCOUNT_UNAVAILABLE;
    }
    if ((float)$subtotal < (float)$d['min_purchase']) {
        return 'This discount requires a minimum purchase of ₱' . number_format((float)$d['min_purchase'], 2) . '.';
    }
    if ((int)$completedOrders < (int)$d['min_completed_orders']) {
        return 'This discount is for customers with at least ' . (int)$d['min_completed_orders'] . ' completed orders.';
    }
    if (calculateDiscountAmount($d, $subtotal) <= 0) {
        return MSG_DISCOUNT_UNAVAILABLE;
    }
    return '';
}

function getCheckoutDiscounts($customerId, $subtotal) {
    ensureStoreSchema();
    $completed = countCompletedOrders($customerId);
    $result = ['completed' => $completed, 'available' => [], 'locked' => []];
    try {
        $rows = getDB()->query("SELECT d.*, " . discountStatusSql('d') . " AS computed_status, " . discountUsageSql('d') . " AS times_used FROM discounts d ORDER BY d.id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        logAppError('Loading discounts failed', $e);
        return $result;
    }
    foreach ($rows as $d) {
        if ($d['computed_status'] !== 'active') {
            continue;
        }
        $d['amount'] = calculateDiscountAmount($d, $subtotal);
        $d['label'] = discountOrderLabel($d);
        $d['value_label'] = discountValueLabel($d);
        $error = discountEligibilityError($d, $completed, $subtotal);
        if ($error === '') {
            $result['available'][] = $d;
            continue;
        }
        if ($completed < (int)$d['min_completed_orders']) {
            $d['remaining_orders'] = (int)$d['min_completed_orders'] - $completed;
            $result['locked'][] = $d;
        } elseif ((float)$subtotal < (float)$d['min_purchase']) {
            $d['remaining_amount'] = round((float)$d['min_purchase'] - (float)$subtotal, 2);
            $result['locked'][] = $d;
        }
    }
    usort($result['available'], function ($a, $b) {
        return $b['amount'] <=> $a['amount'] ?: $a['id'] <=> $b['id'];
    });
    return $result;
}

function renderPagination($page, $totalPages, array $params, $script) {
    if ($totalPages <= 1) {
        return '';
    }
    $link = function ($p, $label, $disabled = false, $current = false) use ($params, $script) {
        if ($current) {
            return '<span aria-current="page" class="pager-link is-current">' . $label . '</span>';
        }
        if ($disabled) {
            return '<span class="pager-link is-disabled">' . $label . '</span>';
        }
        $query = http_build_query(array_merge($params, ['page' => $p]));
        return '<a class="pager-link" href="' . htmlspecialchars($script . '?' . $query, ENT_QUOTES, 'UTF-8') . '">' . $label . '</a>';
    };
    $html = '<nav aria-label="Pagination" class="pager">';
    $html .= $link($page - 1, '&laquo; Prev', $page <= 1);
    $start = max(1, $page - 2);
    $end = min($totalPages, $page + 2);
    for ($p = $start; $p <= $end; $p++) {
        $html .= $link($p, (string)$p, false, $p === $page);
    }
    $html .= $link($page + 1, 'Next &raquo;', $page >= $totalPages);
    return $html . '</nav>';
}

function validDateOrNull($value) {
    if (!is_string($value)) {
        return false;
    }
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $dt = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$dt || $dt->format('Y-m-d') !== $value) {
        return false;
    }
    return $value;
}

function todayDate() {
    try {
        return (string)getDB()->query("SELECT CURDATE()")->fetchColumn();
    } catch (Exception $e) {
        return date('Y-m-d');
    }
}

function getProductReviewStats($productId) {
    ensureStoreSchema();
    try {
        $stmt = getDB()->prepare("SELECT COUNT(*) AS review_count, AVG(rating) AS avg_rating FROM product_reviews WHERE product_id = ? AND status = 'approved' AND deleted_at IS NULL");
        $stmt->execute([(int)$productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['count' => (int)$row['review_count'], 'average' => $row['review_count'] ? round((float)$row['avg_rating'], 1) : 0.0];
    } catch (Exception $e) {
        logAppError('Loading review stats failed', $e);
        return ['count' => 0, 'average' => 0.0];
    }
}

function getProductReviewRatingCounts($productId) {
    ensureStoreSchema();
    $counts = array_fill(1, 5, 0);
    try {
        $stmt = getDB()->prepare("SELECT rating, COUNT(*) AS review_count FROM product_reviews WHERE product_id = ? AND status = 'approved' AND deleted_at IS NULL GROUP BY rating");
        $stmt->execute([(int)$productId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rating = (int)$row['rating'];
            if ($rating >= 1 && $rating <= 5) {
                $counts[$rating] = (int)$row['review_count'];
            }
        }
    } catch (Exception $e) {
        logAppError('Loading review rating counts failed', $e);
    }
    return $counts;
}

function getApprovedReviews($productId, $limit = 10, $offset = 0, $rating = null, $sort = 'newest') {
    ensureStoreSchema();
    try {
        $where = "WHERE r.product_id = ? AND r.status = 'approved' AND r.deleted_at IS NULL";
        $params = [(int)$productId];
        if (in_array((int)$rating, [1, 2, 3, 4, 5], true)) {
            $where .= ' AND r.rating = ?';
            $params[] = (int)$rating;
        }
        $limit = max(1, min(100, (int)$limit));
        $offset = max(0, (int)$offset);
        $orderBy = [
            'highest' => 'r.rating DESC, r.created_at DESC, r.id DESC',
            'lowest' => 'r.rating ASC, r.created_at DESC, r.id DESC',
        ][$sort] ?? 'r.created_at DESC, r.id DESC';
        $sql = "SELECT r.id, r.product_id, r.customer_id, r.rating, r.review_title, r.review_text, r.created_at, u.full_name,
                    EXISTS (
                        SELECT 1
                        FROM order_items oi
                        INNER JOIN orders o ON o.id = oi.order_id
                        WHERE o.customer_id = r.customer_id
                          AND o.status = 'delivered'
                          AND oi.product_id = r.product_id
                    ) AS verified_purchase
                FROM product_reviews r
                INNER JOIN users u ON u.id = r.customer_id
                $where
                ORDER BY $orderBy
                LIMIT $limit OFFSET $offset";
        $stmt = getDB()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        logAppError('Loading reviews failed', $e);
        return [];
    }
}

function getReviewPhotosByReviewIds(array $reviewIds) {
    ensureStoreSchema();
    $reviewIds = array_values(array_unique(array_filter(array_map('intval', $reviewIds), function ($id) {
        return $id > 0;
    })));
    if (!$reviewIds) {
        return [];
    }
    try {
        $placeholders = implode(',', array_fill(0, count($reviewIds), '?'));
        $stmt = getDB()->prepare("SELECT id, review_id, image_path, created_at FROM product_review_images WHERE review_id IN ($placeholders) ORDER BY review_id, id");
        $stmt->execute($reviewIds);
        $photos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $photo) {
            $photos[(int)$photo['review_id']][] = $photo;
        }
        return $photos;
    } catch (Exception $e) {
        logAppError('Loading review photos failed', $e);
        return [];
    }
}

function getReviewPhotos($reviewId) {
    $photos = getReviewPhotosByReviewIds([(int)$reviewId]);
    return $photos[(int)$reviewId] ?? [];
}

function renderReviewPhotoGallery(array $photos) {
    if (!$photos) {
        return '';
    }

    $html = '';
    foreach ($photos as $photo) {
        $path = (string)($photo['image_path'] ?? '');
        if (strpos($path, 'assets/uploads/review-photos/') !== 0 || strpos($path, '..') !== false) {
            continue;
        }
        $absolutePath = __DIR__ . '/../' . $path;
        if (!is_file($absolutePath)) {
            continue;
        }
        $url = '../' . $path;
        $escapedUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $html .= '<a class="review-photo-link" href="' . $escapedUrl . '" target="_blank" rel="noopener noreferrer" aria-label="Open customer review photo">';
        $html .= '<img src="' . $escapedUrl . '" alt="Customer review photo" loading="lazy"></a>';
    }
    return $html === '' ? '' : '<div class="review-photo-gallery">' . $html . '</div>';
}

function validateReviewPhotoUploads(&$error) {
    $error = null;
    $files = $_FILES['review_photos'] ?? null;
    if ($files === null) {
        return [];
    }

    if (!is_array($files) || !isset($files['name'], $files['tmp_name'], $files['error'], $files['size'])
        || !is_array($files['name']) || !is_array($files['tmp_name'])
        || !is_array($files['error']) || !is_array($files['size'])
        || !isset($files['type']) || !is_array($files['type'])) {
        $error = 'Please upload a valid image file.';
        return [];
    }
    if (count($files['name']) > REVIEW_PHOTO_MAX_COUNT) {
        $error = 'You can upload a maximum of ' . REVIEW_PHOTO_MAX_COUNT . ' images per review.';
        return [];
    }

    $allowedTypes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $validated = [];
    foreach (array_keys($files['name']) as $index) {
        $uploadError = $files['error'][$index] ?? UPLOAD_ERR_NO_FILE;
        if ($uploadError === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
            || (int)($files['size'][$index] ?? 0) > REVIEW_PHOTO_MAX_BYTES) {
            $error = 'The uploaded image exceeds the maximum allowed file size.';
            return [];
        }
        if ($uploadError !== UPLOAD_ERR_OK) {
            $error = 'Please upload a valid image file.';
            return [];
        }

        $fileName = $files['name'][$index] ?? null;
        $temporaryPath = $files['tmp_name'][$index] ?? null;
        $clientType = $files['type'][$index] ?? null;
        $fileSize = $files['size'][$index] ?? null;
        if (!is_string($fileName) || !is_string($temporaryPath)
            || !is_string($clientType) || !is_int($fileSize)) {
            $error = 'Please upload a valid image file.';
            return [];
        }

        $singleFile = [
            'name' => $fileName,
            'type' => $clientType,
            'tmp_name' => $temporaryPath,
            'error' => $uploadError,
            'size' => $fileSize,
        ];
        $_FILES['review_photo_validation'] = $singleFile;
        $checked = checkImageUpload('review_photo_validation', $allowedTypes, REVIEW_PHOTO_MAX_BYTES);
        unset($_FILES['review_photo_validation']);
        if ($checked['error'] !== null) {
            $error = $checked['error'];
            return [];
        }

        $dimensions = @getimagesize($checked['tmp']);
        if ($dimensions === false || $dimensions[0] > 8000 || $dimensions[1] > 8000
            || $dimensions[0] * $dimensions[1] > 25000000) {
            $error = 'Please upload a valid image file.';
            return [];
        }
        $validated[] = $checked;
    }

    return $validated;
}

function getCustomerReview($customerId, $productId, $orderId = null) {
    ensureStoreSchema();
    if ($orderId !== null) {
        $stmt = getDB()->prepare("SELECT * FROM product_reviews WHERE customer_id = ? AND product_id = ? AND order_id = ?");
        $stmt->execute([(int)$customerId, (int)$productId, (int)$orderId]);
    } else {
        $stmt = getDB()->prepare("SELECT * FROM product_reviews WHERE customer_id = ? AND product_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([(int)$customerId, (int)$productId]);
    }
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function customerCanReviewDeliveredOrderProduct($customerId, $orderId, $productId) {
    ensureStoreSchema();
    $stmt = getDB()->prepare("
        SELECT 1
        FROM orders o
        INNER JOIN order_items oi ON oi.order_id = o.id
        WHERE o.id = ? AND o.customer_id = ? AND o.status = 'delivered' AND oi.product_id = ?
        LIMIT 1
    ");
    $stmt->execute([(int)$orderId, (int)$customerId, (int)$productId]);
    return (bool)$stmt->fetchColumn();
}

function getCustomerReviews($customerId, $limit = 10, $offset = 0) {
    ensureStoreSchema();
    try {
        $limit = max(1, min(100, (int)$limit));
        $offset = max(0, (int)$offset);
        $stmt = getDB()->prepare("SELECT r.*, p.name AS product_name, p.image AS product_image, p.status AS product_status
            FROM product_reviews r
            INNER JOIN products p ON p.id = r.product_id
            WHERE r.customer_id = ?
            ORDER BY r.updated_at DESC, r.id DESC
            LIMIT $limit OFFSET $offset");
        $stmt->execute([(int)$customerId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        logAppError('Loading customer reviews failed', $e);
        return [];
    }
}

function customerReceivedProduct($customerId, $productId) {
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id WHERE o.customer_id = ? AND o.status = 'delivered' AND oi.product_id = ?");
    $stmt->execute([(int)$customerId, (int)$productId]);
    return (int)$stmt->fetchColumn() > 0;
}

function reviewStatusLabel(array $review) {
    if (!empty($review['deleted_at'])) {
        return 'Removed';
    }
    return ucfirst($review['status']);
}

function renderStars($rating, $size = '1rem') {
    $rating = max(0, min(5, (float)$rating));
    $html = '<span class="stars" aria-label="' . htmlspecialchars(number_format($rating, 1), ENT_QUOTES, 'UTF-8') . ' out of 5 stars" style="font-size:' . htmlspecialchars($size, ENT_QUOTES, 'UTF-8') . ';white-space:nowrap;">';
    for ($i = 1; $i <= 5; $i++) {
        if ($rating >= $i) {
            $html .= '<i class="fa-solid fa-star"></i>';
        } elseif ($rating >= $i - 0.5) {
            $html .= '<i class="fa-solid fa-star-half-stroke"></i>';
        } else {
            $html .= '<i class="fa-regular fa-star"></i>';
        }
    }
    return $html . '</span>';
}

const MSG_SAVE_LOGIN = 'Please log in to save products to your list.';
const MSG_SAVE_ADMIN = 'Saved lists are only available for customer accounts.';
const MSG_SAVE_UNAVAILABLE = 'Sorry, this product could not be found or is no longer available.';

function ensureSavedProductsTable() {
    static $ready = false;
    if ($ready) {
        return;
    }
    getDB()->exec("
        CREATE TABLE IF NOT EXISTS saved_products (
            id INT PRIMARY KEY AUTO_INCREMENT,
            user_id INT NOT NULL,
            product_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_saved_user_product (user_id, product_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $ready = true;
}

function isSavedListCustomer() {
    return isset($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'customer';
}

function getSavedProductIds($userId) {
    try {
        ensureSavedProductsTable();
        $stmt = getDB()->prepare("SELECT product_id FROM saved_products WHERE user_id = ?");
        $stmt->execute([(int)$userId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) {
        logAppError('Loading saved product ids failed', $e);
        return [];
    }
}

function currentSavedProductIds() {
    static $ids = null;
    if ($ids === null) {
        $ids = isSavedListCustomer() ? array_flip(getSavedProductIds((int)$_SESSION['user_id'])) : [];
    }
    return $ids;
}

function findSavableProduct($productId) {
    $stmt = getDB()->prepare("SELECT id, name FROM products WHERE id = ? AND status = 'active'");
    $stmt->execute([(int)$productId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function isProductSaved($userId, $productId) {
    ensureSavedProductsTable();
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM saved_products WHERE user_id = ? AND product_id = ?");
    $stmt->execute([(int)$userId, (int)$productId]);
    return (int)$stmt->fetchColumn() > 0;
}

function addSavedProduct($userId, $productId) {
    if (isProductSaved($userId, $productId)) {
        return false;
    }
    try {
        getDB()->prepare("INSERT INTO saved_products (user_id, product_id) VALUES (?, ?)")->execute([(int)$userId, (int)$productId]);
        return true;
    } catch (PDOException $e) {
        if (isProductSaved($userId, $productId)) {
            return false;
        }
        throw $e;
    }
}

function removeSavedProduct($userId, $productId) {
    ensureSavedProductsTable();
    $stmt = getDB()->prepare("DELETE FROM saved_products WHERE user_id = ? AND product_id = ?");
    $stmt->execute([(int)$userId, (int)$productId]);
    return $stmt->rowCount() > 0;
}

function countSavedProducts($userId) {
    ensureSavedProductsTable();
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM saved_products sp INNER JOIN products p ON p.id = sp.product_id WHERE sp.user_id = ?");
    $stmt->execute([(int)$userId]);
    return (int)$stmt->fetchColumn();
}

function getSavedProducts($userId) {
    ensureSavedProductsTable();
    $stmt = getDB()->prepare("
        SELECT p.id, p.name, p.price, p.stock_quantity, p.availability_override, p.image, p.status, c.name AS category_name, sp.id AS saved_id, sp.created_at AS saved_at,
               (SELECT SUM(single.price)
                FROM products single
                INNER JOIN categories single_category ON single.category_id = single_category.id
                WHERE single_category.name = TRIM(REPLACE(p.name, ' Bundle Series', ''))) AS singles_total
        FROM saved_products sp
        INNER JOIN products p ON p.id = sp.product_id
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE sp.user_id = ?
        ORDER BY sp.created_at DESC, sp.id DESC
    ");
    $stmt->execute([(int)$userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function smisProductAvailabilityState(array $product): string {
    if (($product['status'] ?? 'active') !== 'active') {
        return 'out_of_stock';
    }

    $override = $product['availability_override'] ?? null;
    if ($override === 'pre_order' || $override === 'restocking') {
        return $override;
    }

    $stock = (int)($product['stock_quantity'] ?? 0);
    if ($stock <= 0) {
        return 'out_of_stock';
    }
    return $stock <= 5 ? 'low_stock' : 'in_stock';
}

function smisProductIsPurchasable(array $product): bool {
    if (($product['status'] ?? 'active') !== 'active') {
        return false;
    }

    $override = $product['availability_override'] ?? null;
    return $override === 'pre_order' || ($override !== 'restocking' && (int)($product['stock_quantity'] ?? 0) > 0);
}

function smisProductAvailabilityMessage(array $product): string {
    $name = (string)($product['name'] ?? 'This product');
    if (($product['status'] ?? 'active') !== 'active') {
        return '"' . $name . '" is no longer available.';
    }
    if (($product['availability_override'] ?? null) === 'restocking') {
        return '"' . $name . '" is currently restocking and cannot be ordered.';
    }
    if (smisProductAvailabilityState($product) === 'out_of_stock') {
        return '"' . $name . '" is currently out of stock.';
    }
    return '';
}

function smisProductCardTitle(array $product, string $seriesName, bool $isBundle): string {
    if ($isBundle) {
        return 'Complete bundle';
    }

    $name = (string)($product['name'] ?? '');
    $seriesName = trim($seriesName);
    if ($seriesName !== '') {
        $quotedSeries = preg_quote($seriesName, '/');
        $name = preg_replace('/\s*\(\s*' . $quotedSeries . '\s*\)\s*$/iu', '', $name);
        $name = preg_replace('/^' . $quotedSeries . '\s+/iu', '', $name);
    }
    $name = trim($name);
    return $name !== '' ? $name : (string)($product['name'] ?? '');
}

function renderProductAvailabilityTag(array $product): string {
    $state = smisProductAvailabilityState($product);
    if ($state === 'in_stock') {
        return '';
    }

    $stock = max(0, (int)($product['stock_quantity'] ?? 0));
    $labels = [
        'low_stock' => ['Only ' . $stock . ' left', 'Only ' . $stock . ' left'],
        'out_of_stock' => ['Sold out', 'Sold out'],
        'pre_order' => ['Pre-order', 'Pre-order'],
        'restocking' => ['Restocking', 'Restock'],
    ];
    $icons = [
        'low_stock' => '<path d="m10.3 3.9-8.5 14.5A2 2 0 0 0 3.5 21h17a2 2 0 0 0 1.7-2.6L13.7 3.9a2 2 0 0 0-3.4 0Z"></path><path d="M12 9v4m0 4h.01"></path>',
        'pre_order' => '<rect x="3" y="5" width="18" height="16" rx="2"></rect><path d="M16 3v4M8 3v4M3 11h18"></path><path d="m12 13.5.8 1.7 1.9.3-1.4 1.3.3 1.9-1.6-.9-1.6.9.3-1.9-1.4-1.3 1.9-.3z"></path>',
        'restocking' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"></path>',
    ];
    $label = $labels[$state];
    $escapedLabel = htmlspecialchars($label[0], ENT_QUOTES, 'UTF-8');
    $icon = $state === 'out_of_stock'
        ? '<span class="pc-stock-dot" aria-hidden="true"></span>'
        : '<svg class="pc-stock-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $icons[$state] . '</svg>';

    return '<span class="pc-stock-tag is-' . str_replace('_', '-', $state) . '" role="status" aria-label="' . $escapedLabel . '">'
        . $icon . '<span class="pc-stock-label-full">' . $escapedLabel . '</span><span class="pc-stock-label-short" aria-hidden="true">'
        .         htmlspecialchars($label[1], ENT_QUOTES, 'UTF-8')
        . '</span></span>';
}

function savedReturnTarget($value) {
    return (is_string($value) && preg_match('/^[a-z_]+\.php(\?[A-Za-z0-9_\-=&%.+]*)?$/', $value)) ? $value : null;
}

function currentSavedReturnTarget() {
    $query = (string)($_SERVER['QUERY_STRING'] ?? '');
    return savedReturnTarget(basename($_SERVER['PHP_SELF'] ?? '') . ($query !== '' ? '?' . $query : '')) ?? savedReturnTarget(basename($_SERVER['PHP_SELF'] ?? '')) ?? 'index.php';
}

function renderSaveButton(array $product, $variant = 'icon') {
    if (isAdminLoggedIn()) {
        return '';
    }
    $id = (int)$product['id'];
    $name = (string)($product['name'] ?? '');
    $saved = isset(currentSavedProductIds()[$id]);
    $esc = function ($value) {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    };
    $html = '<form method="POST" action="saved.php" class="save-form save-form-' . $esc($variant) . '" data-product-id="' . $id . '" data-product-name="' . $esc($name) . '">'
        . csrfField()
        . '<input type="hidden" name="action" value="' . ($saved ? 'remove' : 'save') . '">'
        . '<input type="hidden" name="product_id" value="' . $id . '">'
        . '<input type="hidden" name="return_to" value="' . $esc(currentSavedReturnTarget()) . '">';
    if ($variant === 'text') {
        $html .= '<button type="submit" class="btn btn-secondary btn-block save-btn save-btn-text' . ($saved ? ' is-saved' : '') . '" aria-pressed="' . ($saved ? 'true' : 'false') . '">'
            . '<i class="fa-regular fa-heart save-icon-off" aria-hidden="true"></i><i class="fa-solid fa-heart save-icon-on" aria-hidden="true"></i>'
            . '<span class="save-label-off">Save to list</span><span class="save-label-on">Saved to list</span>'
            . '</button>';
    } else {
        $html .= '<button type="submit" class="save-btn save-btn-icon' . ($saved ? ' is-saved' : '') . '" aria-pressed="' . ($saved ? 'true' : 'false') . '" aria-label="' . $esc($saved ? 'Remove ' . $name . ' from saved list' : 'Save ' . $name) . '" title="' . ($saved ? 'Remove from saved list' : 'Save to list') . '">'
            . '<i class="fa-regular fa-heart save-icon-off" aria-hidden="true"></i><i class="fa-solid fa-heart save-icon-on" aria-hidden="true"></i>'
            . '</button>';
    }
    return $html . '</form>';
}

function findReviewableOrderId($customerId, $productId) {
    ensureStoreSchema();
    try {
        $existing = getDB()->prepare("SELECT 1 FROM product_reviews WHERE customer_id = ? AND product_id = ? LIMIT 1");
        $existing->execute([(int)$customerId, (int)$productId]);
        if ($existing->fetchColumn()) {
            return 0;
        }
        $stmt = getDB()->prepare("
            SELECT o.id
            FROM orders o
            INNER JOIN order_items oi ON oi.order_id = o.id
            WHERE o.customer_id = ? AND o.status = 'delivered' AND oi.product_id = ?
            ORDER BY o.id DESC
            LIMIT 1
        ");
        $stmt->execute([(int)$customerId, (int)$productId]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        logAppError('Finding reviewable order failed', $e);
        return 0;
    }
}

function renderReviewStars($rating, $extraClass = '') {
    $rating = max(0, min(5, (float)$rating));
    $text = (abs($rating - round($rating)) < 0.05) ? (string)(int)round($rating) : number_format($rating, 1);
    $html = '<span class="rv-stars' . ($extraClass !== '' ? ' ' . htmlspecialchars($extraClass, ENT_QUOTES, 'UTF-8') : '') . '" role="img" aria-label="' . $text . ' out of 5 stars">';
    for ($i = 1; $i <= 5; $i++) {
        if ($rating >= $i) {
            $html .= '<i class="fa-solid fa-star" aria-hidden="true"></i>';
        } elseif ($rating >= $i - 0.5) {
            $html .= '<i class="fa-solid fa-star-half-stroke" aria-hidden="true"></i>';
        } else {
            $html .= '<i class="fa-regular fa-star" aria-hidden="true"></i>';
        }
    }
    return $html . '</span>';
}

const SUPPORT_RESPONSE_TIME = '1 to 2 business days';
const SUPPORT_FOLLOWUP_MAX_LENGTH = 2000;

function ensureSupportTables() {
    static $ready = false;
    if ($ready) {
        return;
    }
    try {
        $db = getDB();
        $db->exec("
            CREATE TABLE IF NOT EXISTS support_followups (
                id INT PRIMARY KEY AUTO_INCREMENT,
                ticket_id INT NOT NULL,
                user_id INT NOT NULL,
                message TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_followup_ticket (ticket_id),
                INDEX idx_followup_user_created (user_id, created_at),
                FOREIGN KEY (ticket_id) REFERENCES contact_messages(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $columnStmt = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'closed_at'");
        if ((int)$columnStmt->fetchColumn() === 0) {
            $db->exec("ALTER TABLE contact_messages ADD COLUMN closed_at DATETIME NULL AFTER replied_at");
        }
        $ready = true;
    } catch (Exception $e) {
        logAppError('Creating support tables failed', $e);
    }
}

function supportTicketStatus(array $ticket) {
    if (!empty($ticket['closed_at'])) {
        return 'closed';
    }
    return !empty($ticket['admin_reply']) ? 'answered' : 'pending';
}

function getSupportFollowups(array $ticketIds) {
    ensureSupportTables();
    $ticketIds = array_values(array_unique(array_filter(array_map('intval', $ticketIds), function ($id) {
        return $id > 0;
    })));
    if (!$ticketIds) {
        return [];
    }
    $grouped = [];
    try {
        $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));
        $stmt = getDB()->prepare("SELECT id, ticket_id, message, created_at FROM support_followups WHERE ticket_id IN ($placeholders) ORDER BY created_at ASC, id ASC");
        $stmt->execute($ticketIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int)$row['ticket_id']][] = $row;
        }
    } catch (Exception $e) {
        logAppError('Loading support follow-ups failed', $e);
    }
    return $grouped;
}

function addSupportFollowup($ticketId, $userId, $message) {
    ensureSupportTables();
    $message = trim((string)$message);
    $length = mb_strlen($message, 'UTF-8');
    if ($length < 2) {
        return ['ok' => false, 'error' => 'Please write at least 2 characters in your follow-up.'];
    }
    if ($length > SUPPORT_FOLLOWUP_MAX_LENGTH) {
        return ['ok' => false, 'error' => 'Please keep your follow-up to ' . SUPPORT_FOLLOWUP_MAX_LENGTH . ' characters or fewer.'];
    }
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT id FROM contact_messages WHERE id = ? AND user_id = ? AND admin_reply IS NULL AND closed_at IS NULL");
        $stmt->execute([(int)$ticketId, (int)$userId]);
        if (!$stmt->fetchColumn()) {
            return ['ok' => false, 'error' => 'Follow-ups can only be added to tickets that are still waiting for a reply.'];
        }
        $recent = $db->prepare("SELECT COUNT(*) FROM support_followups WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
        $recent->execute([(int)$userId]);
        if ((int)$recent->fetchColumn() >= 5) {
            return ['ok' => false, 'error' => MSG_RATE_LIMITED];
        }
        $db->prepare("INSERT INTO support_followups (ticket_id, user_id, message) VALUES (?, ?, ?)")->execute([(int)$ticketId, (int)$userId, $message]);
        $db->prepare("UPDATE contact_messages SET is_read = 0 WHERE id = ?")->execute([(int)$ticketId]);
        return ['ok' => true, 'error' => ''];
    } catch (Exception $e) {
        logAppError('Saving support follow-up failed', $e);
        return ['ok' => false, 'error' => "We couldn't send your follow-up right now. Please try again later."];
    }
}

/* ---------- New-item alerts (dots) ---------- */

const ADMIN_SEEN_SECTIONS = ['orders', 'reviews', 'messages', 'followups'];

function ensureNotificationSchema() {
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    ensureSupportTables();
    try {
        $db = getDB();
        $column = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'reply_seen_at'");
        if ((int)$column->fetchColumn() === 0) {
            $db->exec("ALTER TABLE contact_messages ADD COLUMN reply_seen_at DATETIME NULL AFTER replied_at");
            $db->exec("UPDATE contact_messages SET reply_seen_at = replied_at WHERE admin_reply IS NOT NULL");
        }
        $db->exec("
            CREATE TABLE IF NOT EXISTS admin_seen_markers (
                admin_id INT NOT NULL,
                section VARCHAR(20) NOT NULL,
                last_seen_id INT NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (admin_id, section),
                FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $ready = true;
    } catch (Exception $e) {
        logAppError('Creating new-item alert tables failed', $e);
    }
    return $ready;
}

/** Tickets with a support reply the customer has not opened My Messages for yet. */
function customerUnreadReplyIds($userId) {
    if (!ensureNotificationSchema()) {
        return [];
    }
    try {
        $stmt = getDB()->prepare("SELECT id FROM contact_messages WHERE user_id = ? AND admin_reply IS NOT NULL AND replied_at IS NOT NULL AND (reply_seen_at IS NULL OR reply_seen_at < replied_at)");
        $stmt->execute([(int)$userId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) {
        logAppError('Loading unread support replies failed', $e);
        return [];
    }
}

function markCustomerRepliesSeen($userId) {
    if (!ensureNotificationSchema()) {
        return;
    }
    try {
        getDB()->prepare("UPDATE contact_messages SET reply_seen_at = NOW() WHERE user_id = ? AND admin_reply IS NOT NULL AND (reply_seen_at IS NULL OR reply_seen_at < replied_at)")
            ->execute([(int)$userId]);
    } catch (Exception $e) {
        logAppError('Marking support replies as seen failed', $e);
    }
}

function adminSectionMaxId($section) {
    $tables = ['orders' => 'orders', 'reviews' => 'product_reviews', 'messages' => 'contact_messages', 'followups' => 'support_followups'];
    return (int)getDB()->query('SELECT COALESCE(MAX(id), 0) FROM ' . $tables[$section])->fetchColumn();
}

/** The admin's last-seen id per section. A section never seen before starts at the newest item, so old items do not show as new. */
function adminSeenMarkers($adminId, $reload = false) {
    static $cache = [];
    $adminId = (int)$adminId;
    if (isset($cache[$adminId]) && !$reload) {
        return $cache[$adminId];
    }
    $markers = array_fill_keys(ADMIN_SEEN_SECTIONS, null);
    if (!ensureNotificationSchema()) {
        return $cache[$adminId] = array_fill_keys(ADMIN_SEEN_SECTIONS, PHP_INT_MAX);
    }
    $db = getDB();
    $stmt = $db->prepare('SELECT section, last_seen_id FROM admin_seen_markers WHERE admin_id = ?');
    $stmt->execute([$adminId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (array_key_exists($row['section'], $markers)) {
            $markers[$row['section']] = (int)$row['last_seen_id'];
        }
    }
    $insert = $db->prepare('INSERT IGNORE INTO admin_seen_markers (admin_id, section, last_seen_id) VALUES (?, ?, ?)');
    foreach ($markers as $section => $value) {
        if ($value === null) {
            $markers[$section] = adminSectionMaxId($section);
            $insert->execute([$adminId, $section, $markers[$section]]);
        }
    }
    return $cache[$adminId] = $markers;
}

/** How many orders, reviews and messages (new tickets or customer follow-ups) arrived since the admin last opened each page. */
function adminNewCounts($adminId) {
    $counts = ['orders' => 0, 'reviews' => 0, 'messages' => 0];
    try {
        $m = adminSeenMarkers($adminId);
        $db = getDB();
        $q = function ($sql, $id) use ($db) {
            $stmt = $db->prepare($sql);
            $stmt->execute([$id]);
            return (int)$stmt->fetchColumn();
        };
        $counts['orders'] = $q('SELECT COUNT(*) FROM orders WHERE id > ?', $m['orders']);
        $counts['reviews'] = $q('SELECT COUNT(*) FROM product_reviews WHERE id > ? AND deleted_at IS NULL', $m['reviews']);
        $counts['messages'] = $q('SELECT COUNT(*) FROM contact_messages WHERE id > ?', $m['messages'])
            + $q('SELECT COUNT(DISTINCT ticket_id) FROM support_followups WHERE id > ?', $m['followups']);
    } catch (Exception $e) {
        logAppError('Counting new admin items failed', $e);
    }
    return $counts;
}

/**
 * Marks a page's items as seen and returns the markers from before this visit, so the page can flag the rows that were new.
 * Filter refreshes (XMLHttpRequest) reuse the markers from the last full page load.
 */
function adminTakeNewSince($adminId, array $sections) {
    $isRefresh = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    $before = [];
    try {
        $markers = adminSeenMarkers($adminId);
        foreach ($sections as $section) {
            $key = 'admin_new_since_' . $section;
            if ($isRefresh && isset($_SESSION[$key])) {
                $before[$section] = (int)$_SESSION[$key];
                continue;
            }
            $before[$section] = $markers[$section];
            $_SESSION[$key] = $markers[$section];
            $max = adminSectionMaxId($section);
            if ($max > $markers[$section]) {
                getDB()->prepare('UPDATE admin_seen_markers SET last_seen_id = ? WHERE admin_id = ? AND section = ?')->execute([$max, (int)$adminId, $section]);
            }
        }
        adminSeenMarkers($adminId, true);
    } catch (Exception $e) {
        logAppError('Marking admin items as seen failed', $e);
        foreach ($sections as $section) {
            $before[$section] = $before[$section] ?? PHP_INT_MAX;
        }
    }
    return $before;
}

function newItemDot($label = 'New') {
    return '<span class="new-dot" title="' . htmlspecialchars($label) . '"><span class="sr-only">' . htmlspecialchars($label) . '</span></span>';
}
