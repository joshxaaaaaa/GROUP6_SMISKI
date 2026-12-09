<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/ph_address.php';

requireAdminAccess();

$db = getDB();
$message = getFlash('success');
$error = getFlash('error');
$editErrors = [];
$editOld = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $action = $v->choice('action', ['edit', 'delete', 'set_status'], ['message' => MSG_INVALID_OPERATION]);
    $id = $v->id('id');
    if ($action === null || $id === null) {
        abortRequest(400, MSG_INVALID_OPERATION, 'customers.php');
    }

    $find = $db->prepare("SELECT id, full_name, email, status, email_verified_at FROM users WHERE id = ? AND role = 'customer'");
    $find->execute([$id]);
    $customer = $find->fetch();
    if (!$customer) {
        abortRequest(404, 'This customer record no longer exists.', 'customers.php');
    }

    if ($action === 'set_status') {
        $newStatus = $v->choice('status', ['active', 'inactive'], ['message' => MSG_INVALID_OPERATION]);
        if ($newStatus === null) {
            abortRequest(400, MSG_INVALID_OPERATION, 'customers.php');
        }
        if ($newStatus === 'active' && $customer['email_verified_at'] === null) {
            setFlash('error', '"' . $customer['full_name'] . '" has not verified their email yet, so the account cannot be activated. It activates automatically once they verify.');
            redirectTo('customers.php');
        }
        if ($customer['status'] === $newStatus) {
            setFlash('success', '"' . $customer['full_name'] . '" is already ' . $newStatus . '.');
            redirectTo('customers.php');
        }
        try {
            $db->prepare("UPDATE users SET status = ? WHERE id = ? AND role = 'customer'")->execute([$newStatus, $id]);
            logActivity($_SESSION['user_id'], $newStatus === 'active' ? 'CUSTOMER_ACTIVATED' : 'CUSTOMER_DEACTIVATED',
                ($newStatus === 'active' ? 'Activated' : 'Deactivated') . " customer ID $id");
            setFlash('success', $newStatus === 'active'
                ? '"' . $customer['full_name'] . '" is active again and can log in.'
                : '"' . $customer['full_name'] . '" is deactivated. They are signed out and cannot log in until you activate the account.');
        } catch (Exception $e) {
            setFlash('error', 'Status not changed. ' . safeErrorMessage($e, 'Customer status change failed'));
        }
        redirectTo('customers.php');
    }

    if ($action === 'edit') {
        $name = $v->personName('full_name');
        $email = $v->email('email');
        $phone = $v->phone('phone');
        $phAddress = validatePhAddress($v, $_POST);
        $address = $phAddress['full'];
        $addressOld = array_intersect_key($phAddress, phAddressBlank());
        $status = $v->choice('status', ['active', 'inactive']);

        if (!$v->hasError('email')) {
            $dup = $db->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
            $dup->execute([$email, $id]);
            if ($dup->fetch()) {
                $v->addError('email', MSG_EMAIL_TAKEN);
            }
        }

        $editErrors = $v->errors();
        if ($editErrors) {
            $editOld = ['id' => $id, 'full_name' => $name, 'email' => $email, 'phone' => $phone, 'address' => $address, 'status' => $status ?? 'active'] + $addressOld;
            $error = 'Customer not updated. ' . MSG_FORM_ERRORS;
            http_response_code(422);
        } else {
            try {
                $addressColumns = phAddressColumns($phAddress);
                $addressSet = implode(', ', array_map(function ($column) { return $column . ' = ?'; }, array_keys($addressColumns)));
                $stmt = $db->prepare("UPDATE users SET full_name = ?, email = ?, phone = ?, address = ?, $addressSet, status = IF(email_verified_at IS NULL, 'inactive', ?) WHERE id = ? AND role = 'customer'");
                $stmt->execute(array_merge([$name, $email, $phone, $address], array_values($addressColumns), [$status, $id]));
                logActivity($_SESSION['user_id'], 'CUSTOMER_UPDATED', "Updated customer record ID $id");
                setFlash('success', 'Customer record updated successfully!');
                redirectTo('customers.php');
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $editErrors = ['email' => MSG_EMAIL_TAKEN];
                    $editOld = ['id' => $id, 'full_name' => $name, 'email' => $email, 'phone' => $phone, 'address' => $address, 'status' => $status] + $addressOld;
                    $error = 'Customer not updated. ' . MSG_EMAIL_TAKEN;
                    http_response_code(409);
                } else {
                    $error = 'Customer not updated. ' . safeErrorMessage($e, 'Customer update failed');
                    http_response_code(500);
                }
            }
        }
    }

    if ($action === 'delete') {
        try {
            $orderCount = $db->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ?");
            $orderCount->execute([$id]);
            $consentCount = $db->prepare("SELECT COUNT(*) FROM user_consents WHERE user_id = ?");
            $consentCount->execute([$id]);
            if ((int)$orderCount->fetchColumn() > 0 || (int)$consentCount->fetchColumn() > 0) {
                $db->prepare("UPDATE users SET status = 'inactive' WHERE id = ? AND role = 'customer'")->execute([$id]);
                logActivity($_SESSION['user_id'], 'CUSTOMER_UPDATED', "Deactivated customer ID $id (has protected records)");
                setFlash('success', 'This customer has protected order or consent history, so the account was deactivated instead of deleted.');
            } else {
                $stmt = $db->prepare("DELETE FROM users WHERE id = ? AND role = 'customer'");
                $stmt->execute([$id]);
                logActivity($_SESSION['user_id'], 'CUSTOMER_DELETED', "Deleted customer ID $id");
                setFlash('success', 'Customer record deleted successfully!');
            }
        } catch (Exception $e) {
            setFlash('error', 'Customer not deleted. ' . safeErrorMessage($e, 'Customer delete failed'));
        }
        redirectTo('customers.php');
    }
}

