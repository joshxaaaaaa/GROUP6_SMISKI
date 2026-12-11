<?php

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
