<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

$db = getDB();

$isCustomer = isCustomerLoggedIn();
$validOrderStatuses = ['pending', 'processing', 'shipped', 'delivered', 'cancelled'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isCustomer) {
        requireCustomerAccess('orders.php');
    }
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['cancel_order', 'confirm_received', 'report_cod_paid'], true)) {
        abortRequest(400, MSG_INVALID_OPERATION, 'orders.php');
    }
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        abortRequest(403, MSG_SESSION_EXPIRED, 'orders.php');
    }

    $rawOrderId = $_POST['order_id'] ?? '';
    $orderId = is_string($rawOrderId) && ctype_digit($rawOrderId) ? (int)$rawOrderId : 0;
    if ($orderId < 1) {
        abortRequest(400, MSG_INVALID_OPERATION, 'orders.php');
    }

    try {
        $db->beginTransaction();
        $orderStmt = $db->prepare("SELECT status, payment_method, payment_status, customer_received_at FROM orders WHERE id = ? AND customer_id = ? FOR UPDATE");
        $orderStmt->execute([$orderId, (int)$_SESSION['user_id']]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            $db->rollBack();
            setFlash('error', 'This order could not be found on your account.');
            header('Location: orders.php', true, 303);
            exit;
        }

        if ($action === 'cancel_order' && $order['status'] !== 'pending') {
            $db->rollBack();
            setFlash('error', 'Only orders with Placed status can be cancelled.');
            header('Location: orders.php?order_number=' . $orderId, true, 303);
            exit;
        }

        if ($action === 'confirm_received') {
            if ($order['status'] !== 'shipped' || $order['customer_received_at'] !== null) {
                $db->rollBack();
                setFlash('error', 'You can confirm receipt once the order has shipped.');
                header('Location: orders.php?order_number=' . $orderId, true, 303);
                exit;
            }

            $isCod = strpos(strtolower((string)$order['payment_method']), 'cod') !== false;
            if ($isCod) {
                $update = $db->prepare("UPDATE orders SET customer_received_at = NOW(), payment_status = CASE WHEN payment_status IN ('unpaid', 'rejected') THEN 'pending_verification' ELSE payment_status END WHERE id = ? AND customer_id = ? AND status = 'shipped' AND customer_received_at IS NULL");
            } else {
                $update = $db->prepare("UPDATE orders SET customer_received_at = NOW() WHERE id = ? AND customer_id = ? AND status = 'shipped' AND customer_received_at IS NULL");
            }
            $update->execute([$orderId, (int)$_SESSION['user_id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('The order receipt confirmation could not be saved.');
            }
            $db->commit();
            logActivity((int)$_SESSION['user_id'], 'ORDER_RECEIVED_CONFIRMED', "Customer confirmed receipt of Order ID $orderId.");
            if ($isCod && in_array($order['payment_status'], ['unpaid', 'rejected'], true)) {
                logActivity((int)$_SESSION['user_id'], 'COD_PAYMENT_REPORTED', "Customer reported COD payment for Order ID $orderId.");
                setFlash('success', 'Receipt and COD payment reported. The store will verify your payment.');
            } else {
                setFlash('success', 'Receipt confirmed. The store can now finalize your order.');
            }
            header('Location: orders.php?order_number=' . $orderId, true, 303);
            exit;
        }

        if ($action === 'report_cod_paid') {
            $isCod = strpos(strtolower((string)$order['payment_method']), 'cod') !== false;
            if (!$isCod || $order['status'] !== 'shipped' || $order['customer_received_at'] === null
                || !in_array($order['payment_status'], ['unpaid', 'rejected'], true)) {
                $db->rollBack();
                setFlash('error', 'Confirm receipt first, then report your COD payment for store verification.');
                header('Location: orders.php?order_number=' . $orderId, true, 303);
                exit;
            }

            $update = $db->prepare("UPDATE orders SET payment_status = 'pending_verification' WHERE id = ? AND customer_id = ? AND status = 'shipped' AND customer_received_at IS NOT NULL AND payment_status IN ('unpaid', 'rejected')");
            $update->execute([$orderId, (int)$_SESSION['user_id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('The COD payment report could not be saved.');
            }
            $db->commit();
            logActivity((int)$_SESSION['user_id'], 'COD_PAYMENT_REPORTED', "Customer reported COD payment for Order ID $orderId.");
            setFlash('success', 'Your COD payment was reported and is awaiting store approval.');
            header('Location: orders.php?order_number=' . $orderId, true, 303);
            exit;
        }

        $itemsStmt = $db->prepare("SELECT product_id, COALESCE(stock_deducted_quantity, quantity) AS quantity FROM order_items WHERE order_id = ?");
        $itemsStmt->execute([$orderId]);
        $restoreStockStmt = $db->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
        foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $restoreStockStmt->execute([(int)$item['quantity'], (int)$item['product_id']]);
        }

        $cancelStmt = $db->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ? AND customer_id = ? AND status = 'pending'");
        $cancelStmt->execute([$orderId, (int)$_SESSION['user_id']]);
        if ($cancelStmt->rowCount() !== 1) {
            throw new RuntimeException('The pending order status changed before cancellation completed.');
        }

        $db->commit();
        logActivity((int)$_SESSION['user_id'], 'ORDER_CANCELLED_BY_CUSTOMER', "Customer cancelled Order ID $orderId.");
        setFlash('success', 'Your order was cancelled.');
        header('Location: orders.php?status=cancelled', true, 303);
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        setFlash('error', 'The order could not be cancelled. ' . safeErrorMessage($e, 'Please try again.'));
        header('Location: orders.php?order_number=' . $orderId, true, 303);
        exit;
    }
}

$rawOrderNum = $_GET['order_number'] ?? '';
$searchOrderNum = is_string($rawOrderNum) ? trim($rawOrderNum) : '';
$searchError = '';
if (!is_string($rawOrderNum) || ($searchOrderNum !== '' && !preg_match('/^[A-Za-z0-9-]{1,50}$/', $searchOrderNum))) {
    $searchError = 'Please enter a valid order number using letters, numbers and dashes only (e.g. ORD-20261125-1234).';
    $searchOrderNum = '';
}

$rawStatusFilter = $_GET['status'] ?? '';
$statusFilter = is_string($rawStatusFilter) ? strtolower(trim($rawStatusFilter)) : '';
if (!is_string($rawStatusFilter) || ($statusFilter !== '' && !in_array($statusFilter, $validOrderStatuses, true))) {
    $searchError = $searchError ?: 'Please select a valid order status.';
    $statusFilter = '';
}

$orders = [];
$trackedOrder = null;
$searched = false;
$successMessage = getFlash('success');
$actionError = getFlash('error');

if (!empty($searchOrderNum)) {
    $searched = true;
    if ($isCustomer) {
        $query = "SELECT * FROM orders WHERE customer_id = ? AND (order_number = ? OR id = ?)";
        $params = [(int)$_SESSION['user_id'], $searchOrderNum, ctype_digit($searchOrderNum) ? (int)$searchOrderNum : 0];
        if ($statusFilter !== '') {
            $query .= " AND status = ?";
            $params[] = $statusFilter;
        }
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        $trackedOrder = $stmt->fetch();
    } elseif (isAdminLoggedIn()) {
        $stmt = $db->prepare("SELECT * FROM orders WHERE order_number = ? OR id = ?");
        $stmt->execute([$searchOrderNum, ctype_digit($searchOrderNum) ? (int)$searchOrderNum : 0]);
        $trackedOrder = $stmt->fetch();
    } else {
        requireCustomerAccess('orders.php?order_number=' . rawurlencode($searchOrderNum));
    }
}

if ($isCustomer) {
    $query = "SELECT * FROM orders WHERE customer_id = ?";
    $params = [(int)$_SESSION['user_id']];
    if ($statusFilter !== '') {
        $query .= " AND status = ?";
        $params[] = $statusFilter;
    }
    $stmt = $db->prepare($query . " ORDER BY created_at DESC");
    $stmt->execute($params);
    $orders = $stmt->fetchAll();
} elseif ($trackedOrder) {
    $orders = [$trackedOrder];
}

if ($trackedOrder) {
    $found = false;
    foreach ($orders as $o) {
        if ($o['id'] == $trackedOrder['id']) {
            $found = true;
            break;
        }
    }
    if (!$found) {
        array_unshift($orders, $trackedOrder);
    }
}

$timelineHistoryByOrder = [];
if ($orders) {
    $ordersById = [];
    $historyConditions = [];
    $historyParams = [];
    foreach ($orders as $order) {
        $orderId = (int)$order['id'];
        if (isset($ordersById[$orderId])) {
            continue;
        }
        $ordersById[$orderId] = $order;
        $historyConditions[] = "(action = 'ORDER_STATUS_UPDATED' AND description LIKE ?)";
        $historyParams[] = "Updated order ID {$orderId} status from %";
        $historyConditions[] = "(action = 'PAYMENT_APPROVED' AND description = ?)";
        $historyParams[] = "Approved payment for Order ID {$orderId}";
    }

    $historyStmt = $db->prepare(
        "SELECT action, description, created_at
         FROM activity_logs
         WHERE " . implode(' OR ', $historyConditions) . "
         ORDER BY created_at ASC, id ASC"
    );
    $historyStmt->execute($historyParams);
    foreach ($historyStmt->fetchAll(PDO::FETCH_ASSOC) as $history) {
        if (
            $history['action'] === 'ORDER_STATUS_UPDATED'
            && preg_match('/^Updated order ID ([0-9]+) status from [a-z]+ to: ([a-z]+)$/', (string)$history['description'], $matches)
        ) {
            $orderId = (int)$matches[1];
            $nextStatus = $matches[2];
            if (
                isset($ordersById[$orderId])
                && in_array($nextStatus, ['processing', 'shipped', 'delivered'], true)
                && !isset($timelineHistoryByOrder[$orderId][$nextStatus])
            ) {
                $timelineHistoryByOrder[$orderId][$nextStatus] = $history['created_at'];
            }
        } elseif (
            $history['action'] === 'PAYMENT_APPROVED'
            && preg_match('/^Approved payment for Order ID ([0-9]+)$/', (string)$history['description'], $matches)
        ) {
            $orderId = (int)$matches[1];
            $paymentMethod = strtolower((string)($ordersById[$orderId]['payment_method'] ?? ''));
            if (
                isset($ordersById[$orderId])
                && strpos($paymentMethod, 'cod') === false
                && !isset($timelineHistoryByOrder[$orderId]['processing'])
            ) {
                $timelineHistoryByOrder[$orderId]['processing'] = $history['created_at'];
            }
        }
    }
}

function getOrderItems($orderId) {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT oi.*, p.image AS product_image
        FROM order_items oi
        LEFT JOIN products p ON p.id = oi.product_id
        WHERE oi.order_id = ?
        ORDER BY oi.id ASC
    ");
    $stmt->execute([$orderId]);
    return $stmt->fetchAll();
}

$itemsByOrder = [];
$deliveredProductIds = [];
foreach ($orders as $order) {
    $orderId = (int)$order['id'];
    $itemsByOrder[$orderId] = getOrderItems($orderId);
    if ($isCustomer && strtolower($order['status']) === 'delivered') {
        foreach ($itemsByOrder[$orderId] as $item) {
            $deliveredProductIds[] = (int)$item['product_id'];
        }
    }
}

$customerReviewsByOrderProduct = [];
$deliveredOrderIds = [];
foreach ($orders as $order) {
    if ($isCustomer && strtolower($order['status']) === 'delivered') {
        $deliveredOrderIds[] = (int)$order['id'];
    }
}
$deliveredOrderIds = array_values(array_unique(array_filter($deliveredOrderIds)));
if ($isCustomer && $deliveredOrderIds) {
    ensureStoreSchema();
    $placeholders = implode(',', array_fill(0, count($deliveredOrderIds), '?'));
    $reviewStmt = $db->prepare("SELECT order_id, product_id, rating, status, deleted_at FROM product_reviews WHERE customer_id = ? AND order_id IN ($placeholders)");
    $reviewStmt->execute(array_merge([(int)$_SESSION['user_id']], $deliveredOrderIds));
    foreach ($reviewStmt->fetchAll(PDO::FETCH_ASSOC) as $review) {
        $key = (int)$review['order_id'] . ':' . (int)$review['product_id'];
        $customerReviewsByOrderProduct[$key] = $review;
    }
}

$selectedOrderId = 0;
if ($trackedOrder) {
    $selectedOrderId = $trackedOrder['id'];
} elseif (!empty($orders)) {
    $selectedOrderId = $orders[0]['id'];
}

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<?php
    $statusMeta = function ($status) {
        switch ($status) {
            case 'pending':    return ['st-pending',    'Placed',      'fa-clock'];
            case 'delivered':  return ['st-delivered',  'Delivered',  'fa-circle-check'];
            case 'shipped':    return ['st-shipped',    'Shipped',    'fa-truck-fast'];
            case 'processing': return ['st-processing', 'Processing', 'fa-arrows-rotate'];
            case 'cancelled':  return ['st-cancelled',  'Cancelled',  'fa-ban'];
            default:           return ['st-pending',    'Pending',    'fa-clock'];
        }
    };
    $paymentStatusMeta = function ($status) {
        switch ($status) {
            case 'paid': return ['st-delivered', 'Paid', 'fa-circle-check'];
            case 'pending_verification': return ['st-pending', 'Awaiting approval', 'fa-clock'];
            case 'rejected': return ['st-cancelled', 'Rejected', 'fa-circle-xmark'];
            default: return ['st-pending', ucfirst(str_replace('_', ' ', $status)), 'fa-clock'];
        }
    };
    $formatTimelineTime = static function ($value) {
        $timestamp = is_string($value) ? strtotime($value) : false;
        if ($timestamp === false) {
            return '<span class="tl-time tl-time-unavailable">Date not recorded</span>';
        }

        return '<time class="tl-time" datetime="' . htmlspecialchars(date(DATE_ATOM, $timestamp), ENT_QUOTES, 'UTF-8') . '">'
            . '<span>' . htmlspecialchars(date('M j, Y', $timestamp), ENT_QUOTES, 'UTF-8') . '</span>'
            . '<span>' . htmlspecialchars(date('g:i A', $timestamp), ENT_QUOTES, 'UTF-8') . '</span>'
            . '</time>';
    };
?>
<div class="container orders-page account-activity-shell">

    <div class="page-head orders-page-head">
        <div>
            <h1>Track your orders</h1>
            <p>Pick an order to see its status and where your package is.</p>
        </div>
    </div>

        <form method="GET" action="orders.php" class="catalog-filters orders-search<?= $isCustomer ? ' has-status-filter' : '' ?>" id="ordersSearchForm" role="search" data-customer-search="<?= $isCustomer ? 'true' : 'false' ?>" data-initial-status="<?= htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') ?>">
            <div class="filter-field filter-search">
                <span class="filter-label filter-label-spacer" aria-hidden="true"></span>
                <div class="field-search">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="text" id="order-search"<?= $isCustomer ? '' : ' name="order_number"' ?> maxlength="50" pattern="[A-Za-z0-9\-]+" title="Letters, numbers and dashes only" value="<?= htmlspecialchars($searchOrderNum) ?>" placeholder="Search order number" class="input" aria-label="Search order number" autocomplete="off">
                    <?php if ($searched || $statusFilter !== ''): ?>
                        <a href="orders.php" class="orders-search-clear" title="Clear search and filters" aria-label="Clear search and filters"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($isCustomer): ?>
                <div class="filter-field orders-status-field">
                    <label class="filter-label" for="ordersStatusFilter">Status</label>
                    <select id="ordersStatusFilter" name="status" class="select orders-status-filter" aria-label="Filter orders by status">
                    <option value="">All statuses</option>
                    <option value="pending"<?= $statusFilter === 'pending' ? ' selected' : '' ?>>Placed</option>
                    <option value="processing"<?= $statusFilter === 'processing' ? ' selected' : '' ?>>Processing</option>
                    <option value="shipped"<?= $statusFilter === 'shipped' ? ' selected' : '' ?>>Shipped</option>
                    <option value="delivered"<?= $statusFilter === 'delivered' ? ' selected' : '' ?>>Delivered</option>
                    <option value="cancelled"<?= $statusFilter === 'cancelled' ? ' selected' : '' ?>>Cancelled</option>
                    </select>
                </div>
            <?php endif; ?>
        </form>

    <?= alertBox('error', $searchError) ?>
    <?= alertBox('success', $successMessage) ?>
    <?= alertBox('error', $actionError) ?>

    <?php if ($searched && !$trackedOrder): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i>
            <span>No order found matching <strong>"<?= htmlspecialchars($searchOrderNum) ?>"</strong>. Please check your order number.</span>
        </div>
    <?php endif; ?>

    <?php if (empty($orders)): ?>
        <div class="card empty-state account-empty-state">
            <div class="account-empty-mascot" aria-hidden="true">
                <img class="account-empty-light" src="../assets/account-activity/empty-orders-light.webp" alt="" width="768" height="768">
                <img class="account-empty-dark" src="../assets/account-activity/empty-orders-dark.webp" alt="" width="768" height="768">
            </div>
            <h3>No orders found</h3>
            <p><?= $statusFilter !== '' ? 'You have no orders with this status.' : (isset($_SESSION['user_id']) ? "You haven't placed any orders yet." : "Log in to see your orders, or enter an order number above to track a package.") ?></p>
            <?php if ($statusFilter !== ''): ?>
                <a href="orders.php" class="btn btn-secondary">Show all orders</a>
            <?php endif; ?>
            <a href="index.php" class="btn btn-primary btn-lg account-aqua-cta"><i class="fa-solid fa-store"></i> Browse the catalog</a>
        </div>
    <?php else: ?>

        <div class="order-layout">

            <div>
                <div class="label order-list-heading" id="orderListHeading" style="margin-bottom:.6rem;">Your orders</div>
                <div class="order-list">
                    <?php foreach ($orders as $order): ?>
                        <?php $isSelected = ($order['id'] == $selectedOrderId); ?>
                        <button type="button" class="order-list-card <?= $isSelected ? 'active' : '' ?>" id="order-card-<?= (int)$order['id'] ?>" data-order-id="<?= (int)$order['id'] ?>" data-order-number="<?= htmlspecialchars($order['order_number'], ENT_QUOTES, 'UTF-8') ?>" data-order-status="<?= htmlspecialchars(strtolower((string)$order['status']), ENT_QUOTES, 'UTF-8') ?>" aria-controls="order-pane-<?= (int)$order['id'] ?>" aria-pressed="<?= $isSelected ? 'true' : 'false' ?>">
                            <span class="order-no"><?= htmlspecialchars($order['order_number']) ?></span>
                            <span class="ol-meta">
                                <span><?= date('M d, Y', strtotime($order['created_at'])) ?></span>
                                <b>₱<?= number_format($order['total_amount'], 2) ?></b>
                            </span>
                        </button>
                    <?php endforeach; ?>
                </div>
                <div class="orders-filter-empty" id="ordersFilterEmpty" role="status" hidden>
                    <span>No orders match your search.</span>
                </div>
            </div>

            <div class="order-details-list" id="orderDetailsList">
                <?php foreach ($orders as $order): ?>
                    <?php
                    $items = $itemsByOrder[(int)$order['id']] ?? [];
                    $status = strtolower($order['status']);

                    $step1 = true;
                    $step2 = in_array($status, ['processing', 'shipped', 'delivered']);
                    $step3 = in_array($status, ['shipped', 'delivered']);
                    $step4 = ($status === 'delivered');
                    $isCancelled = ($status === 'cancelled');
                    $isSelected = ($order['id'] == $selectedOrderId);
                    [$stClass, $stLabel, $stIcon] = $statusMeta($status);
                    $curStep = $step4 ? 4 : ($step3 ? 3 : ($step2 ? 2 : 1));
                    $timelineStepTimes = $timelineHistoryByOrder[(int)$order['id']] ?? [];
                    $timelineStepTimes['pending'] = $order['created_at'] ?? null;
                    ?>

                    <div class="order-detail-pane card" id="order-pane-<?= $order['id'] ?>" style="display: <?= $isSelected ? 'block' : 'none' ?>;">

                        <div class="od-head">
                            <div>
                                <span class="sr-only">Order number</span>
                                <h3><?= htmlspecialchars($order['order_number']) ?></h3>
                                <div class="faint" style="font-size:.86rem;">
                                    Placed on <?= date('F j, Y \a\t g:i A', strtotime($order['created_at'])) ?>
                                </div>
                            </div>
                            <div style="text-align:right;">
                                <span class="sr-only">Order status</span>
                                <span class="status-pill lg <?= $stClass ?>">
                                    <i class="fa-solid <?= $stIcon ?> <?= $status === 'processing' ? 'fa-spin' : '' ?>" aria-hidden="true"></i> <?= $stLabel ?>
                                </span>
                            </div>
                        </div>

                        <?php if (!$isCancelled): ?>
                            <ol class="timeline" aria-label="Order progress" style="--tl-progress: <?= number_format(($curStep - 1) / 3, 6, '.', '') ?>;">
                                <li class="tl-step <?= $step1 ? 'done' : '' ?> <?= $curStep === 1 ? 'now' : '' ?>"<?= $curStep === 1 ? ' aria-current="step"' : '' ?>>
                                    <span class="tl-dot" aria-hidden="true"><i class="fa-solid fa-file-invoice"></i></span>
                                    <span class="tl-label">Placed</span>
                                    <span class="sr-only"><?= $curStep === 1 ? 'Current step' : 'Completed' ?></span>
                                    <?php if ($step1): ?><?= $formatTimelineTime($timelineStepTimes['pending'] ?? null) ?><?php endif; ?>
                                </li>
                                <li class="tl-step <?= $step2 ? 'done' : '' ?> <?= $curStep === 2 ? 'now' : '' ?>"<?= $curStep === 2 ? ' aria-current="step"' : '' ?>>
                                    <span class="tl-dot" aria-hidden="true"><i class="fa-solid fa-box-open"></i></span>
                                    <span class="tl-label">Processing</span>
                                    <span class="sr-only"><?= $step2 ? ($curStep === 2 ? 'Current step' : 'Completed') : 'Upcoming' ?></span>
                                    <?php if ($step2): ?><?= $formatTimelineTime($timelineStepTimes['processing'] ?? null) ?><?php endif; ?>
                                </li>
                                <li class="tl-step <?= $step3 ? 'done' : '' ?> <?= $curStep === 3 ? 'now' : '' ?>"<?= $curStep === 3 ? ' aria-current="step"' : '' ?>>
                                    <span class="tl-dot" aria-hidden="true"><i class="fa-solid fa-truck-fast"></i></span>
                                    <span class="tl-label">Shipped</span>
                                    <span class="sr-only"><?= $step3 ? ($curStep === 3 ? 'Current step' : 'Completed') : 'Upcoming' ?></span>
                                    <?php if ($step3): ?><?= $formatTimelineTime($timelineStepTimes['shipped'] ?? null) ?><?php endif; ?>
                                </li>
                                <li class="tl-step <?= $step4 ? 'done' : '' ?> <?= $curStep === 4 ? 'now' : '' ?>"<?= $curStep === 4 ? ' aria-current="step"' : '' ?>>
                                    <span class="tl-dot" aria-hidden="true"><i class="fa-solid fa-house-circle-check"></i></span>
                                    <span class="tl-label">Delivered</span>
                                    <span class="sr-only"><?= $step4 ? ($curStep === 4 ? 'Current step' : 'Completed') : 'Upcoming' ?></span>
                                    <?php if ($step4): ?><?= $formatTimelineTime($timelineStepTimes['delivered'] ?? null) ?><?php endif; ?>
                                </li>
                            </ol>
                        <?php else: ?>
                            <div class="alert alert-danger" role="status">
                                <i class="fa-solid fa-ban"></i>
                                <span>This order was cancelled.</span>
                            </div>
                        <?php endif; ?>

                        <div class="od-grid">

                            <div class="order-items-panel">
                                <h4 style="font-size:1rem; margin-bottom:.7rem;"><i class="fa-solid fa-boxes-packing" style="color: var(--glow-deep);"></i> Order items</h4>
                                <div class="subcard order-items-card" style="padding-top:.4rem; padding-bottom:.4rem;">
                                    <?php foreach ($items as $item): ?>
                                        <?php $itemReview = $isCustomer && $status === 'delivered' ? ($customerReviewsByOrderProduct[(int)$order['id'] . ':' . (int)$item['product_id']] ?? null) : null; ?>
                                        <div class="item-row">
                                            <div style="display:flex; align-items:center; gap:.8rem; min-width:0;">
                                                <div class="ir-icon">
                                                    <?php if (!empty($item['product_image'])): ?>
                                                        <img src="../<?= htmlspecialchars($item['product_image']) ?>" alt="" loading="lazy">
                                                    <?php else: ?>
                                                        <i class="fa-solid fa-box" aria-hidden="true"></i>
                                                    <?php endif; ?>
                                                </div>
                                                <div style="min-width:0;">
                                                    <div style="font-weight:600; font-size:.93rem;"><?= htmlspecialchars($item['product_name']) ?></div>
                                                    <div class="faint" style="font-size:.82rem;">Qty <?= $item['quantity'] ?> × ₱<?= number_format($item['price'], 2) ?></div>
                                                </div>
                                            </div>
                                            <?php if ($isCustomer && $status === 'delivered'): ?>
                                                <div class="order-review-prompt">
                                                    <?php if (!$itemReview): ?>
                                                        <a href="product.php?id=<?= (int)$item['product_id'] ?>&order_id=<?= (int)$order['id'] ?>#reviews" class="btn btn-secondary btn-sm">Write a review</a>
                                                    <?php elseif (!empty($itemReview['deleted_at'])): ?>
                                                        <span class="tag">Review removed</span>
                                                    <?php else: ?>
                                                        <span class="tag">Reviewed</span>
                                                        <a href="product.php?id=<?= (int)$item['product_id'] ?>&order_id=<?= (int)$order['id'] ?>#reviews" class="btn btn-ghost btn-sm">Edit</a>
                                                    <?php endif; ?>
                                                </div>
                                            <?php else: ?>
                                                <strong class="order-item-total">₱<?= number_format($item['subtotal'], 2) ?></strong>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <?php if ($isCustomer): ?>
                                    <div class="order-actions">
                                        <form method="POST" action="cart.php" data-confirm="Add the items from this order to your cart?">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="reorder_order">
                                            <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                                            <button type="submit" class="btn btn-primary order-buy-again">Buy again</button>
                                        </form>
                                        <button type="button" class="btn btn-secondary order-help" onclick="openContactPane()">Need help?</button>
                                        <?php if ($status === 'pending'): ?>
                                            <form method="POST" action="orders.php" data-confirm="Cancel this pending order? This action cannot be undone.">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="cancel_order">
                                                <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                                                <button type="submit" class="btn btn-danger order-cancel">Cancel order</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="subcard delivery-payment-card">
                                <div>
                                    <h4 style="font-size:1rem; margin-bottom:.8rem;"><i class="fa-solid fa-location-dot" style="color: var(--glow-deep);"></i> Delivery &amp; payment</h4>
                                    <div class="kv"><b>Recipient:</b> <?= htmlspecialchars($order['customer_name']) ?></div>
                                    <div class="kv"><b>Phone:</b> <?= htmlspecialchars($order['phone']) ?></div>
                                    <div class="kv delivery-address"><b>Address:</b> <?= htmlspecialchars($order['delivery_address']) ?></div>

                                    <?php
                                    $pMethodLower = strtolower($order['payment_method']);
                                    $isGcashOrder = strpos($pMethodLower, 'gcash') !== false || strpos($pMethodLower, 'wallet') !== false;
                                    $isCodOrder = strpos($pMethodLower, 'cod') !== false;
                                    $payStatus = $order['payment_status'] ?? 'unpaid';
                                    ?>
                                    <div class="kv"><b>Payment method:</b> <?= htmlspecialchars($order['payment_method']) ?></div>

                                    <?php [$paymentClass, $paymentLabel, $paymentIcon] = $paymentStatusMeta(strtolower((string)$payStatus)); ?>
                                    <div class="kv order-payment-status"><b>Payment status:</b> <span class="status-pill <?= $paymentClass ?>"><i class="fa-solid <?= $paymentIcon ?>" aria-hidden="true"></i> <?= htmlspecialchars($paymentLabel) ?></span></div>
                                    <?php if ($isCustomer && $status === 'shipped'): ?>
                                        <?php if (empty($order['customer_received_at'])): ?>
                                            <?php $receiveConfirmText = $isCodOrder
                                                ? 'Confirm that you have received this order and paid the COD amount to the delivery carrier? The store will verify your payment.'
                                                : 'Confirm that you have received this order?'; ?>
                                            <form method="POST" action="orders.php" style="margin:.75rem 0;" data-confirm="<?= htmlspecialchars($receiveConfirmText) ?>">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="confirm_received">
                                                <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                                                <button type="submit" class="btn btn-primary btn-block">
                                                    <i class="fa-solid fa-box-open"></i>
                                                    <?php if ($isCodOrder): ?>Received and Paid<?php else: ?>Confirm Received<?php endif; ?>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <div class="kv"><b>Received:</b> <?= htmlspecialchars(date('M d, Y g:i A', strtotime($order['customer_received_at']))) ?></div>
                                        <?php endif; ?>

                                        <?php if ($isCodOrder && !empty($order['customer_received_at'])): ?>
                                            <?php if ($payStatus === 'pending_verification'): ?>
                                                <div class="alert alert-info" role="status"><i class="fa-solid fa-clock"></i><span>COD payment reported; waiting for store approval.</span></div>
                                            <?php elseif ($payStatus !== 'paid'): ?>
                                                <form method="POST" action="orders.php" style="margin:.75rem 0;" data-confirm="Confirm that you paid the COD amount to the delivery carrier? The store will verify your report.">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="report_cod_paid">
                                                    <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                                                    <button type="submit" class="btn btn-secondary btn-block"><i class="fa-solid fa-money-bill-wave"></i> Report COD Paid</button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>

                                <div class="order-summary">
                                    <div class="order-summary-row"><span>Subtotal</span><strong>₱<?= number_format((float)($order['subtotal'] ?? 0), 2) ?></strong></div>
                                    <?php if ((float)($order['discount_amount'] ?? 0) > 0): ?>
                                        <div class="order-summary-row"><span>Discount</span><strong>−₱<?= number_format((float)$order['discount_amount'], 2) ?></strong></div>
                                    <?php endif; ?>
                                    <div class="order-summary-row"><span>Shipping</span><strong>₱<?= number_format((float)($order['shipping_cost'] ?? 0), 2) ?></strong></div>
                                    <div class="order-summary-row"><span>Other fees</span><strong>₱<?= number_format((float)($order['tax_amount'] ?? 0), 2) ?></strong></div>
                                    <div class="order-summary-row order-summary-total">
                                        <?php if ($isGcashOrder): ?>
                                            <span><?= $payStatus === 'paid' ? 'Total paid' : 'Amount due' ?></span>
                                        <?php elseif ($isCodOrder && strtolower($order['status']) !== 'delivered'): ?>
                                            <span><?= $payStatus === 'paid' ? 'Total paid' : ($payStatus === 'pending_verification' ? 'Payment awaiting approval' : 'Due on delivery') ?></span>
                                        <?php else: ?>
                                            <span>Total paid</span>
                                        <?php endif; ?>
                                        <strong>₱<?= number_format($order['total_amount'], 2) ?></strong>
                                    </div>
                                </div>
                                <?php if ($isCustomer): ?>
                                    <a href="receipt.php?order_number=<?= rawurlencode($order['order_number']) ?>" class="btn btn-secondary btn-block order-receipt">
                                        <i class="fa-solid fa-file-pdf" aria-hidden="true"></i> Download receipt
                                    </a>
                                <?php endif; ?>
                            </div>

                        </div>

                    </div>
                <?php endforeach; ?>
            </div>

        </div>

    <?php endif; ?>

</div>

<script>
function selectOrder(orderId) {
    document.querySelectorAll('.order-list-card').forEach(card => {
        const isSelected = card.dataset.orderId === String(orderId);
        card.classList.toggle('active', isSelected);
        card.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
    });
    document.querySelectorAll('.order-detail-pane').forEach(pane => pane.style.display = 'none');

    const selectedCard = document.getElementById('order-card-' + orderId);
    const selectedPane = document.getElementById('order-pane-' + orderId);

    if (selectedCard) selectedCard.classList.add('active');
    if (selectedPane) selectedPane.style.display = 'block';
}

document.querySelectorAll('.order-list-card').forEach(card => {
    card.addEventListener('click', () => selectOrder(card.dataset.orderId));
});

const ordersSearchInput = document.getElementById('order-search');
const ordersFilterEmpty = document.getElementById('ordersFilterEmpty');
const ordersStatusFilter = document.querySelector('.orders-status-filter');
if (ordersSearchInput && ordersSearchInput.form.dataset.customerSearch === 'true') {
    const filterOrdersByNumber = () => {
        const searchTerm = ordersSearchInput.value.trim().toLowerCase();
        const statusTerm = ordersStatusFilter ? ordersStatusFilter.value.toLowerCase() : '';
        const cards = Array.from(document.querySelectorAll('.order-list-card'));
        const visibleCards = cards.filter(card => {
            const matchesNumber = (card.dataset.orderNumber || '').toLowerCase().includes(searchTerm);
            const matchesStatus = statusTerm === '' || card.dataset.orderStatus === statusTerm;
            const matches = matchesNumber && matchesStatus;
            card.hidden = !matches;
            return matches;
        });

        if (ordersFilterEmpty) {
            ordersFilterEmpty.hidden = visibleCards.length > 0;
        }

        if (visibleCards.length === 0) {
            document.querySelectorAll('.order-detail-pane').forEach(pane => pane.style.display = 'none');
        } else {
            const selectedCard = visibleCards.find(card => card.getAttribute('aria-pressed') === 'true');
            selectOrder((selectedCard || visibleCards[0]).dataset.orderId);
        }
    };

    ordersSearchInput.addEventListener('input', filterOrdersByNumber);
    ordersSearchInput.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
    });
    filterOrdersByNumber();
    if (ordersStatusFilter) {
        ordersStatusFilter.addEventListener('change', () => {
            const initialStatus = ordersSearchInput.form.dataset.initialStatus;
            if (initialStatus !== '' && initialStatus !== ordersStatusFilter.value) {
                ordersSearchInput.form.requestSubmit();
            } else {
                filterOrdersByNumber();
            }
        });
    }
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
