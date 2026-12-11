<?php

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
