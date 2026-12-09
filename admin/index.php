<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

requireAdminAccess();

$db = getDB();

$productCount = $db->query("SELECT COUNT(*) FROM products")->fetchColumn();
$customerCount = $db->query("SELECT COUNT(*) FROM users WHERE role = 'customer'")->fetchColumn();
$orderCount = $db->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$messageCount = $db->query("SELECT COUNT(*) FROM contact_messages")->fetchColumn();

$recentOrders = [];
$lowStock = [];
try {
    $recentOrders = $db->query("SELECT id, order_number, customer_name, total_amount, status, created_at FROM orders ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $recentOrders = [];
}
try {
    $lowStock = $db->query("SELECT id, name, stock_quantity FROM products WHERE status = 'active' AND stock_quantity <= 10 ORDER BY stock_quantity ASC, id ASC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $lowStock = [];
}
$dashOrderPill = function ($status) {
    switch ($status) {
        case 'processing': return 'st-processing';
        case 'shipped': return 'st-shipped';
        case 'delivered': return 'st-delivered';
        case 'cancelled': return 'st-cancelled';
        default: return 'st-pending';
    }
};

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="a-head">
    <div>
        <h1>Welcome back, <?= htmlspecialchars($_SESSION['user_name'] ?? 'Admin') ?>!</h1>
        <p>Here's your store at a glance.</p>
    </div>
</div>

<div class="kpi-grid dash-cards">
    <a href="inventory.php" class="kpi">
        <div class="kpi-top"><span>Inventory</span><div class="kpi-icon"><i class="fa-solid fa-boxes-stacked"></i></div></div>
        <div class="kpi-value"><?= (int)$productCount ?></div>
        <div class="kpi-note">Products, prices and stock counts</div>
        <div class="kpi-link"><span>Open inventory</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="customers.php" class="kpi">
        <div class="kpi-top"><span>Customers</span><div class="kpi-icon"><i class="fa-solid fa-users"></i></div></div>
        <div class="kpi-value"><?= (int)$customerCount ?></div>
        <div class="kpi-note">Registered customer accounts</div>
        <div class="kpi-link"><span>Open customers</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="orders.php" class="kpi">
        <div class="kpi-top"><span>Orders</span><div class="kpi-icon"><i class="fa-solid fa-receipt"></i></div></div>
        <div class="kpi-value"><?= (int)$orderCount ?></div>
        <div class="kpi-note">Verify payments and update delivery</div>
        <div class="kpi-link"><span>Open orders</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="reports.php" class="kpi">
        <div class="kpi-top"><span>Reports</span><div class="kpi-icon"><i class="fa-solid fa-chart-line"></i></div></div>
        <div class="kpi-value">Sales</div>
        <div class="kpi-note">Revenue trends and best sellers</div>
        <div class="kpi-link"><span>Open reports</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>

    <a href="messages.php" class="kpi">
        <div class="kpi-top"><span>Messages</span><div class="kpi-icon"><i class="fa-solid fa-comments"></i></div></div>
        <div class="kpi-value"><?= (int)$messageCount ?></div>
        <div class="kpi-note">Customer inquiries to answer</div>
        <div class="kpi-link"><span>Open messages</span><i class="fa-solid fa-arrow-right"></i></div>
    </a>
</div>

<div class="a-grid cols-2 dash-lists">
    <section class="a-card flush" aria-labelledby="recentOrdersTitle">
        <div class="dash-list-head">
            <h2 id="recentOrdersTitle">Recent orders</h2>
            <a href="orders.php" class="dash-list-link">View all</a>
        </div>
        <?php if (empty($recentOrders)): ?>
            <div class="dash-empty">
                <span class="empty-ico"><i class="fa-regular fa-folder-open" aria-hidden="true"></i></span>
                <span class="empty-text">No orders yet</span>
            </div>
        <?php else: ?>
            <ul class="dash-list">
                <?php foreach ($recentOrders as $o): ?>
                    <li>
                        <div class="dash-list-main">
                            <span class="cell-strong mono"><?= htmlspecialchars($o['order_number']) ?></span>
                            <span class="sub"><?= htmlspecialchars($o['customer_name']) ?> &middot; <?= date('M d, Y', strtotime($o['created_at'])) ?></span>
                        </div>
                        <div class="dash-list-side">
                            <span class="cell-strong">&#8369;<?= number_format((float)$o['total_amount'], 2) ?></span>
                            <span class="status-pill <?= $dashOrderPill($o['status']) ?>"><?= htmlspecialchars(ucfirst($o['status'])) ?></span>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="a-card flush" aria-labelledby="lowStockTitle">
        <div class="dash-list-head">
            <h2 id="lowStockTitle">Low stock</h2>
            <a href="inventory.php" class="dash-list-link">View inventory</a>
        </div>
        <?php if (empty($lowStock)): ?>
            <div class="dash-empty">
                <span class="empty-ico"><i class="fa-regular fa-circle-check" aria-hidden="true"></i></span>
                <span class="empty-text">All products are well stocked</span>
            </div>
        <?php else: ?>
            <ul class="dash-list">
                <?php foreach ($lowStock as $p): ?>
                    <?php $sq = (int)$p['stock_quantity']; ?>
                    <li>
                        <div class="dash-list-main">
                            <span class="cell-strong"><?= htmlspecialchars($p['name']) ?></span>
                        </div>
                        <div class="dash-list-side">
                            <span class="status-pill <?= $sq <= 0 ? 'pill-bad' : 'pill-warn' ?>"><?= $sq ?> <?= $sq === 1 ? 'unit' : 'units' ?></span>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
