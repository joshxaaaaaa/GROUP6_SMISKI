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

$accountStmt = $db->prepare("SELECT id, status FROM users WHERE id = ? AND role = 'customer'");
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

require_once __DIR__ . '/includes/header.php';
?>
<div class="container narrow">

    <div class="page-head" style="margin-bottom: 1rem;">
        <div>
            <span class="hero-kicker"><i class="fa-solid fa-shield-halved"></i> Account security</span>
            <h1>Change password</h1>
            <p>Choose a strong password that you don't use for other websites.</p>
        </div>
    </div>
    <?php require __DIR__ . '/includes/account_nav.php'; ?>

    <div style="margin-top: 1.25rem;">
        <?= alertBox('success', $successMessage) ?>
        <?= alertBox('error', $formError) ?>
    </div>

    <section class="card" style="max-width: 560px; margin: 0 auto;">
        <form method="POST" action="change_password.php" id="changePasswordForm" autocomplete="off">
            <?= csrfField() ?>

            <div class="field">
                <label for="current_password">Current password</label>
                <div class="input-wrap">
                    <input type="password" id="current_password" name="current_password" required autocomplete="current-password" class="input<?= invalidClass($errors, 'current_password') ?>"<?= invalidAttr($errors, 'current_password') ?>>
                    <button type="button" class="input-eye" onclick="togglePassword('current_password', 'currentIcon')" title="Show or hide password" aria-label="Show or hide password"><i id="currentIcon" class="fa-solid fa-eye"></i></button>
                </div>
                <?= fieldError($errors, 'current_password') ?>
            </div>

            <div class="field">
                <label for="new_password">New password</label>
                <div class="input-wrap">
                    <input type="password" id="new_password" name="new_password" required minlength="8" maxlength="72" data-password-strength data-not-match="#current_password" autocomplete="new-password" aria-describedby="passwordRules" class="input<?= invalidClass($errors, 'new_password') ?>"<?= invalidAttr($errors, 'new_password') ?>>
                    <button type="button" class="input-eye" onclick="togglePassword('new_password', 'newIcon')" title="Show or hide password" aria-label="Show or hide password"><i id="newIcon" class="fa-solid fa-eye"></i></button>
                </div>
                <?= fieldError($errors, 'new_password') ?>
                <ul class="password-rules" id="passwordRules">
                    <li data-rule="length"><i class="fa-regular fa-circle"></i> At least 8 characters</li>
                    <li data-rule="letter"><i class="fa-regular fa-circle"></i> At least one letter</li>
                    <li data-rule="number"><i class="fa-regular fa-circle"></i> At least one number</li>
                    <li data-rule="different"><i class="fa-regular fa-circle"></i> Different from your current password</li>
                </ul>
            </div>

            <div class="field">
                <label for="confirm_password">Confirm new password</label>
                <div class="input-wrap">
                    <input type="password" id="confirm_password" name="confirm_password" required maxlength="72" data-match="#new_password" autocomplete="new-password" class="input<?= invalidClass($errors, 'confirm_password') ?>"<?= invalidAttr($errors, 'confirm_password') ?>>
                    <button type="button" class="input-eye" onclick="togglePassword('confirm_password', 'confirmIcon')" title="Show or hide password" aria-label="Show or hide password"><i id="confirmIcon" class="fa-solid fa-eye"></i></button>
                </div>
                <?= fieldError($errors, 'confirm_password') ?>
            </div>

            <div class="btn-row">
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-key"></i> Update password
                </button>
                <a href="profile.php" class="btn btn-secondary">
                    <i class="fa-solid fa-arrow-left"></i> Back to profile
                </a>
            </div>
        </form>
    </section>
</div>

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
    const current = document.getElementById('current_password');
    const next = document.getElementById('new_password');
    const rules = {
        length: value => value.length >= 8,
        letter: value => /[A-Za-z]/.test(value),
        number: value => /[0-9]/.test(value),
        different: value => value !== '' && value !== current.value
    };
    function updateRules() {
        document.querySelectorAll('#passwordRules li').forEach(item => {
            const met = rules[item.dataset.rule](next.value);
            item.classList.toggle('met', met);
            item.querySelector('i').className = met ? 'fa-solid fa-circle-check' : 'fa-regular fa-circle';
        });
    }
    next.addEventListener('input', updateRules);
    current.addEventListener('input', updateRules);
    updateRules();
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
