<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

if (!isAdminLoggedIn()) {
    if (isset($_GET['ajax_details']) || isAjaxRequest()) {
        jsonResponse(401, ['success' => false, 'message' => 'Your session has expired. Please log in again.']);
    }
    header("Location: login.php");
    exit;
}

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

function restoreOrderStock(PDO $db, $orderId) {
    $items = $db->prepare("SELECT product_id, quantity FROM order_items WHERE order_id = ?");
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
        if (!empty($order['payment_reference'])) {
            echo "<div><strong style='color:#064e3b;'>PayMongo reference:</strong> " . htmlspecialchars($order['payment_reference']) . "</div>";
        }
        if (!empty($order['payment_receipt'])) {
            echo "<div><strong style='color:#064e3b;'>GCash Receipt:</strong> <a href='../" . htmlspecialchars($order['payment_receipt']) . "' target='_blank' style='color:#15803d; font-weight:600;'>View Full Image</a></div>";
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
                $cur = $db->prepare("SELECT status, payment_method, payment_status, payment_provider FROM orders WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $orderRow = $cur->fetch();
                $prevStatus = $orderRow ? $orderRow['status'] : false;
                $isWalletPayment = $orderRow && ($orderRow['payment_provider'] ?? '') !== 'paymongo' && preg_match('/gcash|wallet/i', (string)$orderRow['payment_method']);

                if ($prevStatus === false) {
                    $db->rollBack();
                    $error = 'This order no longer exists.';
                } elseif (!$isWalletPayment) {
                    $db->rollBack();
                    $error = MSG_INVALID_OPERATION . ' Only GCash / e-wallet payments need manual approval.';
                } elseif (($orderRow['payment_status'] ?? '') === 'paid') {
                    $db->rollBack();
                    $error = 'This payment has already been approved.';
                } elseif (in_array($prevStatus, $lockedOrderStatuses, true)) {
                    $db->rollBack();
                    $error = 'Payment cannot be approved because this order is already ' . ucfirst($prevStatus) . '.';
                } else {
                    $newStatus = ($prevStatus === 'pending') ? 'processing' : $prevStatus;
                    $stmt = $db->prepare("UPDATE orders SET payment_status = 'paid', status = ? WHERE id = ?");
                    $stmt->execute([$newStatus, $id]);
                    $db->commit();
                    logActivity($_SESSION['user_id'], 'PAYMENT_APPROVED', "Approved GCash payment for Order ID $id");
                    $message = 'GCash payment approved! Order status is now ' . ucfirst($newStatus) . '.';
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
                $cur = $db->prepare("SELECT status FROM orders WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $prevStatus = $cur->fetchColumn();

                if ($prevStatus === false) {
                    $db->rollBack();
                    $error = 'This order no longer exists.';
                } elseif ($prevStatus === 'delivered') {
                    $db->rollBack();
                    $error = 'Payment cannot be rejected because this order has already been Delivered.';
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
                $cur = $db->prepare("SELECT status FROM orders WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $prevStatus = $cur->fetchColumn();

                $changeError = ($prevStatus === false)
                    ? 'This order no longer exists.'
                    : orderStatusChangeError($prevStatus, $status, $validOrderStatuses, $lockedOrderStatuses, $orderStatusTransitions);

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

                    if ($status === 'delivered') {
                        $db->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?")->execute([$id]);
                    }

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
                } else {
                    if (!in_array($prevStatus, ['cancelled', 'delivered'], true)) {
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

$orders = $db->query("
    SELECT o.*, u.email AS customer_email
    FROM orders o
    LEFT JOIN users u ON o.customer_id = u.id
    ORDER BY o.id DESC
")->fetchAll();

require_once __DIR__ . '/includes/header.php';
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
        <p>Review orders, check GCash receipt screenshots, approve payments, and update delivery status.</p>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success" role="status"><i class="fa-solid fa-circle-check"></i> <span><?= htmlspecialchars($message) ?></span></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger" role="alert"><i class="fa-solid fa-circle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span></div>
<?php endif; ?>

<div class="a-card flush">
    <div class="a-table-wrap">
        <table class="a-table custom-table">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Customer</th>
                    <th>Phone</th>
                    <th>Payment method</th>
                    <th>GCash receipt</th>
                    <th class="num">Total</th>
                    <th>Status</th>
                    <th>Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($orders)): ?>
                    <tr><td colspan="9" class="empty-row">No orders found.</td></tr>
                <?php else: ?>
                    <?php foreach ($orders as $index => $o): ?>
                        <?php
                        $isOnlinePaid = ($o['payment_provider'] ?? '') === 'paymongo';
                        $isGcash = !$isOnlinePaid && (strpos(strtolower($o['payment_method']), 'gcash') !== false || strpos(strtolower($o['payment_method']), 'wallet') !== false);
                        ?>
                        <tr>
                            <td class="mono"><?= htmlspecialchars($o['order_number']) ?></td>
                            <td>
                                <span class="cell-strong"><?= htmlspecialchars($o['customer_name']) ?></span>
                                <span class="sub"><?= htmlspecialchars($o['customer_email'] ?? '') ?></span>
                            </td>
                            <td class="muted"><?= htmlspecialchars($o['phone'] ?? '') ?></td>
                            <td>
                                <span class="cell-strong" style="display:block; margin-bottom:.25rem;"><?= htmlspecialchars($o['payment_method']) ?></span>
                                <?php if ($o['payment_status'] === 'paid'): ?>
                                    <span class="status-pill pill-ok"><i class="fa-solid fa-circle-check"></i> Paid / approved</span>
                                <?php elseif ($o['payment_status'] === 'pending_verification'): ?>
                                    <span class="status-pill pill-warn"><i class="fa-solid fa-clock"></i> Verification pending</span>
                                <?php elseif ($o['payment_status'] === 'rejected'): ?>
                                    <span class="status-pill pill-bad"><i class="fa-solid fa-ban"></i> Payment rejected</span>
                                <?php else: ?>
                                    <span class="status-pill pill-mute"><i class="fa-solid fa-hand-holding-dollar"></i> COD (unpaid)</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isGcash && !empty($o['payment_receipt'])): ?>
                                    <button type="button" class="btn btn-secondary btn-sm" onclick='openReceiptModal(<?= jsonAttr($o) ?>)'>
                                        <img src="../<?= htmlspecialchars($o['payment_receipt']) ?>" alt="" style="width:26px;height:26px;object-fit:cover;border-radius:6px;border:1px solid var(--line);">
                                        View receipt
                                    </button>
                                <?php elseif ($isGcash && ($o['payment_status'] ?? '') !== 'paid'): ?>
                                    <button type="button" class="btn btn-secondary btn-sm" onclick='openReceiptModal(<?= jsonAttr($o) ?>)'>
                                        <i class="fa-solid fa-receipt"></i> Verify payment
                                    </button>
                                <?php elseif ($isGcash): ?>
                                    <span class="status-pill pill-ok"><i class="fa-solid fa-circle-check"></i> Approved</span>
                                <?php elseif ($isOnlinePaid): ?>
                                    <span class="status-pill pill-info" title="<?= htmlspecialchars($o['payment_reference'] ?? '') ?>"><i class="fa-solid fa-shield-halved"></i> PayMongo verified</span>
                                <?php elseif (strpos(strtolower($o['payment_method']), 'card') !== false): ?>
                                    <span class="status-pill pill-info"><i class="fa-solid fa-shield-halved"></i> Auto-approved</span>
                                <?php else: ?>
                                    <span class="faint">N/A (COD)</span>
                                <?php endif; ?>
                            </td>
                            <td class="num cell-strong">₱<?= number_format($o['total_amount'], 2) ?></td>
                            <td>
                                <span class="status-pill <?= $orderPill($o['status']) ?>">
                                    <?= ucfirst($o['status']) ?>
                                </span>
                            </td>
                            <td class="muted" style="white-space:nowrap;"><?= date('M d, Y h:i A', strtotime($o['created_at'])) ?></td>
                            <td>
                                <div class="row-actions">
                                    <button onclick="viewOrderDetails(<?= $o['id'] ?>)" class="btn btn-secondary btn-sm" title="View Details">
                                        <i class="fa-solid fa-eye"></i> Details
                                    </button>
                                    <button onclick='openStatusModal(<?= jsonAttr($o) ?>)' title="Update Status" class="btn btn-primary btn-sm">
                                        <i class="fa-solid fa-arrows-rotate"></i> Status
                                    </button>
                                    <form method="POST" onsubmit="return confirm('Are you sure you want to delete this order record?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $o['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" title="Delete Order" aria-label="Delete order">
                                            <i class="fa-solid fa-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div id="receiptModal" class="modal-overlay" style="display: none;">
    <div class="modal-card wide">
        <button onclick="closeReceiptModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3><i class="fa-solid fa-receipt" style="color: var(--glow-deep);"></i> GCash payment receipt</h3>
        <p class="muted" style="margin: -.5rem 0 1rem;">
            Order #: <strong id="receipt_order_num"></strong> &nbsp;|&nbsp; Total: <strong id="receipt_total_amount"></strong>
        </p>

        <div style="padding: 1rem; border-radius: var(--r-md); background: var(--surface-alt); border: 1px solid var(--line);">
            <img id="receipt_image_preview" src="" alt="GCash Receipt Screenshot" class="preview-img" style="display:none;">
            <div id="no_receipt_notice" class="faint" style="display:none; text-align:center; padding: 1.5rem 0;">
                <i class="fa-solid fa-file-image" style="font-size:1.8rem; display:block; margin-bottom:.4rem;"></i>
                No receipt screenshot was uploaded by the customer.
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
            <form method="POST" onsubmit="return confirm('Are you sure you want to reject this payment and cancel the order?')">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reject_payment">
                <input type="hidden" name="id" id="receipt_reject_id">
                <button type="submit" id="receipt_reject_btn" class="btn btn-danger btn-lg">
                    <i class="fa-solid fa-ban"></i> Reject &amp; cancel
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
                    Statuses can only move forward one step; active orders may also be cancelled. Setting the status to <strong>Cancelled</strong> restores reserved inventory stock. Setting it to <strong>Delivered</strong> marks a COD payment as completed. Delivered and Cancelled orders are final.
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

    if (o.payment_receipt && o.payment_receipt.trim() !== '') {
        img.src = '../' + o.payment_receipt;
        img.style.display = 'block';
        if (notice) notice.style.display = 'none';
    } else {
        img.style.display = 'none';
        if (notice) notice.style.display = 'block';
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

    select.value = current;
    Array.from(select.options).forEach(opt => {
        opt.disabled = !allowedStatuses.includes(opt.value);
    });
    select.disabled = locked;
    setButtonLocked(submitBtn, locked);

    if (locked) {
        notice.innerHTML = '<i class="fa-solid fa-lock"></i> This order is already ' + current.charAt(0).toUpperCase() + current.slice(1) + '. Its status can no longer be changed.';
        notice.style.display = 'block';
    } else {
        notice.style.display = 'none';
    }
    document.getElementById('statusModal').style.display = 'flex';
}
function closeStatusModal() { document.getElementById('statusModal').style.display = 'none'; }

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
        if (!empty($order['payment_reference'])) {
            echo "<div><strong style='color:#064e3b;'>PayMongo reference:</strong> " . htmlspecialchars($order['payment_reference']) . "</div>";
        }
        if (!empty($order['payment_receipt'])) {
            echo "<div><strong style='color:#064e3b;'>GCash Receipt:</strong> <a href='../" . htmlspecialchars($order['payment_receipt']) . "' target='_blank' style='color:#15803d; font-weight:600;'>View Full Image</a></div>";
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

require_once __DIR__ . '/includes/footer.php';
?>
