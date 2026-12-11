<?php

function smisOrderExplain(array $o): array {
    $status = (string)$o['status'];
    $pay = (string)($o['payment_status'] ?? 'unpaid');
    $method = mb_strtolower((string)$o['payment_method']);
    $isCod = strpos($method, 'cod') !== false;
    $isWallet = (bool)preg_match('/gcash|wallet|maya/', $method);
    $received = !empty($o['customer_received_at']);

    switch ($status) {
        case 'pending':
            $meaning = 'Placed: the store has received the order but has not started preparing it yet.';
            if ($isWallet && $pay === 'pending_verification') {
                $meaning .= ' It is waiting for the team to check the uploaded e-wallet receipt; once the payment is approved, the order moves to Processing.';
            }
            $todo = 'It can still be cancelled in Track Orders with "Cancel order". Items, address, phone and payment method cannot be edited on the site; to change them, cancel and order again, or ask the team with the order number.';
            break;
        case 'processing':
            $meaning = 'Processing: the team is preparing and packing the order.';
            $todo = 'It can no longer be cancelled on the site. For a change or cancellation request, contact the team quickly with the order number; they decide case by case.';
            break;
        case 'shipped':
            $meaning = 'Shipped: the order has left the store and is with the courier. Delivery time depends on the location and courier; there is no live courier tracking or exact delivery date on this site.';
            if (!$received) {
                $todo = $isCod
                    ? 'When it arrives, pay the courier in cash, then press "Received and Paid" on the order in Track Orders.'
                    : 'When it arrives, press "Confirm Received" on the order in Track Orders.';
            } elseif ($isCod && $pay === 'pending_verification') {
                $todo = 'You confirmed it arrived and reported the COD payment; the store is verifying it. Nothing else is needed.';
            } elseif ($isCod && $pay === 'rejected') {
                $todo = 'Your COD payment report was not accepted. Report the payment again from Track Orders, or contact the team.';
            } else {
                $todo = 'You confirmed it arrived. The store will mark it Delivered.';
            }
            break;
        case 'delivered':
            $meaning = 'Delivered: the order is complete.';
            $todo = 'You can review the items from Track Orders. For a wrong, missing or damaged item, contact the team with the order number and photos.';
            break;
        case 'cancelled':
            $meaning = 'Cancelled: this order will not be shipped.';
            if ($isWallet && $pay === 'rejected') {
                $meaning .= ' The e-wallet receipt could not be verified, so the order was cancelled and the items went back to stock.';
            }
            $todo = 'A new order can be placed anytime. For payment or refund questions, contact the team with the order number; refunds are reviewed case by case.';
            break;
        default:
            $meaning = ucfirst($status) . '.';
            $todo = 'Contact the team with the order number for details.';
    }

    switch ($pay) {
        case 'paid':
            $payMeaning = 'Paid: the payment is confirmed.';
            break;
        case 'pending_verification':
            $payMeaning = $isCod
                ? 'Awaiting approval: you reported paying the courier and the team is verifying it.'
                : 'Awaiting approval: the team is checking the receipt screenshot by hand. There is no need to upload it again.';
            break;
        case 'rejected':
            $payMeaning = $isCod
                ? 'Rejected: the COD payment report was not accepted.'
                : 'Rejected: the payment receipt could not be verified.';
            break;
        default:
            if ($status === 'cancelled') {
                $payMeaning = 'Nothing to pay: the order was cancelled before any payment was made.';
            } else {
                $payMeaning = $isCod ? 'Unpaid for now: Cash on Delivery is paid to the courier when the order arrives.' : 'Unpaid.';
            }
    }

    return ['status_meaning' => $meaning, 'payment_meaning' => $payMeaning, 'what_you_can_do' => $todo];
}

function smisOrderSummary(array $o): array {
    $labels = ['pending' => 'Placed', 'processing' => 'Processing', 'shipped' => 'Shipped', 'delivered' => 'Delivered', 'cancelled' => 'Cancelled'];
    $payLabels = ['paid' => 'Paid', 'pending_verification' => 'Awaiting approval', 'rejected' => 'Rejected', 'unpaid' => 'Unpaid'];
    return [
        'order_number' => $o['order_number'],
        'placed_on' => date('M j, Y g:i A', strtotime($o['created_at'])),
        'status' => $labels[$o['status']] ?? $o['status'],
        'last_update' => date('M j, Y g:i A', strtotime($o['updated_at'])),
        'payment_method' => (string)$o['payment_method'],
        'payment_status' => $payLabels[(string)$o['payment_status']] ?? (string)$o['payment_status'],
        'total' => smisPeso($o['total_amount']),
    ] + smisOrderExplain($o);
}

function smisToolRecentOrders(PDO $db, int $userId, array $args): array {
    $limit = max(1, min(5, (int)($args['limit'] ?? 3)));
    $stmt = $db->prepare('SELECT id, order_number, status, payment_method, payment_status, customer_received_at, total_amount, created_at, updated_at
                          FROM orders WHERE customer_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit);
    $stmt->execute([$userId]);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$orders) {
        return [['orders' => [], 'note' => 'This customer has no orders yet.'], null];
    }
    $items = $db->prepare('SELECT oi.product_name AS name, oi.quantity FROM order_items oi WHERE oi.order_id = ?');
    $out = [];
    foreach ($orders as $o) {
        $items->execute([$o['id']]);
        $names = array_map(function ($i) { return (int)$i['quantity'] . ' x ' . ($i['name'] ?? 'Removed product'); }, $items->fetchAll(PDO::FETCH_ASSOC));
        $out[] = smisOrderSummary($o) + ['items' => implode(', ', array_slice($names, 0, 6)) . (count($names) > 6 ? ', …' : '')];
    }
    return [['orders' => $out], null];
}

function smisToolOrderDetails(PDO $db, int $userId, array $args): array {
    $number = strtoupper(trim((string)($args['order_number'] ?? '')));
    if (!preg_match('/^[A-Z0-9\-]{3,50}$/', $number)) {
        return [['error' => 'That does not look like an order number. Order numbers look like ORD-20261204-0123.'], null];
    }
    $stmt = $db->prepare('SELECT * FROM orders WHERE order_number = ? AND customer_id = ?');
    $stmt->execute([$number, $userId]);
    $o = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$o) {
        return [['error' => 'No order with that number was found on this customer\'s account.'], null];
    }
    $items = $db->prepare('SELECT oi.product_name AS name, oi.quantity, oi.price FROM order_items oi WHERE oi.order_id = ?');
    $items->execute([$o['id']]);
    $lines = array_map(function ($i) {
        return ['product' => $i['name'] ?? 'Removed product', 'quantity' => (int)$i['quantity'], 'unit_price' => smisPeso($i['price'])];
    }, $items->fetchAll(PDO::FETCH_ASSOC));

    $where = array_filter([$o['delivery_city_name'] ?? '', $o['delivery_province_name'] ?? '']);
    $detail = smisOrderSummary($o) + [
        'items' => $lines,
        'subtotal' => smisPeso($o['subtotal']),
        'discount' => (float)$o['discount_amount'] > 0 ? '-' . smisPeso($o['discount_amount']) . ($o['discount_type'] ? ' (' . $o['discount_type'] . ')' : '') : 'none',
        'shipping_fee' => smisPeso($o['shipping_cost']),
        'vat' => smisPeso($o['tax_amount']),
        'delivering_to' => $where ? implode(', ', $where) : 'the address given at checkout',
    ];
    return [['order' => $detail], null];
}
