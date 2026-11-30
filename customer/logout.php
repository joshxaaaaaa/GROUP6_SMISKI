<?php
require_once __DIR__ . '/../config/db.php';

// Log out only after the user confirmed (POST from the confirmation dialog)
$confirmed = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['confirm_logout'] ?? '') === '1';

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

if (!$confirmed) {
    // Fallback confirmation page (e.g. logout.php opened directly or JavaScript disabled)
    $cancelUrl = 'home.php';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if ($referer !== '' && parse_url($referer, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') && strpos($referer, 'logout.php') === false) {
        $cancelUrl = $referer;
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Log out - Project Smiski</title>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css">
</head>
<body>
    <main class="auth-page">
        <div class="auth-card" style="text-align:center; max-width: 400px;">
            <div class="es-icon" style="width:64px;height:64px;margin:0 auto 1rem;border-radius:50%;display:grid;place-items:center;background:var(--surface-tint);color:var(--glow-deep);font-size:1.5rem;border:1px solid var(--line);">
                <i class="fa-solid fa-right-from-bracket"></i>
            </div>
            <h1 style="font-size:1.4rem; margin-bottom: 1.4rem;">Are you sure you want to log out?</h1>
            <form method="POST" action="logout.php" style="display:flex; gap:.65rem;">
                <input type="hidden" name="confirm_logout" value="1">
                <a href="<?= htmlspecialchars($cancelUrl) ?>" class="btn btn-secondary" style="flex:1;">Cancel</a>
                <button type="submit" class="btn btn-primary" style="flex:1;">Confirm</button>
            </form>
        </div>
    </main>
</body>
</html>
    <?php
    exit;
}

$role = $_SESSION['user_role'] ?? 'customer';
$action = ($role === 'admin') ? 'ADMIN_LOGOUT' : 'CUSTOMER_LOGOUT';
logActivity($_SESSION['user_id'], $action, ucfirst($role) . ' logged out: ' . ($_SESSION['user_email'] ?? ''));

// Cart items are already saved in the database (cart_items) on every change,
// so they are restored on the next login.
// Burahin ang lahat kasama ang cart para pag naging guest, walang makikitang cart
session_unset();
session_destroy();

header("Location: index.php");
exit;
