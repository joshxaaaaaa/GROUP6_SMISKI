<?php
/**
 * Order creation shared by Cash on Delivery checkout and confirmed PayMongo payments.
 * The caller owns the database transaction.
 */

require_once __DIR__ . '/ph_address.php';

/**
 * Insert an order, its items, and take the stock.
 *
 * $order keys: customer_id, customer_name, phone, address (array from validatePhAddress, with 'full'),
 *   payment_method, payment_status, subtotal, discount_type, discount_amount, discount_id,
 *   shipping_cost, tax_amount, total_amount, status, and optionally payment_receipt,
 *   payment_provider, payment_reference, checkout_session_id.
 * $items: list of [id, name, price, quantity, subtotal].
 *
 * With $strictStock, a short product throws a UserFacingException (the transaction should roll back).
 * Without it (payment already taken), stock is floored at zero and the shortfall is returned
 * so an administrator can follow up.
 *
 * @return array{id:int, order_number:string, shortfalls:array}
 */
function createOrderRecord(PDO $db, array $order, array $items, bool $strictStock = true): array {
    $columns = [
        'customer_id' => (int)$order['customer_id'],
        'customer_name' => $order['customer_name'],
        'phone' => $order['phone'],
        'delivery_address' => $order['address']['full'],
    ];
    $columns += phAddressColumns($order['address'], 'delivery_');
    $columns += [
        'payment_method' => $order['payment_method'],
        'payment_receipt' => $order['payment_receipt'] ?? null,
        'payment_status' => $order['payment_status'],
        'subtotal' => $order['subtotal'],
        'discount_type' => $order['discount_type'],
        'discount_amount' => $order['discount_amount'],
        'shipping_cost' => $order['shipping_cost'],
        'tax_amount' => $order['tax_amount'],
        'total_amount' => $order['total_amount'],
        'status' => $order['status'] ?? 'pending',
    ];
    if (!empty($order['payment_provider'])) {
        $columns['payment_provider'] = $order['payment_provider'];
        $columns['payment_reference'] = $order['payment_reference'] ?? null;
        $columns['checkout_session_id'] = $order['checkout_session_id'] ?? null;
    }
    if (ordersHaveDiscountColumn()) {
        $columns['discount_id'] = $order['discount_id'] ?? null;
    }

    $stmt = $db->prepare('INSERT INTO orders (' . implode(', ', array_keys($columns)) . ') VALUES ('
        . implode(', ', array_fill(0, count($columns), '?')) . ')');
    $stmt->execute(array_values($columns));
    $orderId = (int)$db->lastInsertId();

    $noStmt = $db->prepare('SELECT order_number FROM orders WHERE id = ?');
    $noStmt->execute([$orderId]);
    $orderNumber = (string)$noStmt->fetchColumn();

    $itemStmt = $db->prepare('INSERT INTO order_items (order_id, product_id, product_name, quantity, price, subtotal) VALUES (?, ?, ?, ?, ?, ?)');
    $stockStmt = $db->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ? AND status = 'active' AND stock_quantity >= ?");
    $stockLeftStmt = $db->prepare('SELECT stock_quantity FROM products WHERE id = ?');
    $floorStmt = $db->prepare('UPDATE products SET stock_quantity = 0 WHERE id = ?');
    $shortfalls = [];

    foreach ($items as $item) {
        $qty = (int)$item['quantity'];
        $stockStmt->execute([$qty, $item['id'], $qty]);
        if ($stockStmt->rowCount() === 0) {
            $stockLeftStmt->execute([$item['id']]);
            $left = max(0, (int)$stockLeftStmt->fetchColumn());
            if ($strictStock) {
                throw new UserFacingException('"' . $item['name'] . '": ' . msgInsufficientStock($left) . ' Please update the quantity in your cart.', 409);
            }
            $floorStmt->execute([$item['id']]);
            $shortfalls[] = ['product_id' => (int)$item['id'], 'name' => $item['name'], 'ordered' => $qty, 'available' => $left];
        }
        $itemStmt->execute([$orderId, $item['id'], $item['name'], $qty, $item['price'], $item['subtotal']]);
    }

    return ['id' => $orderId, 'order_number' => $orderNumber, 'shortfalls' => $shortfalls];
}

/**
 * Remove ordered quantities from a customer's saved cart (keeps anything added since).
 */
function removeOrderedItemsFromCart(int $customerId, array $items): void {
    try {
        ensureCartTable();
        $cart = loadSavedCart($customerId);
        foreach ($items as $item) {
            $productId = (int)$item['id'];
            if (isset($cart[$productId])) {
                $cart[$productId] -= (int)$item['quantity'];
                if ($cart[$productId] <= 0) {
                    unset($cart[$productId]);
                }
            }
        }
        saveCart($customerId, $cart);
        if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] === $customerId) {
            $_SESSION['cart'] = $cart;
        }
    } catch (Exception $e) {
        logAppError('Clearing purchased items from cart failed', $e);
    }
}
