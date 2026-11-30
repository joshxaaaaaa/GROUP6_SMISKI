<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config/db.php';

$error = '';
$prompt = $_SESSION['login_prompt'] ?? '';
unset($_SESSION['login_prompt']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = sanitize($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($email) || empty($password)) {
        $error = 'Please fill in all fields.';
    } else {
        $db = getDB();
        $stmt = $db->prepare("SELECT * FROM users WHERE email = ? AND status = 'active'");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_name'] = $user['full_name'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['user_role'] = $user['role'];
            $_SESSION['user_phone'] = $user['phone'] ?? '';
            $_SESSION['user_address'] = $user['address'] ?? '';

            if ($user['role'] === 'admin') {
                logActivity($user['id'], 'ADMIN_LOGIN', 'Admin logged in via customer login: ' . $user['email']);
                header("Location: ../admin/index.php");
                exit;
            } else {
                logActivity($user['id'], 'CUSTOMER_LOGIN', 'Customer logged in: ' . $user['email']);

                // Restore the saved cart (and merge any items added before logging in)
                unset($_SESSION['cart_synced_for']);
                syncCustomerCart();

                $redirect = $_SESSION['redirect_after_login'] ?? 'index.php';
                unset($_SESSION['redirect_after_login']);
                header("Location: $redirect");
                exit;
            }
        } else {
            $error = 'Invalid email or password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Log in - Project Smiski</title>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css">
</head>
<body>
<button type="button" class="lamp-toggle auth-theme" id="lampToggle" aria-pressed="false" title="Switch between day and Glow Mode">
    <span class="lamp-label-off">Lights on</span><span class="lamp-label-on">Lights off</span>
    <span class="lamp-track"><span class="lamp-knob"></span></span>
</button>

<main class="auth-page">
    <div class="auth-card">
        <div class="auth-head">
            <a href="index.php" title="Back to the store"><img src="../assets/ecommerce-logo.png" alt="Project Smiski logo"></a>
            <h1>Welcome back</h1>
            <p>Log in to see your cart, orders, and messages.</p>
        </div>

        <?php if ($prompt): ?>
            <div class="alert alert-info" role="status">
                <i class="fa-solid fa-circle-info"></i> <span><?= htmlspecialchars($prompt) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" action="login.php">
            <div class="field">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email" class="input" required placeholder="name@example.com" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="input-wrap">
                    <input type="password" id="password" name="password" class="input" required placeholder="••••••••">
                    <button type="button" class="input-eye" onclick="togglePassword('password', 'toggleIcon')" title="Show or hide password" aria-label="Show or hide password">
                        <i id="toggleIcon" class="fa-solid fa-eye"></i>
                    </button>
                </div>
            </div>

            <div style="display: flex; flex-direction: column; gap: .65rem; margin-top: 1.5rem;">
                <button type="submit" class="btn btn-primary btn-lg btn-block">
                    <i class="fa-solid fa-right-to-bracket"></i> Log in
                </button>
                <a href="register.php" class="btn btn-secondary btn-block">
                    <i class="fa-solid fa-user-plus"></i> Create a new account
                </a>
            </div>

            <div class="auth-links">
                <a href="forgot_password.php"><i class="fa-solid fa-key"></i> Forgot password?</a>
                <a href="../admin/login.php"><i class="fa-solid fa-user-shield"></i> Admin portal</a>
            </div>
        </form>
    </div>
</main>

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
/* Lights Off / Glow Mode (presentation only) */
(function () {
    const btn = document.getElementById('lampToggle'); if (!btn) return;
    const root = document.documentElement;
    function sync() { btn.setAttribute('aria-pressed', root.getAttribute('data-theme') === 'glow' ? 'true' : 'false'); }
    sync();
    btn.addEventListener('click', function () {
        const glow = root.getAttribute('data-theme') === 'glow';
        if (glow) { root.removeAttribute('data-theme'); } else { root.setAttribute('data-theme', 'glow'); }
        try { localStorage.setItem('smiski-theme', glow ? 'day' : 'glow'); } catch (e) {}
        sync();
    });
})();
</script>

</body>
</html>