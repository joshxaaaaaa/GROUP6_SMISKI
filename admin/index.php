<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';

if (!isAdminLoggedIn()) {
    header("Location: login.php");
    exit;
}

$db = getDB();

$productCount = $db->query("SELECT COUNT(*) FROM products")->fetchColumn();
$customerCount = $db->query("SELECT COUNT(*) FROM users WHERE role = 'customer'")->fetchColumn();
$orderCount = $db->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$auditCount = $db->query("SELECT COUNT(*) FROM activity_logs")->fetchColumn();
$messageCount = $db->query("SELECT COUNT(*) FROM contact_messages")->fetchColumn();

require_once __DIR__ . '/includes/header.php';
?>
<div class="welcome">
    <div class="w-icon"><i class="fa-solid fa-store"></i></div>
    <div>
        <h1>Welcome back, <?= htmlspecialchars($_SESSION['user_name'] ?? 'Admin') ?>!</h1>
        <p>Here's your store at a glance. Pick a section to start managing.</p>
    </div>
</div>

<div class="kpi-grid">

    <a href="inventory.php" class="kpi">
        <div class="kpi-top"><span>Inventory</span><div class="kpi-icon"><i class="fa-solid fa-boxes-stacked"></i></div></div>
        <div class="kpi-value"><?= $productCount ?> <span style="font-size:1rem;font-weight:600;color:var(--ink-faint);">items</span></div>
        <div class="kpi-note">Manage products, prices, and stock counts</div>
        <div class="kpi-link"><span>Open inventory</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="customers.php" class="kpi">
        <div class="kpi-top"><span>Customers</span><div class="kpi-icon"><i class="fa-solid fa-users"></i></div></div>
        <div class="kpi-value"><?= $customerCount ?> <span style="font-size:1rem;font-weight:600;color:var(--ink-faint);">records</span></div>
        <div class="kpi-note">View and manage registered accounts</div>
        <div class="kpi-link"><span>Open customers</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="orders.php" class="kpi">
        <div class="kpi-top"><span>Orders</span><div class="kpi-icon"><i class="fa-solid fa-receipt"></i></div></div>
        <div class="kpi-value"><?= $orderCount ?> <span style="font-size:1rem;font-weight:600;color:var(--ink-faint);">orders</span></div>
        <div class="kpi-note">Verify payments and update delivery status</div>
        <div class="kpi-link"><span>Open orders</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="reports.php" class="kpi">
        <div class="kpi-top"><span>Reports &amp; analytics</span><div class="kpi-icon"><i class="fa-solid fa-chart-line"></i></div></div>
        <div class="kpi-value" style="font-size:1.3rem;">Sales insights</div>
        <div class="kpi-note">Revenue trends, best sellers, and performance</div>
        <div class="kpi-link"><span>Open reports</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="audit.php" class="kpi">
        <div class="kpi-top"><span>Audit logs</span><div class="kpi-icon"><i class="fa-solid fa-list-check"></i></div></div>
        <div class="kpi-value"><?= $auditCount ?> <span style="font-size:1rem;font-weight:600;color:var(--ink-faint);">logs</span></div>
        <div class="kpi-note">Monitor system actions and user activity</div>
        <div class="kpi-link"><span>Open audit logs</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="messages.php" class="kpi">
        <div class="kpi-top"><span>Customer messages</span><div class="kpi-icon"><i class="fa-solid fa-comments"></i></div></div>
        <div class="kpi-value"><?= $messageCount ?> <span style="font-size:1rem;font-weight:600;color:var(--ink-faint);">messages</span></div>
        <div class="kpi-note">View and respond to Contact Us inquiries</div>
        <div class="kpi-link"><span>Open messages</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
