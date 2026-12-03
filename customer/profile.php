<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/ph_address.php';

if (isAdminLoggedIn()) {
    setFlash('error', MSG_UNAUTHORIZED . ' Admin accounts are managed from the admin panel.');
    header("Location: ../admin/index.php", true, 303);
    exit;
}
if (!isCustomerLoggedIn()) {
    $_SESSION['redirect_after_login'] = 'profile.php';
    $_SESSION['login_prompt'] = 'Please log in to view your account.';
    header("Location: login.php", true, 303);
    exit;
}

$db = getDB();
$customerId = (int)$_SESSION['user_id'];

function loadCustomerAccount(PDO $db, $customerId) {
    $stmt = $db->prepare("SELECT id, full_name, email, phone, address, street_address, region_code, region_name, province_code, province_name, city_code, city_name, barangay_code, barangay_name, status, created_at, updated_at FROM users WHERE id = ? AND role = 'customer'");
    $stmt->execute([$customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

$account = loadCustomerAccount($db, $customerId);
if (!$account || $account['status'] !== 'active') {
    $_SESSION = [];
    session_regenerate_id(true);
    setFlash('error', 'Your account is not available. Please log in again or contact support.');
    header("Location: login.php", true, 303);
    exit;
}

$successMessage = getFlash('success');
$formError = getFlash('error');
$errors = [];
$old = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $name = $v->personName('full_name');
    $email = $v->email('email');
    $phone = $v->phone('phone');
    $phAddress = validatePhAddress($v, $_POST);
    $address = $phAddress['full'];
    $old = ['full_name' => $name, 'email' => $email, 'phone' => $phone] + array_intersect_key($phAddress, phAddressBlank());

    $emailChanged = !$v->hasError('email') && $email !== strtolower($account['email']);
    if ($emailChanged) {
        $dup = $db->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
        $dup->execute([$email, $customerId]);
        if ($dup->fetch()) {
            $v->addError('email', MSG_EMAIL_TAKEN);
        }
        $currentPassword = $v->loginPassword('current_password');
        if (!$v->hasError('current_password')) {
            $hashStmt = $db->prepare("SELECT password FROM users WHERE id = ? AND role = 'customer'");
            $hashStmt->execute([$customerId]);
            if (!password_verify($currentPassword, (string)$hashStmt->fetchColumn())) {
                $v->addError('current_password', MSG_CURRENT_PASSWORD);
            }
        }
    }

    $errors = $v->errors();
    if ($errors) {
        $formError = 'Your profile was not updated. ' . MSG_FORM_ERRORS;
        http_response_code(422);
    } elseif ($name === $account['full_name'] && !$emailChanged && $phone === (string)$account['phone'] && $address === (string)$account['address']
        && phAddressColumns($phAddress) === phAddressColumns(phAddressFromRow($account))) {
        setFlash('success', 'No changes were made to your profile.');
        header("Location: profile.php", true, 303);
        exit;
    } else {
        try {
            $db->beginTransaction();
            $addressColumns = phAddressColumns($phAddress);
            $addressSet = implode(', ', array_map(function ($column) { return $column . ' = ?'; }, array_keys($addressColumns)));
            $update = $db->prepare("UPDATE users SET full_name = ?, email = ?, phone = ?, address = ?, $addressSet WHERE id = ? AND role = 'customer'");
            $update->execute(array_merge([$name, $email, $phone, $address], array_values($addressColumns), [$customerId]));
            if ($emailChanged) {
                $db->prepare("UPDATE contact_messages SET email = ? WHERE email = ?")->execute([$email, $account['email']]);
            }
            $db->commit();

            $_SESSION['user_name'] = $name;
            $_SESSION['user_email'] = $email;
            $_SESSION['user_phone'] = $phone;
            $_SESSION['user_address'] = $address;
            logActivity($customerId, 'PROFILE_UPDATED', 'Customer updated profile' . ($emailChanged ? ' (email changed to ' . $email . ')' : ''));
            setFlash('success', 'Your profile has been updated successfully.');
            header("Location: profile.php", true, 303);
            exit;
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e->getCode() === '23000') {
                $errors['email'] = MSG_EMAIL_TAKEN;
                $formError = 'Your profile was not updated. ' . MSG_EMAIL_TAKEN;
                http_response_code(409);
            } else {
                $formError = 'Your profile was not updated. ' . safeErrorMessage($e, 'Profile update failed');
                http_response_code(500);
            }
        }
    }
}

$statsStmt = $db->prepare("SELECT COUNT(*) AS total_orders, SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) AS delivered_orders, SUM(CASE WHEN status IN ('pending', 'processing', 'shipped') THEN 1 ELSE 0 END) AS open_orders FROM orders WHERE customer_id = ?");
$statsStmt->execute([$customerId]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

$reviewCount = 0;
try {
    ensureStoreSchema();
    $reviewStmt = $db->prepare("SELECT COUNT(*) FROM product_reviews WHERE customer_id = ? AND deleted_at IS NULL");
    $reviewStmt->execute([$customerId]);
    $reviewCount = (int)$reviewStmt->fetchColumn();
} catch (Exception $e) {
    logAppError('Loading review count failed', $e);
}

$form = $old ?: ['full_name' => $account['full_name'], 'email' => $account['email'], 'phone' => $account['phone']] + phAddressFromRow($account);
$memberSince = date('F j, Y', strtotime($account['created_at']));
$lastUpdated = !empty($account['updated_at']) ? date('M j, Y g:i A', strtotime($account['updated_at'])) : null;

require_once __DIR__ . '/includes/header.php';
?>
<div class="container narrow">

    <div class="page-head" style="margin-bottom: 1rem;">
        <div>
            <h1>My profile</h1>
            <p>View your account details and keep your contact and delivery information up to date.</p>
        </div>
    </div>
    <div style="margin-top: 1.25rem;">
        <?= alertBox('success', $successMessage) ?>
        <?= alertBox('error', $formError) ?>
    </div>

    <div class="account-grid">

        <section class="card">
            <div class="account-id">
                <div class="account-avatar"><i class="fa-solid fa-user"></i></div>
                <div style="min-width: 0;">
                    <h3><?= htmlspecialchars($account['full_name']) ?></h3>
                    <div class="faint" style="font-size: .86rem; word-break: break-all;"><?= htmlspecialchars($account['email']) ?></div>
                </div>
            </div>

            <div class="account-row"><span>Member since</span><span><?= htmlspecialchars($memberSince) ?></span></div>
            <div class="account-row"><span>Account status</span><span><span class="status-pill st-delivered"><?= htmlspecialchars(ucfirst($account['status'])) ?></span></span></div>
            <div class="account-row"><span>Phone</span><span><?= htmlspecialchars($account['phone'] ?? '') ?></span></div>
            <div class="account-row"><span>Delivery address</span><span><?= nl2br(htmlspecialchars($account['address'] ?? '')) ?></span></div>
            <?php if ($lastUpdated): ?>
                <div class="account-row"><span>Last updated</span><span><?= htmlspecialchars($lastUpdated) ?></span></div>
            <?php endif; ?>

            <div class="account-stats">
                <div class="account-stat"><strong><?= (int)$stats['total_orders'] ?></strong><span>Orders</span></div>
                <div class="account-stat"><strong><?= (int)$stats['delivered_orders'] ?></strong><span>Completed</span></div>
                <div class="account-stat"><strong><?= (int)$stats['open_orders'] ?></strong><span>In progress</span></div>
                <div class="account-stat"><strong><?= $reviewCount ?></strong><span>Reviews</span></div>
            </div>

            <a href="change_password.php" class="btn btn-secondary btn-block" style="margin-top: 1.25rem;">
                <i class="fa-solid fa-key"></i> Change password
            </a>
        </section>

        <section class="card">
            <h3 class="panel-title"><i class="fa-solid fa-pen-to-square"></i> Edit profile</h3>

            <form method="POST" action="profile.php" id="profileForm">
                <?= csrfField() ?>
                <div class="field">
                    <label for="full_name">Full name</label>
                    <input type="text" id="full_name" name="full_name" required minlength="2" maxlength="100" autocomplete="name" value="<?= oldValue($form, 'full_name') ?>" class="input<?= invalidClass($errors, 'full_name') ?>"<?= invalidAttr($errors, 'full_name') ?>>
                    <?= fieldError($errors, 'full_name') ?>
                </div>

                <div class="field">
                    <label for="email">Email address</label>
                    <input type="email" id="email" name="email" required maxlength="100" autocomplete="email" data-original="<?= htmlspecialchars(strtolower($account['email'])) ?>" value="<?= oldValue($form, 'email') ?>" class="input<?= invalidClass($errors, 'email') ?>"<?= invalidAttr($errors, 'email') ?>>
                    <?= fieldError($errors, 'email') ?>
                    <small class="field-hint">Changing your email also moves your support messages to the new address.</small>
                </div>

                <div class="field">
                    <label for="phone">Phone number</label>
                    <input type="tel" id="phone" name="phone" required data-phone-input inputmode="numeric" pattern="[0-9]{7,15}" maxlength="15" autocomplete="tel" placeholder="09123456789" title="Numbers only (7 to 15 digits)" value="<?= oldValue($form, 'phone') ?>" class="input<?= invalidClass($errors, 'phone') ?>"<?= invalidAttr($errors, 'phone') ?>>
                    <?= fieldError($errors, 'phone') ?>
                </div>

                <span class="label">Delivery address</span>
                <?= renderPhAddressFields(array_intersect_key($form, phAddressBlank()), $errors, ['idPrefix' => 'addr_', 'legacy' => $account['address'] ?? '']) ?>

                <div class="field" id="currentPasswordGroup" style="<?= isset($errors['current_password']) || (($old['email'] ?? strtolower($account['email'])) !== strtolower($account['email'])) ? '' : 'display: none;' ?>">
                    <label for="current_password">Current password</label>
                    <div class="input-wrap">
                        <input type="password" id="current_password" name="current_password" autocomplete="current-password" placeholder="Enter your current password" class="input<?= invalidClass($errors, 'current_password') ?>"<?= invalidAttr($errors, 'current_password') ?>>
                        <button type="button" class="input-eye" onclick="togglePassword('current_password', 'currentPasswordIcon')" title="Show or hide password" aria-label="Show or hide password">
                            <i id="currentPasswordIcon" class="fa-solid fa-eye"></i>
                        </button>
                    </div>
                    <?= fieldError($errors, 'current_password') ?>
                    <small class="field-hint">Required to confirm it's you when you change your email address.</small>
                </div>

                <div class="btn-row">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i> Save changes
                    </button>
                    <a href="profile.php" class="btn btn-secondary">
                        <i class="fa-solid fa-rotate-left"></i> Discard changes
                    </a>
                </div>
            </form>
        </section>

    </div>
</div>

<script src="../assets/js/ph-address.js"></script>
<script>
function togglePassword(inputId, iconId) {
    const input = document.getElementById(inputId);
    const icon = document.getElementById(iconId);
    if (input.type === 'password') {
        input.type = 'text';
        icon.className = 'fa-solid fa-eye-slash';
    } else {
        input.type = 'password';
        icon.className = 'fa-solid fa-eye';
    }
}

(function () {
    const emailInput = document.getElementById('email');
    const group = document.getElementById('currentPasswordGroup');
    const passwordInput = document.getElementById('current_password');
    function syncPasswordRequirement() {
        const changed = emailInput.value.trim().toLowerCase() !== emailInput.dataset.original;
        if (!changed && window.FormValidation) {
            FormValidation.clearError(passwordInput);
        }
        group.style.display = changed || passwordInput.classList.contains('is-invalid') ? '' : 'none';
        passwordInput.required = changed;
    }
    emailInput.addEventListener('input', syncPasswordRequirement);
    syncPasswordRequirement();
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