$filterQ = isset($_GET['q']) && is_string($_GET['q']) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $_GET['q'])) : '';
if (mb_strlen($filterQ, 'UTF-8') > 100) {
    $filterQ = mb_substr($filterQ, 0, 100, 'UTF-8');
}
$filterStatus = isset($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], ['active', 'inactive'], true) ? $_GET['status'] : '';
$filtersActive = $filterQ !== '' || $filterStatus !== '';
$customerWhere = ["role = 'customer'"];
$customerParams = [];
if ($filterQ !== '') {
    $like = '%' . addcslashes($filterQ, '%_\\') . '%';
    $customerWhere[] = "(full_name LIKE ? OR email LIKE ? OR phone LIKE ? OR address LIKE ? OR CAST(id AS CHAR) = ?)";
    array_push($customerParams, $like, $like, $like, $like, $filterQ);
}
if ($filterStatus !== '') {
    $customerWhere[] = "status = ?";
    $customerParams[] = $filterStatus;
}
$customerStmt = $db->prepare("SELECT * FROM users WHERE " . implode(' AND ', $customerWhere) . " ORDER BY id DESC");
$customerStmt->execute($customerParams);
$customers = $customerStmt->fetchAll();

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/filter-bar.php';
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

<?php if ($error): ?>
    <div class="alert alert-danger" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span></div>
<?php endif; ?>

<form method="get" action="customers.php" class="filter-bar" role="search" aria-label="Filter customers">
    <?= adminFilterSearch('custSearch', 'q', $filterQ, 'Name, email, phone or ID') ?>
    <?= adminFilterSelect('custStatus', 'status', 'Status', ['active' => 'Active', 'inactive' => 'Inactive'], $filterStatus, 'All statuses') ?>
    <?= adminFilterActions('customers.php', $filtersActive) ?>
</form>

<div class="admin-filter-results" data-admin-filter-results>
<div class="a-card flush">
    <div class="a-card-bar" data-admin-result-count><?= count($customers) ?> customer<?= count($customers) === 1 ? '' : 's' ?> found</div>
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
                    <tr><td colspan="7" class="empty-row"><?= $filtersActive ? 'No customers match your filters.' : 'No customer records found.' ?></td></tr>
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
                                <?php if ($c['email_verified_at'] === null): ?>
                                    <span class="sub">Email not verified</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <button onclick='openViewModal(<?= jsonAttr($c) ?>)' class="btn btn-secondary btn-sm" data-row-primary title="View Customer Details">
                                        <i class="fa-solid fa-eye"></i> View
                                    </button>
                                    <button onclick='openEditModal(<?= jsonAttr($c) ?>)' class="btn btn-secondary btn-sm" title="Edit Customer">
                                        <i class="fa-solid fa-pen-to-square"></i> Edit
                                    </button>
                                    <a href="customer_consents.php?id=<?= (int)$c['id'] ?>" class="btn btn-secondary btn-sm" title="View consent history">
                                        <i class="fa-solid fa-file-shield"></i> Consent history
                                    </a>
                                    <?php if ($c['status'] === 'active'): ?>
                                        <form method="POST" data-confirm="<?= htmlspecialchars('Deactivate ' . $c['full_name'] . '? They will be signed out and cannot log in until you activate the account again.', ENT_QUOTES, 'UTF-8') ?>">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="set_status">
                                            <input type="hidden" name="status" value="inactive">
                                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm" title="Deactivate account">
                                                <i class="fa-solid fa-user-slash"></i> Deactivate
                                            </button>
                                        </form>
                                    <?php elseif ($c['email_verified_at'] === null): ?>
                                        <button type="button" class="btn btn-secondary btn-sm" disabled title="Activates automatically once the customer verifies their email">
                                            <i class="fa-solid fa-user-check"></i> Activate
                                        </button>
                                    <?php else: ?>
                                        <form method="POST">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="set_status">
                                            <input type="hidden" name="status" value="active">
                                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn btn-primary btn-sm" title="Activate account">
                                                <i class="fa-solid fa-user-check"></i> Activate
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="POST" data-confirm="Are you sure you want to delete this customer record?">
                                        <?= csrfField() ?>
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
</div>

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

