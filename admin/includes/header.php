<?php
require_once __DIR__ . '/../../config/db.php';

if (!isAdminLoggedIn() && basename($_SERVER['PHP_SELF']) !== 'login.php') {
    header("Location: login.php");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Portal - Project Smiski</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <script src="../assets/js/form-validation.js" defer></script>
</head>
<body>

<?php if (isAdminLoggedIn()): ?>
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
            <div class="nav-section-title">Main menu</div>

            <a href="index.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'index.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-gauge"></i> <span>Dashboard</span>
            </a>
            <a href="inventory.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'inventory.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-boxes-stacked"></i> <span>Inventory</span>
            </a>
            <a href="customers.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'customers.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-users"></i> <span>Customers</span>
            </a>
            <a href="orders.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'orders.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-receipt"></i> <span>Orders</span>
            </a>
            <a href="reviews.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'reviews.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-star-half-stroke"></i> <span>Product Reviews</span>
            </a>
            <a href="discounts.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'discounts.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-tags"></i> <span>Discounts</span>
            </a>

            <div class="nav-section-title" style="margin-top: 1.4rem;">Monitoring</div>

            <a href="reports.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'reports.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-chart-line"></i> <span>Reports &amp; Analytics</span>
            </a>
            <a href="audit.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'audit.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-list-check"></i> <span>Audit Logs</span>
            </a>
            <a href="messages.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'messages.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-comments"></i> <span>Messages</span>
            </a>
            <a href="smis.php" class="sidebar-nav-item <?= basename($_SERVER['PHP_SELF']) === 'smis.php' ? 'active' : '' ?>">
                <i class="fa-solid fa-robot"></i> <span>SMIS Chat</span>
            </a>
        </nav>

        <div class="sidebar-footer">
            <a href="../customer/index.php" target="_blank" class="sidebar-store-link">
                <i class="fa-solid fa-store"></i> <span>View customer store</span>
            </a>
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
                <button type="button" class="sidebar-toggle-btn" onclick="toggleSidebar()" title="Toggle sidebar" aria-label="Toggle sidebar">
                    <i class="fa-solid fa-bars"></i>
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
                <a href="../customer/index.php" class="topbar-store-btn" target="_blank">
                    <i class="fa-solid fa-arrow-up-right-from-square"></i> Storefront
                </a>
                <div class="topbar-user">
                    <i class="fa-solid fa-user-circle"></i>
                    <span><?= htmlspecialchars($_SESSION['user_name'] ?? 'Admin') ?></span>
                </div>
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

