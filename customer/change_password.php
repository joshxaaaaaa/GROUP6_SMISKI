<?php
require_once __DIR__ . '/../config/db.php';

if (isAdminLoggedIn()) {
    setFlash('error', MSG_UNAUTHORIZED . ' Admin accounts are managed from the admin panel.');
    header("Location: ../admin/index.php", true, 303);
    exit;
}
if (!isCustomerLoggedIn()) {
    $_SESSION['redirect_after_login'] = 'change_password.php';
    $_SESSION['login_prompt'] = 'Please log in to change your password.';
    header("Location: login.php", true, 303);
    exit;
}

$db = getDB();
$customerId = (int)$_SESSION['user_id'];

$accountStmt = $db->prepare("SELECT id, full_name, email, status, created_at, profile_picture FROM users WHERE id = ? AND role = 'customer'");
$accountStmt->execute([$customerId]);
$account = $accountStmt->fetch(PDO::FETCH_ASSOC);
if (!$account || $account['status'] !== 'active') {
    $_SESSION = [];
    session_regenerate_id(true);
    setFlash('error', 'Your account is not available. Please log in again or contact support.');
    header("Location: login.php", true, 303);
    exit;
}

function passwordChangeThrottled($customerId) {
    try {
        $stmt = getDB()->prepare("SELECT COUNT(*) FROM activity_logs WHERE action = 'PASSWORD_CHANGE_FAILED' AND user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        $stmt->execute([(int)$customerId]);
        return (int)$stmt->fetchColumn() >= LOGIN_MAX_ATTEMPTS;
    } catch (Exception $e) {
        logAppError('Password change throttle check failed', $e);
        return false;
    }
}

$successMessage = getFlash('success');
$formError = getFlash('error');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (passwordChangeThrottled($customerId)) {
        $formError = 'Too many incorrect password attempts. Please wait ' . LOGIN_WINDOW_MINUTES . ' minutes and try again.';
        http_response_code(429);
    } else {
        $v = new Validator($_POST);
        $currentPassword = $v->loginPassword('current_password');
        $newPassword = $v->newPassword('new_password');
        $v->confirmation('confirm_password', $newPassword);

        $hashStmt = $db->prepare("SELECT password FROM users WHERE id = ? AND role = 'customer'");
        $hashStmt->execute([$customerId]);
        $storedHash = (string)$hashStmt->fetchColumn();

        if (!$v->hasError('current_password')) {
            if (!password_verify($currentPassword, $storedHash)) {
                $v->addError('current_password', MSG_CURRENT_PASSWORD);
                logActivity($customerId, 'PASSWORD_CHANGE_FAILED', 'Incorrect current password entered while changing password');
            } elseif (!$v->hasError('new_password') && ($newPassword === $currentPassword || password_verify($newPassword, $storedHash))) {
                $v->addError('new_password', MSG_PASSWORD_UNCHANGED);
            }
        }

        $errors = $v->errors();
        if ($errors) {
            $formError = 'Your password was not changed. ' . (isset($errors['current_password']) && $errors['current_password'] === MSG_CURRENT_PASSWORD ? MSG_CURRENT_PASSWORD : MSG_FORM_ERRORS);
            http_response_code(isset($errors['current_password']) && $errors['current_password'] === MSG_CURRENT_PASSWORD ? 401 : 422);
        } else {
            try {
                $update = $db->prepare("UPDATE users SET password = ? WHERE id = ? AND role = 'customer'");
                $update->execute([password_hash($newPassword, PASSWORD_DEFAULT), $customerId]);
                regenerateSessionAfterLogin();
                logActivity($customerId, 'PASSWORD_CHANGED', 'Customer changed account password');
                setFlash('success', 'Your password has been changed successfully. Use your new password the next time you log in.');
                header("Location: change_password.php", true, 303);
                exit;
            } catch (Exception $e) {
                $formError = 'Your password was not changed. ' . safeErrorMessage($e, 'Password change failed');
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

$memberSince = date('F j, Y', strtotime($account['created_at']));
$profilePictureUrl = null;
$storedProfilePicture = (string)($account['profile_picture'] ?? '');
if ($storedProfilePicture !== '' && strpos($storedProfilePicture, 'assets/uploads/profile-pictures/') === 0 && strpos($storedProfilePicture, '..') === false) {
    $profileAbsolute = __DIR__ . '/../' . $storedProfilePicture;
    if (is_file($profileAbsolute)) {
        $profilePictureUrl = '../' . $storedProfilePicture;
    }
}

require_once __DIR__ . '/includes/header.php';
?>
<div class="container profile-page">
    <div class="page-head profile-page-head">
        <div>
            <span class="hero-kicker"><i class="fa-solid fa-shield-halved"></i> Account security</span>
            <h1>Change password</h1>
            <p>Choose a strong password that you don't use for other websites.</p>
        </div>
    </div>
    <div class="profile-alerts">
        <?= alertBox('success', $successMessage) ?>
        <?= alertBox('error', $formError) ?>
    </div>

    <div class="profile-layout">
        <aside class="card profile-sidebar">
            <div class="account-id profile-identity">
                <div class="profile-avatar-wrap">
                    <a href="profile.php" class="account-avatar account-avatar-button profile-avatar-link" aria-label="Open profile picture settings">
                        <?php if ($profilePictureUrl): ?>
                            <img src="<?= htmlspecialchars($profilePictureUrl) ?>" alt="">
                        <?php else: ?>
                            <i class="fa-solid fa-user" aria-hidden="true"></i>
                        <?php endif; ?>
                    </a>
                    <a href="profile.php" class="profile-avatar-camera" aria-label="Change profile picture" title="Change profile picture">
                        <i class="fa-solid fa-camera" aria-hidden="true"></i>
                    </a>
                </div>
                <div class="profile-identity-copy">
                    <h3><?= htmlspecialchars($account['full_name']) ?></h3>
                    <div class="faint profile-email"><?= htmlspecialchars($account['email']) ?></div>
                </div>
            </div>

            <div class="profile-member-since">
                <span>Member since</span>
                <strong><?= htmlspecialchars($memberSince) ?></strong>
            </div>

            <nav class="profile-tabs" aria-label="Profile sections">
                <a href="profile.php" class="profile-tab">
                    <i class="fa-solid fa-user" aria-hidden="true"></i><span>Profile</span>
                </a>
                <a href="profile.php?tab=address" class="profile-tab">
                    <i class="fa-solid fa-location-dot" aria-hidden="true"></i><span>Address</span>
                </a>
                <a href="change_password.php" class="profile-tab is-active" aria-current="page">
                    <i class="fa-solid fa-shield-halved" aria-hidden="true"></i><span>Security</span>
                </a>
            </nav>
        </aside>

        <main class="profile-main">
            <div class="account-stats profile-stats">
                <div class="account-stat"><strong><?= (int)$stats['total_orders'] ?></strong><span>Orders</span></div>
                <div class="account-stat"><strong><?= (int)$stats['open_orders'] ?></strong><span>In progress</span></div>
                <div class="account-stat"><strong><?= (int)$stats['delivered_orders'] ?></strong><span>Completed</span></div>
                <div class="account-stat"><strong><?= $reviewCount ?></strong><span>Reviews</span></div>
            </div>

            <section class="card profile-content">
                <div class="profile-panel-heading">
                    <h2>Security</h2>
                    <p>Choose a strong password that you don't use for other websites.</p>
                </div>
                <form method="POST" action="change_password.php" id="changePasswordForm" autocomplete="off">
                    <?= csrfField() ?>

                    <div class="field">
                        <label for="current_password">Current password</label>
                        <div class="input-wrap">
                            <input type="password" id="current_password" name="current_password" required autocomplete="current-password" class="input<?= invalidClass($errors, 'current_password') ?>"<?= invalidAttr($errors, 'current_password') ?>>
                            <button type="button" class="input-eye" title="Show password" aria-label="Show password" aria-controls="current_password" aria-pressed="false"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <?= fieldError($errors, 'current_password') ?>
                    </div>

                    <div class="field">
                        <label for="new_password">New password</label>
                        <div class="input-wrap">
                            <input type="password" id="new_password" name="new_password" required minlength="8" maxlength="12" data-password-strength data-password-rules="#passwordRules" data-not-match="#current_password" data-msg-password-weak="Password does not meet the security requirements." data-msg-maxlength="Password must not exceed 12 characters." autocomplete="new-password" aria-describedby="passwordRules" class="input<?= invalidClass($errors, 'new_password') ?>"<?= invalidAttr($errors, 'new_password') ?>>
                            <button type="button" class="input-eye" title="Show password" aria-label="Show password" aria-controls="new_password" aria-pressed="false"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <?= fieldError($errors, 'new_password') ?>
                        <ul class="password-rules" id="passwordRules">
                            <li data-rule="length"><i class="fa-regular fa-circle"></i> 8-12 characters</li>
                            <li data-rule="uppercase"><i class="fa-regular fa-circle"></i> At least one uppercase letter</li>
                            <li data-rule="lowercase"><i class="fa-regular fa-circle"></i> At least one lowercase letter</li>
                            <li data-rule="number"><i class="fa-regular fa-circle"></i> At least one number</li>
                            <li data-rule="symbol"><i class="fa-regular fa-circle"></i> At least one of ! @ # $ % ^ &amp; * _ -</li>
                            <li data-rule="allowed"><i class="fa-regular fa-circle"></i> Only letters, numbers, and allowed symbols</li>
                            <li data-rule="weak"><i class="fa-regular fa-circle"></i> Avoid common words, repeats, and sequences</li>
                            <li data-rule="different"><i class="fa-regular fa-circle"></i> Different from your current password</li>
                        </ul>
                    </div>

                    <div class="field">
                        <label for="confirm_password">Confirm new password</label>
                        <div class="input-wrap">
                            <input type="password" id="confirm_password" name="confirm_password" required maxlength="12" data-match="#new_password" autocomplete="new-password" class="input<?= invalidClass($errors, 'confirm_password') ?>"<?= invalidAttr($errors, 'confirm_password') ?>>
                            <button type="button" class="input-eye" title="Show password" aria-label="Show password" aria-controls="confirm_password" aria-pressed="false"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <?= fieldError($errors, 'confirm_password') ?>
                    </div>

                    <div class="btn-row profile-form-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="fa-solid fa-key"></i> Update password
                        </button>
                        <a href="profile.php" class="btn btn-secondary">
                            <i class="fa-solid fa-arrow-left"></i> Back to profile
                        </a>
                    </div>
                </form>
            </section>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
