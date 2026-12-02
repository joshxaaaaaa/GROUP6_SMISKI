<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

if (isAdminLoggedIn()) {
    header("Location: index.php");
    exit;
}

$error = getFlash('error');
$errors = [];
$old = ['email' => 'admin@admin.com'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $email = $v->email('email');
    $password = $v->loginPassword('password');
    $errors = $v->errors();
    $old = ['email' => $email];

    if (isLoginThrottled()) {
        $error = msgLoginThrottled();
        $errors = [];
        http_response_code(429);
    } elseif ($errors) {
        $error = MSG_FORM_ERRORS;
        http_response_code(422);
    } else {
        $db = getDB();
        $stmt = $db->prepare("SELECT * FROM users WHERE email = ? AND role = 'admin' AND status = 'active'");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        $isHashed = $user && password_get_info($user['password'])['algo'] !== null && password_get_info($user['password'])['algo'] !== 0;
        $valid = $user && ($isHashed
            ? password_verify($password, $user['password'])
            : hash_equals((string)$user['password'], $password));

        if ($valid) {
            if (!$isHashed || password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }
            regenerateSessionAfterLogin();

            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_name'] = $user['full_name'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['user_role'] = $user['role'];

            logActivity($user['id'], 'ADMIN_LOGIN', 'Admin logged in: ' . $user['email']);

            setFlash('success', 'Welcome back, ' . $user['full_name'] . '!');
            header("Location: index.php", true, 303);
            exit;
        } else {
            recordFailedLogin($email, 'admin');
            $error = MSG_LOGIN_FAILED;
            http_response_code(401);
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>
<div class="login-card">
    <div class="login-head">
        <div class="l-icon"><i class="fa-solid fa-user-shield"></i></div>
        <h1>Admin login</h1>
        <p>Access the administrative portal.</p>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <form method="POST" action="login.php">
        <?= csrfField() ?>
        <div class="field">
            <label for="adminEmail">Admin email</label>
            <input type="email" id="adminEmail" name="email" required maxlength="100" autocomplete="username" placeholder="admin@admin.com" value="<?= oldValue($old, 'email') ?>" class="input<?= invalidClass($errors, 'email') ?>"<?= invalidAttr($errors, 'email') ?>>
            <?= fieldError($errors, 'email') ?>
        </div>

        <div class="field">
            <label for="adminPassword">Password</label>
            <div class="input-wrap">
                <input type="password" id="adminPassword" name="password" required autocomplete="current-password" placeholder="••••••••" class="input<?= invalidClass($errors, 'password') ?>"<?= invalidAttr($errors, 'password') ?> style="padding-right:2.8rem;">
                <button type="button" class="input-eye" onclick="togglePassword('adminPassword', 'adminToggleIcon')" title="Show or hide password" aria-label="Show or hide password">
                    <i id="adminToggleIcon" class="fa-solid fa-eye"></i>
                </button>
            </div>
            <?= fieldError($errors, 'password') ?>
        </div>

        <button type="submit" class="btn btn-primary btn-block btn-lg" style="margin-top:.5rem;">
            <i class="fa-solid fa-right-to-bracket"></i> Log in to dashboard
        </button>
    </form>

    <div class="login-links">
        <a href="../customer/login.php"><i class="fa-solid fa-arrow-left"></i> Back to store login</a>
        <span class="faint">|</span>
        <a href="../customer/index.php"><i class="fa-solid fa-store"></i> Storefront</a>
    </div>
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
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
