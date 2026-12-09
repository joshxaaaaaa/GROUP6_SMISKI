<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

requireAdminAccess();

$db = getDB();
$message = getFlash('success');
$error = getFlash('error');

$orderStatusTransitions = [
    'pending' => ['processing', 'cancelled'],
    'processing' => ['shipped', 'cancelled'],
    'shipped' => ['delivered', 'cancelled'],
    'delivered' => [],
    'cancelled' => [],
];
$validOrderStatuses = array_keys($orderStatusTransitions);
$lockedOrderStatuses = ['delivered', 'cancelled'];

function orderStatusChangeError($fromStatus, $toStatus, array $validStatuses, array $lockedStatuses, array $transitions) {
    if (!in_array($toStatus, $validStatuses, true)) {
        return 'Invalid order status selected.';
    }
    if ($fromStatus === $toStatus) {
        return '';
    }
    if (in_array($fromStatus, $lockedStatuses, true)) {
        if ($fromStatus === 'delivered') {
            return 'This order has already been Delivered. Its status can no longer be changed.';
        }
        return 'This order has already been Cancelled. Its status can no longer be changed.';
    }
    if (!in_array($toStatus, $transitions[$fromStatus] ?? [], true)) {
        return 'Invalid order status transition. Orders may only move forward one step or be cancelled.';
    }
    return '';
}

function orderPaymentApprovalError($fromStatus, $toStatus, array $order) {
    $paymentMethod = strtolower((string)($order['payment_method'] ?? ''));
    $paymentStatus = strtolower((string)($order['payment_status'] ?? ''));
    $isCashOnDelivery = strpos($paymentMethod, 'cod') !== false;

    if ($fromStatus === 'pending' && $toStatus === 'processing' && !$isCashOnDelivery && $paymentStatus !== 'paid') {
        return 'Payment must be approved before this order can be moved to Processing.';
    }

    return '';
}

function orderDeliveryConfirmationError(array $order) {
    if (empty($order['customer_received_at'])) {
        return 'The customer must confirm receipt before this order can be marked Delivered.';
    }
    if (strtolower((string)($order['payment_status'] ?? '')) !== 'paid') {
        return 'Payment must be approved before this order can be marked Delivered.';
    }
    return '';
}

function restoreOrderStock(PDO $db, $orderId) {
    $items = $db->prepare("SELECT product_id, COALESCE(stock_deducted_quantity, quantity) AS quantity FROM order_items WHERE order_id = ?");
    $items->execute([$orderId]);
    $stockStmt = $db->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
    foreach ($items->fetchAll() as $it) {
        $stockStmt->execute([$it['quantity'], $it['product_id']]);
    }
}

try {
    $db->exec("ALTER TABLE orders ADD COLUMN payment_receipt VARCHAR(255) NULL AFTER payment_method");
    $db->exec("ALTER TABLE orders ADD COLUMN payment_status VARCHAR(50) DEFAULT 'unpaid' AFTER payment_receipt");
} catch (Exception $e) {
    
}