<div id="editModal" class="modal-overlay" style="display: none;" onclick="if (event.target === this) closeEditModal()">
    <div class="modal-card">
        <button onclick="closeEditModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Edit customer</h3>
        <form id="editCustomerForm" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit_id">
            <div class="field">
                <label for="edit_name">Full name</label>
                <input type="text" name="full_name" id="edit_name" required minlength="2" maxlength="100" class="input<?= invalidClass($editErrors, 'full_name') ?>"<?= invalidAttr($editErrors, 'full_name') ?>>
                <?= fieldError($editErrors, 'full_name') ?>
            </div>
            <div class="field">
                <label for="edit_email">Email</label>
                <input type="email" name="email" id="edit_email" required maxlength="100" class="input<?= invalidClass($editErrors, 'email') ?>"<?= invalidAttr($editErrors, 'email') ?>>
                <?= fieldError($editErrors, 'email') ?>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="edit_phone">Phone</label>
                    <input type="tel" name="phone" id="edit_phone" required data-phone-input inputmode="numeric" pattern="[0-9]{7,15}" maxlength="15" placeholder="09123456789" title="Numbers only (7 to 15 digits)" class="input<?= invalidClass($editErrors, 'phone') ?>"<?= invalidAttr($editErrors, 'phone') ?>>
                    <?= fieldError($editErrors, 'phone') ?>
                </div>
                <div class="field">
                    <label for="edit_status">Account status</label>
                    <select name="status" id="edit_status" required class="select<?= invalidClass($editErrors, 'status') ?>">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
                </div>
            </div>
            <span class="label">Address</span>
            <div id="edit_address">
                <?= renderPhAddressFields($editOld !== null ? array_intersect_key($editOld, phAddressBlank()) : [], $editErrors, ['idPrefix' => 'edit_addr_']) ?>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">Save customer changes</button>
        </form>
    </div>
</div>

<script src="../assets/js/ph-address.js"></script>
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

function openEditModal(c, keepErrors) {
    if (!keepErrors && window.FormValidation) FormValidation.clearErrors(document.getElementById('editCustomerForm'));
    document.getElementById('edit_id').value = c.id;
    document.getElementById('edit_name').value = c.full_name;
    document.getElementById('edit_email').value = c.email;
    document.getElementById('edit_phone').value = c.phone || '';
    if (window.clearPhoneError) clearPhoneError(document.getElementById('edit_phone'));
    document.getElementById('edit_status').value = c.status;
    if (window.PhAddress) {
        var hasLocation = !!(c.region_code && c.city_code && c.barangay_code);
        PhAddress.setValue(document.querySelector('#edit_address [data-ph-address]'), {
            region_code: c.region_code || '',
            province_code: c.province_code || '',
            city_code: c.city_code || '',
            barangay_code: c.barangay_code || '',
            street_address: c.street_address || '',
            legacy: hasLocation ? '' : (c.address || ''),
            keepErrors: !!keepErrors
        });
    }
    document.getElementById('editModal').style.display = 'flex';
}
function closeEditModal() { document.getElementById('editModal').style.display = 'none'; }
<?php if ($editOld !== null): ?>
document.addEventListener('DOMContentLoaded', function () { openEditModal(<?= json_encode($editOld, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>, true); });
<?php endif; ?>
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
