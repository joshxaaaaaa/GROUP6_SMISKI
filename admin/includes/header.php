<?php
require_once __DIR__ . '/../../config/db.php';

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
if (($pageShell ?? '') === 'standalone') {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <script>
        (function () {
            try {
                if (localStorage.getItem('smiski-theme') === 'glow') {
                    document.documentElement.setAttribute('data-theme', 'glow');
                }
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/aqua-motion.css') ?>">
    <script src="../assets/js/aqua-motion.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/aqua-motion.js') ?>" defer></script>
<?php
    return;
}
requireAdminAccess();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/admin.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/admin.css') ?>">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-aqua.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/admin-aqua.css') ?>">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/aqua-motion.css') ?>">
    <script>
        (function () {
            try {
                if (localStorage.getItem('smiski-theme') === 'glow') {
                    document.documentElement.setAttribute('data-theme', 'glow');
                }
            } catch (e) {}
        })();
    </script>
    <script src="../assets/js/aqua-motion.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/aqua-motion.js') ?>" defer></script>
    <script src="../assets/js/form-validation.js" defer></script>
</head>
<body>

<?php if (isAdminLoggedIn()): ?>
<?php
$adminCurrentPage = basename($_SERVER['PHP_SELF']);
$adminNavCounts = ['inventory' => 0, 'customers' => 0, 'orders' => 0, 'reviews' => 0, 'messages' => 0];
$adminNavQueries = [
    'inventory' => "SELECT COUNT(*) FROM products WHERE stock_quantity <= 10 AND status = 'active'",
    'customers' => "SELECT COUNT(*) FROM users WHERE role = 'customer'",
    'orders' => "SELECT COUNT(*) FROM orders WHERE status = 'pending'",
    'reviews' => "SELECT COUNT(*) FROM product_reviews WHERE status = 'pending'",
    'messages' => "SELECT COUNT(*) FROM contact_messages WHERE is_read = 0",
];
$adminNavTitles = [
    'inventory' => 'Active products low on stock',
    'customers' => 'Customer accounts',
    'orders' => 'Orders awaiting action',
    'reviews' => 'Reviews awaiting moderation',
    'messages' => 'Unread messages',
];
foreach ($adminNavQueries as $adminNavKey => $adminNavSql) {
    try {
        $adminNavCounts[$adminNavKey] = (int)getDB()->query($adminNavSql)->fetchColumn();
    } catch (Throwable $adminNavError) {
        $adminNavCounts[$adminNavKey] = 0;
    }
}
$adminNewCounts = adminNewCounts((int)$_SESSION['user_id']);
$adminNewLabels = ['orders' => 'new order', 'reviews' => 'new review', 'messages' => 'new message'];
$adminHasNew = array_sum($adminNewCounts) > 0;
$adminNavItem = function ($file, $icon, $label, $countKey = null) use ($adminCurrentPage, $adminNavCounts, $adminNavTitles, $adminNewCounts, $adminNewLabels) {
    $isCurrent = $adminCurrentPage === $file;
    $html = '<a href="' . $file . '" class="sidebar-nav-item' . ($isCurrent ? ' active' : '') . '"' . ($isCurrent ? ' aria-current="page"' : '') . '>';
    $html .= '<i class="fa-solid ' . $icon . '" aria-hidden="true"></i> <span class="nav-label">' . $label . '</span>';
    $newCount = $countKey !== null ? (int)($adminNewCounts[$countKey] ?? 0) : 0;
    if ($newCount > 0) {
        $html .= newItemDot($newCount . ' ' . $adminNewLabels[$countKey] . ($newCount === 1 ? '' : 's') . ' since your last visit');
    }
    if ($countKey !== null && ($adminNavCounts[$countKey] ?? 0) > 0) {
        $count = (int)$adminNavCounts[$countKey];
        $html .= '<span class="nav-count" title="' . htmlspecialchars($adminNavTitles[$countKey]) . '"><span class="sr-only">' . htmlspecialchars($adminNavTitles[$countKey]) . ': </span>' . ($count > 99 ? '99+' : $count) . '</span>';
    }
    return $html . '</a>';
};
?>
<div class="admin-wrapper">

    <aside class="admin-sidebar" id="adminSidebar">
        <div class="sidebar-header">
            <a href="index.php" class="admin-brand">
                <img src="../assets/ecommerce-logo.png" alt="Logo" style="height: 36px; width: 36px; object-fit: contain;">
                <div class="brand-text">
                    <span class="brand-title">Admin Portal</span>
                    <span class="brand-sub">Project Smiski</span>
                </div>
            </a>
        </div>

        <nav class="sidebar-nav" aria-label="Admin">
            <?= $adminNavItem('index.php', 'fa-gauge', 'Dashboard') ?>
            <?= $adminNavItem('inventory.php', 'fa-boxes-stacked', 'Inventory', 'inventory') ?>
            <?= $adminNavItem('customers.php', 'fa-users', 'Customers', 'customers') ?>
            <?= $adminNavItem('orders.php', 'fa-receipt', 'Orders', 'orders') ?>
            <?= $adminNavItem('reviews.php', 'fa-star-half-stroke', 'Product Reviews', 'reviews') ?>
            <?= $adminNavItem('discounts.php', 'fa-tags', 'Discounts') ?>
            <?= $adminNavItem('reports.php', 'fa-chart-line', 'Reports &amp; Analytics') ?>
            <?= $adminNavItem('audit.php', 'fa-list-check', 'Audit Logs') ?>
            <?= $adminNavItem('messages.php', 'fa-comments', 'Messages', 'messages') ?>
            <?= $adminNavItem('smis.php', 'fa-robot', 'SMIS Chat') ?>
        </nav>

        <div class="sidebar-footer">
            <div class="user-info-box">
                <div class="user-avatar"><i class="fa-solid fa-user-gear"></i></div>
                <div class="user-details">
                    <span class="user-name"><?= htmlspecialchars($_SESSION['user_name'] ?? 'Admin') ?></span>
                    <span class="user-role">Administrator</span>
                </div>
            </div>
            <a href="logout.php" class="btn-sidebar-logout" onclick="return openLogoutConfirm(event)">
                <i class="fa-solid fa-right-from-bracket"></i> <span>Log out</span>
            </a>
        </div>
    </aside>
    <div class="admin-scrim" id="adminScrim" hidden></div>

    <div class="logout-confirm-overlay" id="logoutConfirmModal" role="dialog" aria-modal="true" aria-labelledby="logoutConfirmTitle" onclick="if (event.target === this) closeLogoutConfirm()">
        <div class="logout-confirm-card">
            <i class="fa-solid fa-right-from-bracket" style="font-size: 1.8rem; color: var(--glow-deep); margin-bottom: 0.85rem;"></i>
            <h3 id="logoutConfirmTitle">Are you sure you want to log out?</h3>
            <form method="POST" action="logout.php" class="logout-confirm-actions">
                <?= csrfField() ?>
                <input type="hidden" name="confirm_logout" value="1">
                <button type="button" class="logout-confirm-cancel" onclick="closeLogoutConfirm()">Cancel</button>
                <button type="submit" class="logout-confirm-ok">Confirm</button>
            </form>
        </div>
    </div>
    <script>
    function openLogoutConfirm(e) {
        const modal = document.getElementById('logoutConfirmModal');
        if (!modal) return true;
        if (e) e.preventDefault();
        modal.classList.add('active');
        return false;
    }
    function closeLogoutConfirm() {
        const modal = document.getElementById('logoutConfirmModal');
        if (modal) modal.classList.remove('active');
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeLogoutConfirm();
    });
    </script>


    <div class="admin-main">
        <header class="admin-topbar">
            <div class="topbar-left">
                <button type="button" class="sidebar-toggle-btn" onclick="toggleSidebar()" title="Menu" aria-label="Open menu" aria-controls="adminSidebar" aria-expanded="false">
                    <i class="fa-solid fa-bars"></i>
                    <?php if ($adminHasNew): ?><?= newItemDot('New orders, reviews or messages') ?><?php endif; ?>
                </button>
                <div class="topbar-page-title">
                    <h2>
                        <?php
                        $page = basename($_SERVER['PHP_SELF']);
                        switch ($page) {
                            case 'reports.php': echo '<i class="fa-solid fa-chart-line"></i> Reports &amp; Analytics'; break;
                            case 'inventory.php': echo '<i class="fa-solid fa-boxes-stacked"></i> Inventory'; break;
                            case 'customers.php': echo '<i class="fa-solid fa-users"></i> Customer Accounts'; break;
                            case 'customer_consents.php': echo '<i class="fa-solid fa-file-shield"></i> Consent History'; break;
                            case 'orders.php': echo '<i class="fa-solid fa-receipt"></i> Orders'; break;
                            case 'audit.php': echo '<i class="fa-solid fa-list-check"></i> Audit Logs'; break;
                            case 'messages.php': echo '<i class="fa-solid fa-comments"></i> Customer Inquiries'; break;
                            case 'reviews.php': echo '<i class="fa-solid fa-star-half-stroke"></i> Product Review Management'; break;
                            case 'discounts.php': echo '<i class="fa-solid fa-tags"></i> Discount Management'; break;
                            case 'smis.php': echo '<i class="fa-solid fa-robot"></i> SMIS Chat Assistant'; break;
                            default: echo '<i class="fa-solid fa-gauge"></i> Dashboard'; break;
                        }
                        ?>
                    </h2>
                </div>
            </div>

            <div class="topbar-actions">
                <a href="../customer/index.php" class="topbar-store-btn" target="_blank" rel="noopener noreferrer">
                    <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> <span>View store</span>
                </a>
            </div>
        </header>

        <div class="admin-content">
<?php
    $adminFlashSuccess = getFlash('success');
    $adminFlashError = getFlash('error');
    if ($adminFlashSuccess !== '' || $adminFlashError !== ''):
?>
            <div class="admin-flash">
                <?= alertBox('success', $adminFlashSuccess) ?>
                <?= alertBox('error', $adminFlashError) ?>
            </div>
<?php endif; ?>
<?php else: ?>
<div class="admin-main-login">
<?php endif; ?>