if (isset($_GET['ajax_details'])) {
    $rawOrderId = $_GET['ajax_details'];
    if (!is_string($rawOrderId) || !ctype_digit($rawOrderId) || (int)$rawOrderId < 1) {
        jsonResponse(400, ['success' => false, 'message' => MSG_INVALID_OPERATION]);
    }
    $orderId = (int)$rawOrderId;
    $oStmt = $db->prepare("SELECT * FROM orders WHERE id = ?");
    $oStmt->execute([$orderId]);
    $order = $oStmt->fetch();
    if (!$order) {
        jsonResponse(404, ['success' => false, 'message' => 'This order no longer exists.']);
    }
    header('Content-Type: text/html; charset=UTF-8');

    if ($order) {
        $iStmt = $db->prepare("SELECT * FROM order_items WHERE order_id = ?");
        $iStmt->execute([$orderId]);
        $items = $iStmt->fetchAll();

        echo "<div style='display:flex; flex-direction:column; gap:0.5rem; margin-bottom:1rem; color: #1f2937;'>";
        echo "<div><strong style='color:#064e3b;'>Order #:</strong> " . htmlspecialchars($order['order_number']) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Customer Name:</strong> " . htmlspecialchars($order['customer_name']) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Phone:</strong> " . htmlspecialchars($order['phone']) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Delivery Address:</strong> " . htmlspecialchars($order['delivery_address']) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Payment Method:</strong> " . htmlspecialchars($order['payment_method']) . " (" . ucfirst($order['payment_status'] ?? 'unpaid') . ")</div>";
        if (!empty($order['customer_received_at'])) {
            echo "<div><strong style='color:#064e3b;'>Customer confirmed receipt:</strong> " . htmlspecialchars(date('M d, Y g:i A', strtotime($order['customer_received_at']))) . "</div>";
        }
        if (!empty($order['payment_receipt'])) {
            echo "<div><strong style='color:#064e3b;'>GCash Receipt:</strong> <a href='view-receipt.php?order_id=" . (int)$order['id'] . "' target='_blank' rel='noopener noreferrer' style='color:#15803d; font-weight:600;'>View Full Image</a></div>";
        }
        echo "<div><strong style='color:#064e3b;'>Discount:</strong> " . htmlspecialchars($order['discount_type'] ?? 'None') . " (-₱" . number_format($order['discount_amount'], 2) . ")</div>";
        echo "<div><strong style='color:#064e3b;'>Shipping Fee:</strong> ₱" . number_format($order['shipping_cost'], 2) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Tax Amount:</strong> ₱" . number_format($order['tax_amount'], 2) . "</div>";
        echo "<div style='font-size:1.1rem; font-weight:700; color:#15803d; margin-top:0.3rem;'><strong>Grand Total:</strong> ₱" . number_format($order['total_amount'], 2) . "</div>";
        echo "</div>";

        echo "<h4 style='font-weight:700; margin-bottom:0.5rem; color:#064e3b;'>Ordered Items:</h4>";
        echo "<table class='custom-table'>";
        echo "<thead><tr><th style='padding:0.4rem;'>Item</th><th style='padding:0.4rem; text-align:center;'>Qty</th><th style='padding:0.4rem; text-align:right;'>Price</th><th style='padding:0.4rem; text-align:right;'>Subtotal</th></tr></thead><tbody>";
        foreach ($items as $it) {
            echo "<tr>";
            echo "<td style='padding:0.4rem; color: #1f2937;'>" . htmlspecialchars($it['product_name']) . "</td>";
            echo "<td style='padding:0.4rem; text-align:center;'>" . (int)$it['quantity'] . "</td>";
            echo "<td style='padding:0.4rem; text-align:right;'>₱" . number_format($it['price'], 2) . "</td>";
            echo "<td style='padding:0.4rem; text-align:right; font-weight:700; color:#15803d;'>₱" . number_format($it['subtotal'], 2) . "</td>";
            echo "</tr>";
        }
        echo "</tbody></table>";
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $action = $v->choice('action', ['approve_payment', 'reject_payment', 'update_status', 'delete'], ['message' => MSG_INVALID_OPERATION]);
    $id = $v->id('id');
    if ($action === null || $id === null) {
        abortRequest(400, MSG_INVALID_OPERATION, 'orders.php');
    }

    if ($action === 'approve_payment') {
        if ($id > 0) {
            try {
                $db->beginTransaction();
                $cur = $db->prepare("SELECT status, payment_method, payment_status, customer_received_at FROM orders WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $orderRow = $cur->fetch();
                $prevStatus = $orderRow ? $orderRow['status'] : false;
                $paymentMethod = strtolower((string)($orderRow['payment_method'] ?? ''));
                $isWalletPayment = $orderRow && preg_match('/gcash|wallet/i', $paymentMethod);
                $isCodPayment = $orderRow && strpos($paymentMethod, 'cod') !== false;
                $paymentAwaitingVerification = $orderRow && ($orderRow['payment_status'] ?? '') === 'pending_verification';

                if ($prevStatus === false) {
                    $db->rollBack();
                    $error = 'This order no longer exists.';
                } elseif (!$isWalletPayment && !$isCodPayment) {
                    $db->rollBack();
                    $error = MSG_INVALID_OPERATION . ' This payment method does not use manual verification.';
                } elseif (($orderRow['payment_status'] ?? '') === 'paid') {
                    $db->rollBack();
                    $error = 'This payment has already been approved.';
                } elseif (!$paymentAwaitingVerification) {
                    $db->rollBack();
                    $error = 'This payment is not awaiting verification.';
                } elseif ($isCodPayment && ($prevStatus !== 'shipped' || empty($orderRow['customer_received_at']))) {
                    $db->rollBack();
                    $error = 'The customer must confirm receipt before a COD payment report can be approved.';
                } elseif (in_array($prevStatus, $lockedOrderStatuses, true)) {
                    $db->rollBack();
                    $error = 'Payment cannot be approved because this order is already ' . ucfirst($prevStatus) . '.';
                } else {
                    $newStatus = (!$isCodPayment && $prevStatus === 'pending') ? 'processing' : $prevStatus;
                    $stmt = $db->prepare("UPDATE orders SET payment_status = 'paid', status = ? WHERE id = ?");
                    $stmt->execute([$newStatus, $id]);
                    $db->commit();
                    logActivity($_SESSION['user_id'], 'PAYMENT_APPROVED', "Approved payment for Order ID $id");
                    $message = ($isCodPayment ? 'COD payment' : 'Payment') . ' approved. Order status is ' . ucfirst($newStatus) . '.';
                }
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $error = 'Payment not approved. ' . safeErrorMessage($e, 'Payment approval failed');
            }
        }
    }

    if ($action === 'reject_payment') {
        if ($id > 0) {
            try {
                $db->beginTransaction();
                $cur = $db->prepare("SELECT status, payment_method FROM orders WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $orderRow = $cur->fetch(PDO::FETCH_ASSOC);
                $prevStatus = $orderRow ? $orderRow['status'] : false;
                $isCodPaymentReport = $orderRow
                    && strpos(strtolower((string)$orderRow['payment_method']), 'cod') !== false;

                if ($prevStatus === false) {
                    $db->rollBack();
                    $error = 'This order no longer exists.';
                } elseif ($prevStatus === 'delivered') {
                    $db->rollBack();
                    $error = 'Payment cannot be rejected because this order has already been Delivered.';
                } elseif ($isCodPaymentReport) {
                    $stmt = $db->prepare("UPDATE orders SET payment_status = 'rejected' WHERE id = ? AND payment_status = 'pending_verification'");
                    $stmt->execute([$id]);
                    if ($stmt->rowCount() !== 1) {
                        $db->rollBack();
                        $error = 'This COD payment is no longer awaiting verification.';
                    } else {
                        $db->commit();
                        logActivity($_SESSION['user_id'], 'PAYMENT_REJECTED', "Rejected customer-reported COD payment for Order ID $id.");
                        $message = 'COD payment report rejected. The customer may submit a new report.';
                    }
                } else {
                    if ($prevStatus !== 'cancelled') {
                        restoreOrderStock($db, $id);
                    }
                    $stmt = $db->prepare("UPDATE orders SET payment_status = 'rejected', status = 'cancelled' WHERE id = ?");
                    $stmt->execute([$id]);
                    $db->commit();
                    logActivity($_SESSION['user_id'], 'PAYMENT_REJECTED', "Rejected payment for Order ID $id and cancelled order.");
                    $message = 'GCash payment rejected. Order has been cancelled and stock restored.';
                }
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $error = 'Payment not rejected. ' . safeErrorMessage($e, 'Payment rejection failed');
            }
        }
    }

    if ($action === 'update_status') {
        $status = is_string($_POST['status'] ?? null) ? strtolower(trim($_POST['status'])) : '';

        if ($id > 0) {
            try {
                $db->beginTransaction();
                $cur = $db->prepare("SELECT status, payment_method, payment_status, customer_received_at FROM orders WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $orderRow = $cur->fetch(PDO::FETCH_ASSOC);
                $prevStatus = $orderRow ? $orderRow['status'] : false;

                $changeError = ($prevStatus === false)
                    ? 'This order no longer exists.'
                    : orderStatusChangeError($prevStatus, $status, $validOrderStatuses, $lockedOrderStatuses, $orderStatusTransitions);
                if ($changeError === '' && $orderRow) {
                    $changeError = orderPaymentApprovalError($prevStatus, $status, $orderRow);
                }
                if ($changeError === '' && $status === 'cancelled' && $orderRow && !empty($orderRow['customer_received_at'])) {
                    $changeError = 'This order cannot be cancelled after the customer confirms receipt.';
                }
                if ($changeError === '' && $status === 'delivered' && $orderRow) {
                    $changeError = orderDeliveryConfirmationError($orderRow);
                }

                if ($changeError !== '') {
                    $db->rollBack();
                    $error = $changeError;
                } elseif ($prevStatus === $status) {
                    $db->rollBack();
                    $message = 'No changes made. The order is already ' . ucfirst($status) . '.';
                } else {
                    if ($status === 'cancelled') {
                        restoreOrderStock($db, $id);
                    }

                    $stmt = $db->prepare("UPDATE orders SET status = ? WHERE id = ?");
                    $stmt->execute([$status, $id]);

                    $db->commit();
                    logActivity($_SESSION['user_id'], 'ORDER_STATUS_UPDATED', "Updated order ID $id status from $prevStatus to: $status");
                    $message = 'Order status updated successfully!';
                }
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $error = 'Order status not updated. ' . safeErrorMessage($e, 'Order status update failed');
            }
        }
    }

    if ($action === 'delete') {
        if ($id > 0) {
            try {
                $db->beginTransaction();
                $cur = $db->prepare("SELECT status FROM orders WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $prevStatus = $cur->fetchColumn();

                if ($prevStatus === false) {
                    $db->rollBack();
                    $error = 'This order no longer exists.';
                } elseif ($prevStatus === 'delivered') {
                    $db->rollBack();
                    $error = 'Delivered orders cannot be deleted. They are kept as a record of completed sales.';
                } else {
                    if ($prevStatus !== 'cancelled') {
                        restoreOrderStock($db, $id);
                    }

                    $stmt = $db->prepare("DELETE FROM orders WHERE id = ?");
                    $stmt->execute([$id]);
                    $db->commit();
                    logActivity($_SESSION['user_id'], 'ORDER_DELETED', "Deleted order ID $id");
                    $message = 'Order deleted successfully!';
                }
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $error = 'Order not deleted. ' . safeErrorMessage($e, 'Order delete failed');
            }
        }
    }

    if ($message !== '') setFlash('success', $message);
    if ($error !== '') setFlash('error', $error);
    redirectTo('orders.php');
}

$filterQ = isset($_GET['q']) && is_string($_GET['q']) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $_GET['q'])) : '';
if (mb_strlen($filterQ, 'UTF-8') > 100) {
    $filterQ = mb_substr($filterQ, 0, 100, 'UTF-8');
}
$orderStatusOptions = ['pending' => 'Pending', 'processing' => 'Processing', 'shipped' => 'Shipped', 'delivered' => 'Delivered', 'cancelled' => 'Cancelled'];
$orderPaymentOptions = ['paid' => 'Paid / approved', 'pending_verification' => 'Verification pending', 'rejected' => 'Rejected', 'unpaid' => 'Unpaid'];
$filterStatus = isset($_GET['status']) && is_string($_GET['status']) && isset($orderStatusOptions[$_GET['status']]) ? $_GET['status'] : '';
$filterPayment = isset($_GET['payment']) && is_string($_GET['payment']) && isset($orderPaymentOptions[$_GET['payment']]) ? $_GET['payment'] : '';
$orderSortOptions = [
    'oldest' => 'Date: oldest first',
    'status' => 'Status (Pending to Cancelled)',
    'customer' => 'Customer name: A to Z',
    'customer_desc' => 'Customer name: Z to A',
    'payment' => 'Payment method',
    'total_desc' => 'Total: highest first',
    'total_asc' => 'Total: lowest first',
];
$orderSortSql = [
    'newest' => 'o.created_at DESC, o.id DESC',
    'oldest' => 'o.created_at ASC, o.id ASC',
    'status' => "FIELD(o.status, 'pending', 'processing', 'shipped', 'delivered', 'cancelled'), o.created_at DESC, o.id DESC",
    'customer' => 'o.customer_name ASC, o.created_at DESC, o.id DESC',
    'customer_desc' => 'o.customer_name DESC, o.created_at DESC, o.id DESC',
    'payment' => 'o.payment_method ASC, o.created_at DESC, o.id DESC',
    'total_desc' => 'o.total_amount DESC, o.id DESC',
    'total_asc' => 'o.total_amount ASC, o.id DESC',
];
$filterSort = isset($_GET['order_by']) && is_string($_GET['order_by']) && isset($orderSortOptions[$_GET['order_by']]) ? $_GET['order_by'] : '';
$filtersActive = $filterQ !== '' || $filterStatus !== '' || $filterPayment !== '' || $filterSort !== '';
$orderWhere = [];
$orderParams = [];
if ($filterQ !== '') {
    $like = '%' . addcslashes($filterQ, '%_\\') . '%';
    $orderWhere[] = "(o.order_number LIKE ? OR o.customer_name LIKE ? OR u.email LIKE ? OR o.phone LIKE ?)";
    array_push($orderParams, $like, $like, $like, $like);
}
if ($filterStatus !== '') {
    $orderWhere[] = "o.status = ?";
    $orderParams[] = $filterStatus;
}
if ($filterPayment === 'unpaid') {
    $orderWhere[] = "(o.payment_status IS NULL OR o.payment_status NOT IN ('paid', 'pending_verification', 'rejected'))";
} elseif ($filterPayment !== '') {
    $orderWhere[] = "o.payment_status = ?";
    $orderParams[] = $filterPayment;
}
$ordersStmt = $db->prepare("
    SELECT o.*, u.email AS customer_email
    FROM orders o
    LEFT JOIN users u ON o.customer_id = u.id
    " . ($orderWhere ? 'WHERE ' . implode(' AND ', $orderWhere) : '') . "
    ORDER BY " . $orderSortSql[$filterSort !== '' ? $filterSort : 'newest'] . "
");
$ordersStmt->execute($orderParams);
$orders = $ordersStmt->fetchAll();
$newSince = adminTakeNewSince((int)$_SESSION['user_id'], ['orders']);
$statusRank = array_flip(array_keys($orderStatusOptions));

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/filter-bar.php';
?>
<?php
    $orderPill = function ($status) {
        switch ($status) {
            case 'delivered':  return 'st-delivered';
            case 'shipped':    return 'st-shipped';
            case 'cancelled':  return 'st-cancelled';
            case 'processing': return 'st-processing';
            default:           return 'st-pending';
        }
    };
?>
<div class="a-head">
    <div>
        <h1>Orders &amp; payment verification</h1>
        <p>Review orders, verify submitted payments, and update delivery status.</p>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success" role="status"><i class="fa-solid fa-circle-check"></i> <span><?= htmlspecialchars($message) ?></span></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger" role="alert"><i class="fa-solid fa-circle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span></div>
<?php endif; ?>

<form method="get" action="orders.php" class="filter-bar" role="search" aria-label="Filter orders">
    <?= adminFilterSearch('orderSearch', 'q', $filterQ, 'Order #, customer or email') ?>
    <?= adminFilterSelect('orderStatus', 'status', 'Status', $orderStatusOptions, $filterStatus, 'All statuses') ?>
    <?= adminFilterSelect('orderPayment', 'payment', 'Payment', $orderPaymentOptions, $filterPayment, 'All payments') ?>
    <?= adminFilterSelect('orderSort', 'order_by', 'Sort by', $orderSortOptions, $filterSort, 'Date: newest first', true) ?>
    <?= adminFilterActions('orders.php', $filtersActive) ?>
</form>

<div class="admin-filter-results" data-admin-filter-results>
<div class="a-card flush">
    <div class="a-card-bar" data-admin-result-count><?= count($orders) ?> order<?= count($orders) === 1 ? '' : 's' ?> found</div>
    <div id="ordersTableScrollTop" class="a-table-scroll-top" role="region" aria-label="Scroll orders table horizontally" tabindex="0">
        <div id="ordersTableScrollTopContent"></div>
    </div>
    <div id="ordersTableWrap" class="a-table-wrap">
        <table class="a-table custom-table">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Customer</th>
                    <th>Payment</th>
                    <th class="num">Total</th>
                    <th>Delivery</th>
                    <th>Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($orders)): ?>
                    <tr><td colspan="7" class="empty-row"><?= $filtersActive ? 'No orders match your filters.' : 'No orders found.' ?></td></tr>
                <?php else: ?>
                    <?php foreach ($orders as $index => $o): ?>
                        <?php
                        $paymentMethodLower = strtolower($o['payment_method']);
                        $isGcash = strpos($paymentMethodLower, 'gcash') !== false || strpos($paymentMethodLower, 'wallet') !== false;
                        $isCod = strpos($paymentMethodLower, 'cod') !== false;
                        $paymentNeedsVerification = ($o['payment_status'] ?? '') === 'pending_verification';
                        ?>
                        <tr>
                            <td class="mono cell-line" data-sort="<?= htmlspecialchars($o['order_number']) ?>"><span class="cell-new"><?php if ((int)$o['id'] > $newSince['orders']): ?><?= newItemDot('New order') ?><?php endif; ?><?= htmlspecialchars($o['order_number']) ?></span></td>
                            <td>
                                <span class="cell-strong"><?= htmlspecialchars($o['customer_name']) ?></span>
                                <span class="sub"><?= htmlspecialchars($o['customer_email'] ?? '') ?></span>
                            </td>
                            <td>
                                <span class="cell-strong" style="display:block; margin-bottom:.25rem;"><?= htmlspecialchars($o['payment_method']) ?></span>
                                <?php if ($o['payment_status'] === 'paid'): ?>
                                    <span class="status-pill pill-ok"><i class="fa-solid fa-circle-check"></i> Paid / approved</span>
                                <?php elseif ($o['payment_status'] === 'pending_verification'): ?>
                                    <span class="status-pill pill-warn"><i class="fa-solid fa-clock"></i> <?= $isCod ? 'Customer reported paid' : 'Verification pending' ?></span>
                                <?php elseif ($o['payment_status'] === 'rejected'): ?>
                                    <span class="status-pill pill-bad"><i class="fa-solid fa-ban"></i> Payment rejected</span>
                                <?php else: ?>
                                    <span class="status-pill pill-mute"><i class="fa-solid fa-hand-holding-dollar"></i> COD (unpaid)</span>
                                <?php endif; ?>
                            </td>
                            <td class="num cell-strong" data-sort="<?= htmlspecialchars((string)(float)$o['total_amount']) ?>">₱<?= number_format($o['total_amount'], 2) ?></td>
                            <td data-sort="<?= (int)($statusRank[$o['status']] ?? 9) ?>">
                                <?php $customerReceived = !empty($o['customer_received_at']); ?>
                                <span class="status-pill <?= $customerReceived ? 'st-delivered' : $orderPill($o['status']) ?>">
                                    <?php if ($customerReceived): ?><i class="fa-solid fa-box-open" aria-hidden="true"></i> Delivered &middot; Received<?php else: ?><?= ucfirst($o['status']) ?><?php endif; ?>
                                </span>
                            </td>
                            <td class="muted cell-line" data-sort="<?= htmlspecialchars(date('Y-m-d H:i:s', strtotime($o['created_at']))) ?>"><?= date('M d, Y', strtotime($o['created_at'])) ?><span class="cell-sub"><?= date('h:i A', strtotime($o['created_at'])) ?></span></td>
                            <td>
                                <div class="row-actions">
                                    <button onclick="viewOrderDetails(<?= $o['id'] ?>)" class="btn btn-secondary btn-sm" data-row-primary title="View Details">
                                        <i class="fa-solid fa-eye"></i> Details
                                    </button>
                                    <?php if ($isGcash && !empty($o['payment_receipt']) && $paymentNeedsVerification): ?>
                                    <button type="button" class="btn btn-secondary btn-sm" onclick='openReceiptModal(<?= jsonAttr($o) ?>)'>
                                    <img src="view-receipt.php?order_id=<?= (int)$o['id'] ?>" alt="" style="width:26px;height:26px;object-fit:cover;border-radius:6px;border:1px solid var(--line);">
                                    View receipt
                                    </button>
                                <?php elseif (($isGcash || $isCod) && $paymentNeedsVerification): ?>
                                    <button type="button" class="btn btn-secondary btn-sm" onclick='openReceiptModal(<?= jsonAttr($o) ?>)'>
                                    <i class="fa-solid fa-receipt"></i> <?= $isCod ? 'Verify COD payment' : 'Verify payment' ?>
                                    </button>
                                <?php endif; ?>
                                    <button onclick='openStatusModal(<?= jsonAttr($o) ?>)' title="Update Status" class="btn btn-secondary btn-sm">
                                        <i class="fa-solid fa-arrows-rotate"></i> Update status
                                    </button>
                                    <?php if ($o['status'] === 'delivered'): ?>
                                        <button type="button" class="btn btn-danger btn-sm" disabled title="Delivered orders can't be deleted" aria-label="Delete not available: order is delivered">
                                            <i class="fa-solid fa-lock"></i> Delete (locked)
                                        </button>
                                    <?php else: ?>
                                    <form method="POST" data-confirm="Are you sure you want to delete this order record?">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $o['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" title="Delete Order" aria-label="Delete order">
                                            <i class="fa-solid fa-trash"></i> Delete order
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
</div>

<div id="receiptModal" class="modal-overlay" style="display: none;">
    <div class="modal-card wide">
        <button onclick="closeReceiptModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3><i class="fa-solid fa-receipt" style="color: var(--glow-deep);"></i> <span id="payment_verify_title">Verify payment</span></h3>
        <p class="muted" style="margin: -.5rem 0 1rem;">
            Order #: <strong id="receipt_order_num"></strong> &nbsp;|&nbsp; Total: <strong id="receipt_total_amount"></strong>
        </p>

        <div style="padding: 1rem; border-radius: var(--r-md); background: var(--surface-alt); border: 1px solid var(--line);">
            <img id="receipt_image_preview" src="" alt="GCash Receipt Screenshot" class="preview-img" style="display:none;">
            <div id="no_receipt_notice" class="faint" style="display:none; text-align:center; padding: 1.5rem 0;">
                <i class="fa-solid fa-file-image" style="font-size:1.8rem; display:block; margin-bottom:.4rem;"></i>
                <span id="no_receipt_notice_text">No receipt screenshot was uploaded by the customer.</span>
            </div>
        </div>

        <div id="receipt_locked_notice" class="lock-note"></div>

        <div class="modal-actions">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="approve_payment">
                <input type="hidden" name="id" id="receipt_approve_id">
                <button type="submit" id="receipt_approve_btn" class="btn btn-primary btn-lg">
                    <i class="fa-solid fa-circle-check"></i> Approve payment
                </button>
            </form>
            <form method="POST" data-confirm="Are you sure you want to reject this payment report?">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reject_payment">
                <input type="hidden" name="id" id="receipt_reject_id">
                <button type="submit" id="receipt_reject_btn" class="btn btn-danger btn-lg">
                <i class="fa-solid fa-ban"></i> Reject payment
                </button>
            </form>
        </div>
    </div>
</div>

<div id="statusModal" class="modal-overlay" style="display: none;">
    <div class="modal-card">
        <button onclick="closeStatusModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Update order status</h3>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_status">
            <input type="hidden" name="id" id="status_order_id">
            <div style="margin-bottom: 1rem;">
                <strong>Order number:</strong> <span id="status_order_num" class="mono"></span>
            </div>
            <div class="field">
                <label for="status_select">Select new status</label>
                <select name="status" id="status_select" class="select">
                    <option value="pending">Pending</option>
                    <option value="processing">Processing</option>
                    <option value="shipped">Shipped (Out for Delivery)</option>
                    <option value="delivered">Delivered (Completed)</option>
                    <option value="cancelled">Cancelled (Finalized / Rejected)</option>
                </select>
                <p class="hint">
                    Statuses can only move forward one step; payment must be approved before a non-COD order can move to <strong>Processing</strong>. An order can be marked Delivered only after the customer confirms receipt and payment is approved. Orders may be cancelled before customer receipt; cancelling restores reserved inventory stock. Delivered and Cancelled orders are final.
                </p>
                <div id="status_locked_notice" class="lock-note"></div>
            </div>
            <button type="submit" id="status_submit_btn" class="btn btn-primary btn-block btn-lg">
                <i class="fa-solid fa-check"></i> Save status change
            </button>
        </form>
    </div>
</div>

<div id="viewModal" class="modal-overlay" style="display: none;">
    <div class="modal-card wide">
        <button onclick="closeViewModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Order details</h3>
        <div id="orderDetailsContent">
            Loading order details...
        </div>
    </div>
</div>

<script>
const orderStatusTransitions = <?= json_encode($orderStatusTransitions) ?>;

function openReceiptModal(o) {
    document.getElementById('receipt_approve_id').value = o.id;
    document.getElementById('receipt_reject_id').value = o.id;
    document.getElementById('receipt_order_num').innerText = o.order_number;
    document.getElementById('receipt_total_amount').innerText = '₱' + parseFloat(o.total_amount).toFixed(2);
    
    const img = document.getElementById('receipt_image_preview');
    const notice = document.getElementById('no_receipt_notice');
    const isCod = (o.payment_method || '').toLowerCase().indexOf('cod') !== -1;
    document.getElementById('payment_verify_title').textContent = isCod ? 'Verify COD payment' : 'GCash payment receipt';

    if (!isCod && o.payment_receipt && o.payment_receipt.trim() !== '') {
        img.src = 'view-receipt.php?order_id=' + encodeURIComponent(o.id);
        img.style.display = 'block';
        if (notice) notice.style.display = 'none';
    } else {
        img.style.display = 'none';
        if (notice) {
            notice.style.display = 'block';
            document.getElementById('no_receipt_notice_text').textContent = isCod
                ? 'The customer confirmed receiving the order and reported paying COD. Verify the cash payment before approval.'
                : 'No receipt screenshot was uploaded by the customer.';
        }
    }

    const status = (o.status || '').toLowerCase();
    const approveBtn = document.getElementById('receipt_approve_btn');
    const rejectBtn = document.getElementById('receipt_reject_btn');
    const lockNotice = document.getElementById('receipt_locked_notice');
    const approveLocked = (status === 'delivered' || status === 'cancelled');
    const rejectLocked = (status === 'delivered');
    setButtonLocked(approveBtn, approveLocked);
    setButtonLocked(rejectBtn, rejectLocked);
    if (approveLocked) {
        lockNotice.innerHTML = '<i class="fa-solid fa-lock"></i> This order is already ' + status.charAt(0).toUpperCase() + status.slice(1) + '. Payment actions are no longer available.';
        lockNotice.style.display = 'block';
    } else {
        lockNotice.style.display = 'none';
    }
    document.getElementById('receiptModal').style.display = 'flex';
}

function setButtonLocked(btn, locked) {
    if (!btn) return;
    btn.disabled = locked;
    btn.style.opacity = locked ? '0.5' : '';
    btn.style.cursor = locked ? 'not-allowed' : '';
}
function closeReceiptModal() { document.getElementById('receiptModal').style.display = 'none'; }

function openStatusModal(o) {
    document.getElementById('status_order_id').value = o.id;
    document.getElementById('status_order_num').innerText = o.order_number;
    const select = document.getElementById('status_select');
    const notice = document.getElementById('status_locked_notice');
    const submitBtn = document.getElementById('status_submit_btn');
    const current = (o.status || '').toLowerCase();
    const locked = (current === 'delivered' || current === 'cancelled');
    const allowedStatuses = [current].concat(orderStatusTransitions[current] || []);
    const paymentMethod = (o.payment_method || '').toLowerCase();
    const paymentStatus = (o.payment_status || '').toLowerCase();
    const customerReceived = Boolean(o.customer_received_at);
    const requiresPaymentApproval = current === 'pending'
        && paymentMethod.indexOf('cod') === -1
        && paymentStatus !== 'paid';
    const missingDeliveryConfirmation = !customerReceived;
    const paymentNotApproved = paymentStatus !== 'paid';

    select.value = current;
    Array.from(select.options).forEach(opt => {
        opt.disabled = !allowedStatuses.includes(opt.value)
            || (requiresPaymentApproval && opt.value === 'processing')
            || (opt.value === 'delivered' && (missingDeliveryConfirmation || paymentNotApproved))
            || (customerReceived && opt.value === 'cancelled');
        opt.hidden = customerReceived && opt.value === 'cancelled';
    });
    select.disabled = locked;
    setButtonLocked(submitBtn, locked);

    if (locked) {
        notice.innerHTML = '<i class="fa-solid fa-lock"></i> This order is already ' + current.charAt(0).toUpperCase() + current.slice(1) + '. Its status can no longer be changed.';
        notice.style.display = 'block';
    } else if (requiresPaymentApproval) {
        notice.innerHTML = '<i class="fa-solid fa-lock"></i> Payment must be approved before this order can move to Processing.';
        notice.style.display = 'block';
    } else if (missingDeliveryConfirmation || paymentNotApproved) {
        notice.innerHTML = '<i class="fa-solid fa-lock"></i> ' + (missingDeliveryConfirmation
            ? (current === 'shipped' ? 'Waiting for customer to confirm receipt. ' : 'The customer can confirm receipt after the order is shipped. ')
            : '') + (paymentNotApproved ? 'Payment must be approved before delivery can be finalized.' : '');
        notice.style.display = 'block';
    } else {
        notice.style.display = 'none';
    }
    document.getElementById('statusModal').style.display = 'flex';
}
function closeStatusModal() { document.getElementById('statusModal').style.display = 'none'; }

function syncOrdersTableScrollbars() {
    const top = document.getElementById('ordersTableScrollTop');
    const topContent = document.getElementById('ordersTableScrollTopContent');
    const tableWrap = document.getElementById('ordersTableWrap');
    const table = tableWrap && tableWrap.querySelector('table');
    if (!top || !topContent || !tableWrap || !table) return;

    topContent.style.width = table.scrollWidth + 'px';
    top.style.display = table.scrollWidth > tableWrap.clientWidth ? 'block' : 'none';
}

(function () {
    const top = document.getElementById('ordersTableScrollTop');
    const tableWrap = document.getElementById('ordersTableWrap');
    if (!top || !tableWrap) return;

    let syncing = false;
    top.addEventListener('scroll', function () {
        if (syncing) return;
        syncing = true;
        tableWrap.scrollLeft = top.scrollLeft;
        syncing = false;
    });
    tableWrap.addEventListener('scroll', function () {
        if (syncing) return;
        syncing = true;
        top.scrollLeft = tableWrap.scrollLeft;
        syncing = false;
    });
    window.addEventListener('resize', syncOrdersTableScrollbars);
    if (window.ResizeObserver) {
        new ResizeObserver(syncOrdersTableScrollbars).observe(tableWrap);
    }
    syncOrdersTableScrollbars();
})();

function viewOrderDetails(orderId) {
    document.getElementById('viewModal').style.display = 'flex';
    document.getElementById('orderDetailsContent').innerHTML = 'Loading...';

    fetch('orders.php?ajax_details=' + orderId)
        .then(res => res.text())
        .then(data => {
            document.getElementById('orderDetailsContent').innerHTML = data;
        });
}
function closeViewModal() { document.getElementById('viewModal').style.display = 'none'; }
</script>

<?php
if (isset($_GET['ajax_details'])) {
    $orderId = intval($_GET['ajax_details']);
    $oStmt = $db->prepare("SELECT * FROM orders WHERE id = ?");
    $oStmt->execute([$orderId]);
    $order = $oStmt->fetch();

    if ($order) {
        $iStmt = $db->prepare("SELECT * FROM order_items WHERE order_id = ?");
        $iStmt->execute([$orderId]);
        $items = $iStmt->fetchAll();

        echo "<div style='display:flex; flex-direction:column; gap:0.5rem; margin-bottom:1rem; color: #1f2937;'>";
        echo "<div><strong style='color:#064e3b;'>Order #:</strong> " . htmlspecialchars($order['order_number']) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Customer Name:</strong> " . htmlspecialchars($order['customer_name']) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Phone:</strong> " . htmlspecialchars($order['phone']) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Delivery Address:</strong> " . htmlspecialchars($order['delivery_address']) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Payment Method:</strong> " . htmlspecialchars($order['payment_method']) . " (" . ucfirst($order['payment_status'] ?? 'unpaid') . ")</div>";
        if (!empty($order['payment_receipt'])) {
            echo "<div><strong style='color:#064e3b;'>GCash Receipt:</strong> <a href='view-receipt.php?order_id=" . (int)$order['id'] . "' target='_blank' rel='noopener noreferrer' style='color:#15803d; font-weight:600;'>View Full Image</a></div>";
        }
        echo "<div><strong style='color:#064e3b;'>Discount:</strong> " . htmlspecialchars($order['discount_type'] ?? 'None') . " (-₱" . number_format($order['discount_amount'], 2) . ")</div>";
        echo "<div><strong style='color:#064e3b;'>Shipping Fee:</strong> ₱" . number_format($order['shipping_cost'], 2) . "</div>";
        echo "<div><strong style='color:#064e3b;'>Tax Amount:</strong> ₱" . number_format($order['tax_amount'], 2) . "</div>";
        echo "<div style='font-size:1.1rem; font-weight:700; color:#15803d; margin-top:0.3rem;'><strong>Grand Total:</strong> ₱" . number_format($order['total_amount'], 2) . "</div>";
        echo "</div>";

        echo "<h4 style='font-weight:700; margin-bottom:0.5rem; color:#064e3b;'>Ordered Items:</h4>";
        echo "<table class='custom-table'>";
        echo "<thead><tr><th style='padding:0.4rem;'>Item</th><th style='padding:0.4rem; text-align:center;'>Qty</th><th style='padding:0.4rem; text-align:right;'>Price</th><th style='padding:0.4rem; text-align:right;'>Subtotal</th></tr></thead><tbody>";
        foreach ($items as $it) {
            echo "<tr>";
            echo "<td style='padding:0.4rem; color: #1f2937;'>" . htmlspecialchars($it['product_name']) . "</td>";
            echo "<td style='padding:0.4rem; text-align:center;'>" . $it['quantity'] . "</td>";
            echo "<td style='padding:0.4rem; text-align:right;'>₱" . number_format($it['price'], 2) . "</td>";
            echo "<td style='padding:0.4rem; text-align:right; font-weight:700; color:#15803d;'>₱" . number_format($it['subtotal'], 2) . "</td>";
            echo "</tr>";
        }
        echo "</tbody></table>";
    }
    exit;
}

include __DIR__ . '/includes/footer.php';
?>
