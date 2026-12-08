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

function getOrderItems($orderId) {
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM order_items WHERE order_id = ?");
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

require_once __DIR__ . '/includes/header.php';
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
?>
<div class="container">

    <div class="page-head">
        <div>
            <h1>Track your orders</h1>
            <p>Pick an order to see its status and where your package is.</p>
        </div>

        <form method="GET" action="orders.php" class="toolbar" style="padding:0; flex: 1; max-width: 760px; min-width: 260px; flex-wrap: wrap;">
            <div class="field-search" style="flex:1; min-width:220px;">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="text" name="order_number" maxlength="50" pattern="[A-Za-z0-9\-]+" title="Letters, numbers and dashes only" value="<?= htmlspecialchars($searchOrderNum) ?>" placeholder="Order ID or number (e.g. ORD-...)" class="input" aria-label="Order ID or number">
            </div>
            <?php if ($isCustomer): ?>
                <select name="status" class="input" style="max-width:170px;" aria-label="Filter orders by status" onchange="this.form.requestSubmit()">
                    <option value="">All Status</option>
                    <option value="pending"<?= $statusFilter === 'pending' ? ' selected' : '' ?>>Placed</option>
                    <option value="processing"<?= $statusFilter === 'processing' ? ' selected' : '' ?>>Processing</option>
                    <option value="shipped"<?= $statusFilter === 'shipped' ? ' selected' : '' ?>>Shipped</option>
                    <option value="delivered"<?= $statusFilter === 'delivered' ? ' selected' : '' ?>>Delivered</option>
                    <option value="cancelled"<?= $statusFilter === 'cancelled' ? ' selected' : '' ?>>Cancelled</option>
                </select>
            <?php endif; ?>
            <button type="submit" class="btn btn-dark">Track</button>
            <?php if ($searched): ?>
                <a href="orders.php<?= $statusFilter !== '' ? '?status=' . rawurlencode($statusFilter) : '' ?>" class="btn btn-ghost" title="Clear search" aria-label="Clear search"><i class="fa-solid fa-xmark"></i></a>
            <?php endif; ?>
        </form>
    </div>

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
        <div class="card empty-state">
            <div class="es-icon"><i class="fa-solid fa-receipt"></i></div>
            <h3>No orders found</h3>
            <p><?= $statusFilter !== '' ? 'You have no orders with this status.' : (isset($_SESSION['user_id']) ? "You haven't placed any orders yet." : "Log in to see your orders, or enter an order number above to track a package.") ?></p>
            <?php if ($statusFilter !== ''): ?>
                <a href="orders.php" class="btn btn-secondary">Show all orders</a>
            <?php endif; ?>
            <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-store"></i> Browse the catalog</a>
        </div>
    <?php else: ?>

        <div class="order-layout">

            <div>
                <div class="label" style="margin-bottom:.6rem;">Your orders (<?= count($orders) ?>)</div>
                <div class="order-list">
                    <?php foreach ($orders as $order): ?>
                        <?php
                        $status = strtolower($order['status']);
                        $isSelected = ($order['id'] == $selectedOrderId);
                        [$stClass, $stLabel, $stIcon] = $statusMeta($status);
                        [$listPaymentClass, $listPaymentLabel, $listPaymentIcon] = $paymentStatusMeta(strtolower((string)($order['payment_status'] ?? 'unpaid')));
                        ?>
                        <div class="order-list-card <?= $isSelected ? 'active' : '' ?>" id="order-card-<?= $order['id'] ?>" onclick="selectOrder(<?= $order['id'] ?>)">
                            <div class="ol-row">
                                <span class="order-no"><?= htmlspecialchars($order['order_number']) ?></span>
                                <span class="status-pill <?= $stClass ?>"><?= $stLabel ?></span>
                            </div>
                            <div class="ol-row ol-meta">
                                <span><?= date('M d, Y', strtotime($order['created_at'])) ?></span>
                                <b>₱<?= number_format($order['total_amount'], 2) ?></b>
                            </div>
                            <div style="margin-top:.45rem;">
                                <span class="status-pill <?= $listPaymentClass ?>"><i class="fa-solid <?= $listPaymentIcon ?>"></i> Payment: <?= htmlspecialchars($listPaymentLabel) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div>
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
                    ?>

                    <div class="order-detail-pane card" id="order-pane-<?= $order['id'] ?>" style="display: <?= $isSelected ? 'block' : 'none' ?>;">

                        <div class="od-head">
                            <div>
                                <span class="faint" style="font-size:.8rem;font-weight:600;">Order</span>
                                <h3><?= htmlspecialchars($order['order_number']) ?></h3>
                                <div class="faint" style="font-size:.86rem;">
                                    Placed on <?= date('F j, Y \a\t g:i A', strtotime($order['created_at'])) ?>
                                </div>
                            </div>
                            <div style="text-align:right;">
                                <span class="faint" style="font-size:.8rem;font-weight:600; display:block; margin-bottom:.3rem;">Status</span>
                                <span class="status-pill lg <?= $stClass ?>">
                                    <i class="fa-solid <?= $stIcon ?> <?= $status === 'processing' ? 'fa-spin' : '' ?>"></i> <?= $stLabel ?>
                                </span>
                            </div>
                        </div>

                        <?php if (!$isCancelled): ?>
                            <div class="timeline" role="list" aria-label="Order progress">
                                <div class="tl-rail"></div>
                                <div class="tl-fill" style="width: <?= $curStep === 4 ? '75%' : ($curStep === 3 ? '50%' : ($curStep === 2 ? '25%' : '0%')) ?>;"></div>

                                <div class="tl-step <?= $step1 ? 'done' : '' ?> <?= $curStep === 1 ? 'now' : '' ?>" role="listitem">
                                    <div class="tl-dot"><i class="fa-solid fa-file-invoice"></i></div>
                                    <span>Placed</span>
                                </div>
                                <div class="tl-step <?= $step2 ? 'done' : '' ?> <?= $curStep === 2 ? 'now' : '' ?>" role="listitem">
                                    <div class="tl-dot"><i class="fa-solid fa-box-open"></i></div>
                                    <span>Processing</span>
                                </div>
                                <div class="tl-step <?= $step3 ? 'done' : '' ?> <?= $curStep === 3 ? 'now' : '' ?>" role="listitem">
                                    <div class="tl-dot"><i class="fa-solid fa-truck-fast"></i></div>
                                    <span>Shipped</span>
                                </div>
                                <div class="tl-step <?= $step4 ? 'done' : '' ?> <?= $curStep === 4 ? 'now' : '' ?>" role="listitem">
                                    <div class="tl-dot"><i class="fa-solid fa-house-circle-check"></i></div>
                                    <span>Delivered</span>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="alert alert-danger" role="status">
                                <i class="fa-solid fa-ban"></i>
                                <span>This order was cancelled.</span>
                            </div>
                        <?php endif; ?>

                        <div class="od-grid">

                            <div>
                                <h4 style="font-size:1rem; margin-bottom:.7rem;"><i class="fa-solid fa-boxes-packing" style="color: var(--glow-deep);"></i> Ordered items (<?= count($items) ?>)</h4>
                                <div class="subcard" style="padding-top:.4rem; padding-bottom:.4rem;">
                                    <?php foreach ($items as $item): ?>
                                        <div class="item-row">
                                            <div style="display:flex; align-items:center; gap:.8rem; min-width:0;">
                                                <div class="ir-icon"><i class="fa-solid fa-box"></i></div>
                                                <div style="min-width:0;">
                                                    <div style="font-weight:600; font-size:.93rem;"><?= htmlspecialchars($item['product_name']) ?></div>
                                                    <div class="faint" style="font-size:.82rem;">Qty <?= $item['quantity'] ?> × ₱<?= number_format($item['price'], 2) ?></div>
                                                </div>
                                            </div>
                                            <div style="font-weight:700; font-variant-numeric: tabular-nums;">₱<?= number_format($item['subtotal'], 2) ?></div>
                                        </div>
                                        <?php if ($isCustomer && $status === 'delivered'): ?>
                                            <?php $itemReview = $customerReviewsByOrderProduct[(int)$order['id'] . ':' . (int)$item['product_id']] ?? null; ?>
                                            <div class="order-review-prompt">
                                                <?php if (!$itemReview): ?>
                                                    <p>Your order has been delivered! Share your experience by reviewing this product.</p>
                                                    <a href="product.php?id=<?= (int)$item['product_id'] ?>&order_id=<?= (int)$order['id'] ?>#reviews" class="btn btn-secondary btn-sm">Write a Review</a>
                                                <?php elseif (!empty($itemReview['deleted_at'])): ?>
                                                    <span class="tag">Review removed by the store</span>
                                                <?php else: ?>
                                                    <span class="tag">Reviewed</span>
                                                    <a href="product.php?id=<?= (int)$item['product_id'] ?>&order_id=<?= (int)$order['id'] ?>#reviews" class="btn btn-ghost btn-sm">Edit Review</a>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div class="subcard" style="display:flex; flex-direction:column; justify-content:space-between;">
                                <div>
                                    <h4 style="font-size:1rem; margin-bottom:.8rem;"><i class="fa-solid fa-location-dot" style="color: var(--glow-deep);"></i> Delivery &amp; payment</h4>
                                    <div class="kv"><b>Recipient:</b> <?= htmlspecialchars($order['customer_name']) ?></div>
                                    <div class="kv"><b>Phone:</b> <?= htmlspecialchars($order['phone']) ?></div>
                                    <div class="kv" style="margin-bottom:1rem;"><b>Address:</b> <?= htmlspecialchars($order['delivery_address']) ?></div>

                                    <?php
                                    $pMethodLower = strtolower($order['payment_method']);
                                    $isGcashOrder = strpos($pMethodLower, 'gcash') !== false || strpos($pMethodLower, 'wallet') !== false;
                                    $isCodOrder = strpos($pMethodLower, 'cod') !== false;
                                    $payStatus = $order['payment_status'] ?? 'unpaid';
                                    ?>
                                    <div class="kv"><b>Payment method:</b> <?= htmlspecialchars($order['payment_method']) ?></div>

                                    <?php [$paymentClass, $paymentLabel, $paymentIcon] = $paymentStatusMeta(strtolower((string)$payStatus)); ?>
                                    <div class="kv"><b>Payment status:</b> <span class="status-pill <?= $paymentClass ?>"><i class="fa-solid <?= $paymentIcon ?>"></i> <?= htmlspecialchars($paymentLabel) ?></span></div>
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
                                                    <?php if ($isCodOrder): ?><i class="fa-solid fa-money-bill-wave"></i> Received and Paid<?php else: ?>Confirm Received<?php endif; ?>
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

                                <div style="border-top: 1px dashed var(--line-strong); padding-top: .9rem; margin-top: .5rem;">
                                    <div style="display:flex; justify-content:space-between; align-items:baseline; font-weight:700;">
                                        <?php if ($isGcashOrder): ?>
                                            <span><?= $payStatus === 'paid' ? 'Total paid' : 'Amount (pending)' ?></span>
                                        <?php elseif ($isCodOrder && strtolower($order['status']) !== 'delivered'): ?>
                                            <span><?= $payStatus === 'paid' ? 'Total paid' : ($payStatus === 'pending_verification' ? 'Payment awaiting approval' : 'Due on delivery') ?></span>
                                        <?php else: ?>
                                            <span>Total paid</span>
                                        <?php endif; ?>
                                        <span class="price" style="font-size:1.35rem;">₱<?= number_format($order['total_amount'], 2) ?></span>
                                    </div>
                                </div>
                                <?php if ($isCustomer): ?>
                                    <a href="receipt.php?order_number=<?= rawurlencode($order['order_number']) ?>"
                                    class="btn btn-secondary btn-block"
                                    style="margin-top: 1rem;">
                                    <i class="fa-solid fa-file-pdf"></i>
                                        Download Receipt
                                    </a>
                                    <?php if ($status === 'pending'): ?>
                                        <form method="POST" action="orders.php" style="margin-top:.65rem;" data-confirm="Cancel this pending order? This action cannot be undone.">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="cancel_order">
                                            <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-block"><i class="fa-solid fa-ban"></i> Cancel Order</button>
                                        </form>
                                    <?php endif; ?>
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
    document.querySelectorAll('.order-list-card').forEach(card => card.classList.remove('active'));
    document.querySelectorAll('.order-detail-pane').forEach(pane => pane.style.display = 'none');

    const selectedCard = document.getElementById('order-card-' + orderId);
    const selectedPane = document.getElementById('order-pane-' + orderId);

    if (selectedCard) selectedCard.classList.add('active');
    if (selectedPane) selectedPane.style.display = 'block';
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
