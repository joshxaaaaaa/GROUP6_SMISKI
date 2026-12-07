<?php

function ensureCartTable() {
    static $ready = false;
    if ($ready) {
        return;
    }
    getDB()->exec("
        CREATE TABLE IF NOT EXISTS cart_items (
            id INT PRIMARY KEY AUTO_INCREMENT,
            user_id INT NOT NULL,
            product_id INT NOT NULL,
            quantity INT NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_cart_user_product (user_id, product_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $ready = true;
}

function isCartCustomer() {
    return isCustomerLoggedIn();
}

function loadSavedCart($userId) {
    $stmt = getDB()->prepare("
        SELECT ci.product_id, ci.quantity
        FROM cart_items ci
        INNER JOIN products p ON p.id = ci.product_id
        WHERE ci.user_id = ? AND ci.quantity > 0
        ORDER BY ci.id ASC
    ");
    $stmt->execute([$userId]);
    $cart = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cart[(int)$row['product_id']] = (int)$row['quantity'];
    }
    return $cart;
}

function saveCart($userId, array $cart) {
    $db = getDB();
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        $db->prepare("DELETE FROM cart_items WHERE user_id = ?")->execute([$userId]);
        $ins = $db->prepare("INSERT INTO cart_items (user_id, product_id, quantity) VALUES (?, ?, ?)");
        foreach ($cart as $productId => $qty) {
            $productId = (int)$productId;
            $qty = (int)$qty;
            if ($productId > 0 && $qty > 0) {
                $ins->execute([$userId, $productId, $qty]);
            }
        }
        if ($ownTransaction) {
            $db->commit();
        }
    } catch (Exception $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function syncCustomerCart() {
    static $syncedThisRequest = false;
    if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
        $_SESSION['cart'] = [];
    }
    if ($syncedThisRequest || !isCartCustomer()) {
        return;
    }
    $userId = (int)$_SESSION['user_id'];
    try {
        ensureCartTable();
        $saved = loadSavedCart($userId);

        if (($_SESSION['cart_synced_for'] ?? null) !== $userId) {
            $guestCart = $_SESSION['cart'];
            foreach ($guestCart as $productId => $qty) {
                $productId = (int)$productId;
                $qty = (int)$qty;
                if ($productId > 0 && $qty > 0) {
                    $saved[$productId] = ($saved[$productId] ?? 0) + $qty;
                }
            }
            if (!empty($guestCart)) {
                saveCart($userId, $saved);
                $saved = loadSavedCart($userId);
            }
            $_SESSION['cart_synced_for'] = $userId;
        }

        $_SESSION['cart'] = $saved;
        $syncedThisRequest = true;
    } catch (Exception $e) {
    }
}

function persistCart() {
    if (!isCartCustomer()) {
        return;
    }
    try {
        ensureCartTable();
        saveCart((int)$_SESSION['user_id'], $_SESSION['cart'] ?? []);
    } catch (Exception $e) {
    }
}
