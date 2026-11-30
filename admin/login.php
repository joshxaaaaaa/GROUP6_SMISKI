<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = sanitize($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($email) || empty($password)) {
        $error = 'Please enter both email and password.';
    } else {
        $db = getDB();
        $stmt = $db->prepare("SELECT * FROM users WHERE email = ? AND role = 'admin' AND status = 'active'");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && (password_verify($password, $user['password']) || $password === $user['password'])) {
            session_regenerate_id(true);

            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_name'] = $user['full_name'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['user_role'] = $user['role'];

            logActivity($user['id'], 'ADMIN_LOGIN', 'Admin logged in: ' . $user['email']);

            header("Location: index.php");
            exit;
        } else {
            $error = 'Invalid admin credentials.';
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
        <div class="field">
            <label for="adminEmail">Admin email</label>
            <input type="email" id="adminEmail" name="email" required placeholder="admin@admin.com" value="<?= htmlspecialchars($_POST['email'] ?? 'admin@admin.com') ?>" class="input">
        </div>

        <div class="field">
            <label for="adminPassword">Password</label>
            <div class="input-wrap">
                <input type="password" id="adminPassword" name="password" required placeholder="••••••••" value="admin123" class="input" style="padding-right:2.8rem;">
                <button type="button" class="input-eye" onclick="togglePassword('adminPassword', 'adminToggleIcon')" title="Show or hide password" aria-label="Show or hide password">
                    <i id="adminToggleIcon" class="fa-solid fa-eye"></i>
                </button>
            </div>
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
