<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';

if (!isAdminLoggedIn()) {
    header("Location: login.php");
    exit;
}

$db = getDB();
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $name = sanitize($_POST['full_name'] ?? '');
        $email = sanitize($_POST['email'] ?? '');
        $phone = sanitize($_POST['phone'] ?? '');
        $address = sanitize($_POST['address'] ?? '');
        $status = sanitize($_POST['status'] ?? 'active');

        if ($id > 0 && !empty($name) && !empty($email)) {
            $stmt = $db->prepare("UPDATE users SET full_name = ?, email = ?, phone = ?, address = ?, status = ? WHERE id = ? AND role = 'customer'");
            $stmt->execute([$name, $email, $phone, $address, $status, $id]);
            logActivity($_SESSION['user_id'], 'CUSTOMER_UPDATED', "Updated customer record ID $id");
            $message = 'Customer record updated successfully!';
        }
    }

    if ($action === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $db->prepare("DELETE FROM users WHERE id = ? AND role = 'customer'");
            $stmt->execute([$id]);
            logActivity($_SESSION['user_id'], 'CUSTOMER_DELETED', "Deleted customer ID $id");
            $message = 'Customer record deleted successfully!';
        }
    }
}

$customers = $db->query("SELECT * FROM users WHERE role = 'customer' ORDER BY id DESC")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<div class="a-head">
    <div>
        <h1>Customer records</h1>
        <p>View and manage registered customer accounts.</p>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success" role="status"><i class="fa-solid fa-circle-check"></i> <span><?= htmlspecialchars($message) ?></span></div>
<?php endif; ?>

<div class="a-card flush">
    <div class="a-table-wrap">
        <table class="a-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Address</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($customers)): ?>
                    <tr><td colspan="7" class="empty-row">No customer records found.</td></tr>
                <?php else: ?>
                    <?php foreach ($customers as $index => $c): ?>
                        <tr>
                            <td class="faint"><?= $c['id'] ?></td>
                            <td class="cell-strong"><?= htmlspecialchars($c['full_name']) ?></td>
                            <td class="muted"><?= htmlspecialchars($c['email']) ?></td>
                            <td class="muted"><?= htmlspecialchars($c['phone'] ?? 'N/A') ?></td>
                            <td><div class="clamp"><?= htmlspecialchars($c['address'] ?? 'N/A') ?></div></td>
                            <td>
                                <span class="status-pill <?= $c['status'] === 'active' ? 'pill-ok' : 'pill-warn' ?>">
                                    <?= ucfirst($c['status']) ?>
                                </span>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <button onclick='openViewModal(<?= json_encode($c) ?>)' class="btn btn-secondary btn-sm" title="View Customer Details">
                                        <i class="fa-solid fa-eye"></i> View
                                    </button>
                                    <button onclick='openEditModal(<?= json_encode($c) ?>)' class="btn btn-secondary btn-sm" title="Edit Customer">
                                        <i class="fa-solid fa-pen-to-square"></i> Edit
                                    </button>
                                    <form method="POST" onsubmit="return confirm('Are you sure you want to delete this customer record?')">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" title="Delete Customer">
                                            <i class="fa-solid fa-trash"></i> Delete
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

<!-- View Modal -->
<div id="viewModal" class="modal-overlay" style="display: none;" onclick="if (event.target === this) closeViewModal()">
    <div class="modal-card">
        <button onclick="closeViewModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Customer details</h3>
        <div class="kv-list">
            <div><strong>ID:</strong> <span id="view_id"></span></div>
            <div><strong>Full name:</strong> <span id="view_name"></span></div>
            <div><strong>Email address:</strong> <span id="view_email"></span></div>
            <div><strong>Phone number:</strong> <span id="view_phone"></span></div>
            <div><strong>Address:</strong> <span id="view_address"></span></div>
            <div><strong>Account status:</strong> <span id="view_status"></span></div>
            <div><strong>Created at:</strong> <span id="view_created"></span></div>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div id="editModal" class="modal-overlay" style="display: none;" onclick="if (event.target === this) closeEditModal()">
    <div class="modal-card">
        <button onclick="closeEditModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Edit customer</h3>
        <form method="POST">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit_id">
            <div class="field">
                <label for="edit_name">Full name</label>
                <input type="text" name="full_name" id="edit_name" required class="input">
            </div>
            <div class="field">
                <label for="edit_email">Email</label>
                <input type="email" name="email" id="edit_email" required class="input">
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="edit_phone">Phone</label>
                    <input type="text" name="phone" id="edit_phone" required class="input">
                </div>
                <div class="field">
                    <label for="edit_status">Account status</label>
                    <select name="status" id="edit_status" class="select">
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>
            </div>
            <div class="field">
                <label for="edit_address">Address</label>
                <textarea name="address" id="edit_address" rows="3" required class="textarea"></textarea>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">Save customer changes</button>
        </form>
    </div>
</div>

<script>
function openViewModal(c) {
    document.getElementById('view_id').innerText = c.id;
    document.getElementById('view_name').innerText = c.full_name;
    document.getElementById('view_email').innerText = c.email;
    document.getElementById('view_phone').innerText = c.phone || 'N/A';
    document.getElementById('view_address').innerText = c.address || 'N/A';
    document.getElementById('view_status').innerText = c.status;
    document.getElementById('view_created').innerText = c.created_at;
    document.getElementById('viewModal').style.display = 'flex';
}
function closeViewModal() { document.getElementById('viewModal').style.display = 'none'; }

function openEditModal(c) {
    document.getElementById('edit_id').value = c.id;
    document.getElementById('edit_name').value = c.full_name;
    document.getElementById('edit_email').value = c.email;
    document.getElementById('edit_phone').value = c.phone || '';
    document.getElementById('edit_status').value = c.status;
    document.getElementById('edit_address').value = c.address || '';
    document.getElementById('editModal').style.display = 'flex';
}
function closeEditModal() { document.getElementById('editModal').style.display = 'none'; }
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
