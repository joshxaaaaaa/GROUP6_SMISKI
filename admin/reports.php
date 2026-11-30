<?php
require_once __DIR__ . '/../config/db.php';

if (!isAdminLoggedIn()) {
    header("Location: login.php");
    exit;
}

$db = getDB();

$totalRevenue = $db->query("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE status != 'cancelled'")->fetchColumn();
$totalOrders = $db->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$deliveredOrders = $db->query("SELECT COUNT(*) FROM orders WHERE status = 'delivered'")->fetchColumn();
$cancelledOrders = $db->query("SELECT COUNT(*) FROM orders WHERE status = 'cancelled'")->fetchColumn();
$pendingOrders = $db->query("SELECT COUNT(*) FROM orders WHERE status = 'pending'")->fetchColumn();
$processingOrders = $db->query("SELECT COUNT(*) FROM orders WHERE status = 'processing'")->fetchColumn();
$shippedOrders = $db->query("SELECT COUNT(*) FROM orders WHERE status = 'shipped'")->fetchColumn();
$totalCustomers = $db->query("SELECT COUNT(*) FROM users WHERE role = 'customer'")->fetchColumn();
$totalProducts = $db->query("SELECT COUNT(*) FROM products WHERE status = 'active'")->fetchColumn();
$lowStockCount = $db->query("SELECT COUNT(*) FROM products WHERE stock_quantity <= 10 AND status = 'active'")->fetchColumn();
$outOfStockCount = $db->query("SELECT COUNT(*) FROM products WHERE stock_quantity = 0 AND status = 'active'")->fetchColumn();
$avgOrderValue = $totalOrders > 0 ? $totalRevenue / ($totalOrders - $cancelledOrders ?: 1) : 0;

$todayRevenue = $db->query("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE DATE(created_at) = CURDATE() AND status != 'cancelled'")->fetchColumn();
$todayOrders = $db->query("SELECT COUNT(*) FROM orders WHERE DATE(created_at) = CURDATE()")->fetchColumn();
$monthRevenue = $db->query("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE()) AND status != 'cancelled'")->fetchColumn();
$monthOrders = $db->query("SELECT COUNT(*) FROM orders WHERE MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())")->fetchColumn();

$paidRevenue = $db->query("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE payment_status = 'paid' AND status != 'cancelled'")->fetchColumn();
$unpaidRevenue = $db->query("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE payment_status != 'paid' AND status != 'cancelled'")->fetchColumn();

$topProducts = $db->query("
    SELECT oi.product_name, SUM(oi.quantity) AS total_qty, SUM(oi.subtotal) AS total_sales
    FROM order_items oi
    JOIN orders o ON oi.order_id = o.id
    WHERE o.status != 'cancelled'
    GROUP BY oi.product_name
    ORDER BY total_sales DESC
    LIMIT 8
")->fetchAll();

$salesByCategory = $db->query("
    SELECT c.name AS category_name, SUM(oi.subtotal) AS total_sales, SUM(oi.quantity) AS total_qty
    FROM order_items oi
    JOIN products p ON oi.product_id = p.id
    JOIN categories c ON p.category_id = c.id
    JOIN orders o ON oi.order_id = o.id
    WHERE o.status != 'cancelled'
    GROUP BY c.name
    ORDER BY total_sales DESC
")->fetchAll();

$paymentMethods = $db->query("
    SELECT payment_method, COUNT(*) AS cnt, SUM(total_amount) AS total
    FROM orders WHERE status != 'cancelled'
    GROUP BY payment_method
    ORDER BY total DESC
")->fetchAll();

$dailySales = $db->query("
    SELECT DATE(created_at) AS sale_date, SUM(total_amount) AS daily_total, COUNT(*) AS daily_count
    FROM orders
    WHERE status != 'cancelled' AND created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
    GROUP BY DATE(created_at)
    ORDER BY sale_date ASC
")->fetchAll();

$topCustomers = $db->query("
    SELECT o.customer_name, COUNT(*) AS order_count, SUM(o.total_amount) AS total_spent
    FROM orders o
    WHERE o.status != 'cancelled'
    GROUP BY o.customer_name
    ORDER BY total_spent DESC
    LIMIT 5
")->fetchAll();

$recentOrders = $db->query("
    SELECT order_number, customer_name, total_amount, status, payment_method, created_at
    FROM orders ORDER BY id DESC LIMIT 8
")->fetchAll();

$lowStockProducts = $db->query("
    SELECT name, stock_quantity, price FROM products
    WHERE stock_quantity <= 10 AND status = 'active'
    ORDER BY stock_quantity ASC LIMIT 8
")->fetchAll();

$catColors = ['#15803d', '#166534', '#22c55e', '#4ade80', '#86efac', '#0284c7', '#6366f1', '#f59e0b'];

require_once __DIR__ . '/includes/header.php';
?>
<?php
    // Presentation-only: order status -> pill class
    $orderPill = function ($status) {
        switch ($status) {
            case 'delivered':  return 'st-delivered';
            case 'shipped':    return 'st-shipped';
            case 'cancelled':  return 'st-cancelled';
            case 'processing': return 'st-processing';
            default:           return 'st-pending';
        }
    };
?>
<div class="a-head">
    <div>
        <h1>Analytics &amp; reports</h1>
        <p>Sales performance, inventory health, and customer activity at a glance.</p>
    </div>
</div>

<!-- Top KPI cards -->
<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span>Total revenue</span><div class="kpi-icon"><i class="fa-solid fa-wallet"></i></div></div>
        <div class="kpi-value">₱<?= number_format($totalRevenue, 2) ?></div>
        <div class="kpi-note"><?= $totalOrders - $cancelledOrders ?> completed orders</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span>Today's sales</span><div class="kpi-icon"><i class="fa-solid fa-chart-line"></i></div></div>
        <div class="kpi-value">₱<?= number_format($todayRevenue, 2) ?></div>
        <div class="kpi-note"><?= $todayOrders ?> orders today</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span>This month</span><div class="kpi-icon"><i class="fa-solid fa-calendar-days"></i></div></div>
        <div class="kpi-value">₱<?= number_format($monthRevenue, 2) ?></div>
        <div class="kpi-note"><?= $monthOrders ?> orders this month</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span>Avg. order value</span><div class="kpi-icon"><i class="fa-solid fa-chart-pie"></i></div></div>
        <div class="kpi-value">₱<?= number_format($avgOrderValue, 2) ?></div>
        <div class="kpi-note"><?= $totalCustomers ?> total customers</div>
    </div>
</div>

<!-- Charts row 1 -->
<div class="a-grid cols-2 wide-left" style="margin-bottom:1.25rem;">
    <div class="a-card">
        <h3 class="a-title"><i class="fa-solid fa-chart-area"></i> Sales trend (last 30 days)</h3>
        <div class="chart-box"><canvas id="salesChart"></canvas></div>
    </div>
    <div class="a-card">
        <h3 class="a-title"><i class="fa-solid fa-circle-check"></i> Order status breakdown</h3>
        <div class="chart-box sm"><canvas id="statusChart"></canvas></div>
        <div class="legend-row">
            <span class="status-pill st-pending">Pending: <?= $pendingOrders ?></span>
            <span class="status-pill st-processing">Processing: <?= $processingOrders ?></span>
            <span class="status-pill st-shipped">Shipped: <?= $shippedOrders ?></span>
            <span class="status-pill st-delivered">Delivered: <?= $deliveredOrders ?></span>
            <span class="status-pill st-cancelled">Cancelled: <?= $cancelledOrders ?></span>
        </div>
    </div>
</div>

<!-- Products & categories -->
<div class="a-grid cols-2" style="margin-bottom:1.25rem;">
    <div class="a-card">
        <h3 class="a-title"><i class="fa-solid fa-trophy"></i> Top selling products</h3>
        <?php if (empty($topProducts)): ?>
            <p class="faint">No sales data available yet.</p>
        <?php else: ?>
            <div>
                <?php $maxSales = $topProducts[0]['total_sales'] ?? 1; ?>
                <?php foreach ($topProducts as $i => $tp): ?>
                    <div class="rank-row">
                        <div class="rank-top">
                            <span>
                                <span class="rank-n"><?= $i + 1 ?></span>
                                <?= htmlspecialchars($tp['product_name']) ?>
                            </span>
                            <b>₱<?= number_format($tp['total_sales'], 2) ?></b>
                        </div>
                        <div class="bar-track">
                            <div class="bar-fill" style="width: <?= round(($tp['total_sales'] / $maxSales) * 100) ?>%;"></div>
                        </div>
                        <div class="faint" style="font-size:.78rem; margin-top:.25rem;"><?= $tp['total_qty'] ?> units sold</div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="a-card">
        <h3 class="a-title"><i class="fa-solid fa-tags"></i> Sales by category</h3>
        <?php if (empty($salesByCategory)): ?>
            <p class="faint">No category data available yet.</p>
        <?php else: ?>
            <div class="chart-box sm"><canvas id="categoryChart"></canvas></div>
            <div>
                <?php foreach ($salesByCategory as $i => $sc): ?>
                    <div class="list-row">
                        <span>
                            <span class="dot" style="background: <?= $catColors[$i % 8] ?>;"></span>
                            <span class="cell-strong"><?= htmlspecialchars($sc['category_name']) ?></span>
                        </span>
                        <span><b>₱<?= number_format($sc['total_sales'], 2) ?></b> <span class="faint">(<?= $sc['total_qty'] ?> pcs)</span></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Payments & customers -->
<div class="a-grid cols-2" style="margin-bottom:1.25rem;">
    <div class="a-card">
        <h3 class="a-title"><i class="fa-solid fa-credit-card"></i> Payment methods</h3>
        <?php if (empty($paymentMethods)): ?>
            <p class="faint">No payment data available yet.</p>
        <?php else: ?>
            <div>
                <?php foreach ($paymentMethods as $pm): ?>
                    <div class="list-row">
                        <div>
                            <div class="cell-strong"><?= htmlspecialchars($pm['payment_method']) ?></div>
                            <div class="faint" style="font-size:.8rem;"><?= $pm['cnt'] ?> transactions</div>
                        </div>
                        <b>₱<?= number_format($pm['total'], 2) ?></b>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="mini-stats" style="margin-top:1rem;">
                <div class="mini-stat" style="background: var(--ok-bg); border-color: transparent;">
                    <span>Collected (paid)</span>
                    <b style="color: var(--ok-fg); font-size:1.2rem;">₱<?= number_format($paidRevenue, 2) ?></b>
                </div>
                <div class="mini-stat" style="background: var(--warn-bg); border-color: transparent;">
                    <span>Pending collection</span>
                    <b style="color: var(--warn-fg); font-size:1.2rem;">₱<?= number_format($unpaidRevenue, 2) ?></b>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="a-card">
        <h3 class="a-title"><i class="fa-solid fa-users"></i> Top customers</h3>
        <?php if (empty($topCustomers)): ?>
            <p class="faint">No customer data available yet.</p>
        <?php else: ?>
            <div>
                <?php foreach ($topCustomers as $i => $tc): ?>
                    <div class="list-row">
                        <div style="display:flex; align-items:center; gap:.7rem;">
                            <span class="rank-n" style="margin:0;"><?= $i + 1 ?></span>
                            <div>
                                <div class="cell-strong"><?= htmlspecialchars($tc['customer_name']) ?></div>
                                <div class="faint" style="font-size:.8rem;"><?= $tc['order_count'] ?> orders</div>
                            </div>
                        </div>
                        <b>₱<?= number_format($tc['total_spent'], 2) ?></b>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Recent orders & low stock -->
<div class="a-grid cols-2" style="margin-bottom:1.25rem;">
    <div class="a-card flush">
        <div style="padding: 1.1rem 1.35rem .4rem;">
            <h3 class="a-title" style="margin:0;"><i class="fa-solid fa-clock-rotate-left"></i> Recent orders</h3>
        </div>
        <div class="a-table-wrap" style="max-height:none;">
            <table class="a-table custom-table">
                <thead>
                    <tr>
                        <th>Order #</th>
                        <th>Customer</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentOrders as $ro): ?>
                        <tr>
                            <td class="mono"><?= htmlspecialchars($ro['order_number']) ?></td>
                            <td><?= htmlspecialchars($ro['customer_name']) ?></td>
                            <td class="num">₱<?= number_format($ro['total_amount'], 2) ?></td>
                            <td><span class="status-pill <?= $orderPill($ro['status']) ?>"><?= ucfirst($ro['status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="a-card">
        <h3 class="a-title">
            <i class="fa-solid fa-triangle-exclamation"></i> Low stock alerts
            <?php if ($lowStockCount > 0): ?>
                <span class="status-pill pill-warn" style="margin-left:auto;"><?= $lowStockCount ?> items</span>
            <?php endif; ?>
        </h3>
        <div class="mini-stats" style="margin-bottom:1rem;">
            <div class="mini-stat"><b style="color: var(--bad-fg);"><?= $outOfStockCount ?></b><span>Out of stock</span></div>
            <div class="mini-stat"><b style="color: var(--warn-fg);"><?= $lowStockCount ?></b><span>Low stock (≤10)</span></div>
        </div>
        <?php if (empty($lowStockProducts)): ?>
            <p class="faint"><i class="fa-solid fa-check-circle" style="color: var(--glow-deep);"></i> All products are well-stocked!</p>
        <?php else: ?>
            <div>
                <?php foreach ($lowStockProducts as $lsp): ?>
                    <div class="list-row <?= $lsp['stock_quantity'] == 0 ? 'bad' : 'warn' ?>">
                        <div>
                            <div class="cell-strong"><?= htmlspecialchars($lsp['name']) ?></div>
                            <div class="faint" style="font-size:.8rem;">₱<?= number_format($lsp['price'], 2) ?></div>
                        </div>
                        <span class="status-pill <?= $lsp['stock_quantity'] == 0 ? 'pill-bad' : 'pill-warn' ?>">
                            <?= $lsp['stock_quantity'] == 0 ? 'OUT OF STOCK' : $lsp['stock_quantity'] . ' left' ?>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Quick summary -->
<div class="a-card">
    <h3 class="a-title"><i class="fa-solid fa-clipboard-list"></i> Quick summary</h3>
    <div class="mini-stats">
        <div class="mini-stat"><b><?= $totalOrders ?></b><span>Total orders</span></div>
        <div class="mini-stat"><b><?= $deliveredOrders ?></b><span>Delivered</span></div>
        <div class="mini-stat"><b><?= $cancelledOrders ?></b><span>Cancelled</span></div>
        <div class="mini-stat"><b><?= $totalCustomers ?></b><span>Customers</span></div>
        <div class="mini-stat"><b><?= $totalProducts ?></b><span>Active products</span></div>
        <div class="mini-stat"><b><?= $lowStockCount ?></b><span>Low stock items</span></div>
    </div>
</div>

<!-- Chart.js CDN -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    // Sales Trend Chart (Last 30 Days)
    const dailySalesData = <?= json_encode($dailySales) ?>;
    const salesCtx = document.getElementById('salesChart').getContext('2d');
    new Chart(salesCtx, {
        type: 'line',
        data: {
            labels: dailySalesData.map(item => item.sale_date),
            datasets: [{
                label: 'Daily Sales (₱)',
                data: dailySalesData.map(item => item.daily_total),
                borderColor: '#3F9B2B',
                backgroundColor: 'rgba(126, 217, 87, 0.18)',
                borderWidth: 3,
                fill: true,
                tension: 0.35,
                pointBackgroundColor: '#3F9B2B',
                pointBorderColor: '#ffffff',
                pointBorderWidth: 2,
                pointRadius: 4,
                pointHoverRadius: 6
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false }
            },
            scales: {
                x: {
                    grid: { color: '#E4E1D6' },
                    ticks: { color: '#7C847E', font: { size: 10 } }
                },
                y: {
                    grid: { color: '#E4E1D6' },
                    ticks: { color: '#7C847E', font: { size: 10 } }
                }
            }
        }
    });

    // Order Status Doughnut Chart
    const statusCtx = document.getElementById('statusChart').getContext('2d');
    new Chart(statusCtx, {
        type: 'doughnut',
        data: {
            labels: ['Pending', 'Processing', 'Shipped', 'Delivered', 'Cancelled'],
            datasets: [{
                data: [
                    <?= $pendingOrders ?>, 
                    <?= $processingOrders ?>, 
                    <?= $shippedOrders ?>, 
                    <?= $deliveredOrders ?>, 
                    <?= $cancelledOrders ?>
                ],
                backgroundColor: ['#F2C94C', '#6EB4E6', '#A78BFA', '#7ED957', '#F28B82'],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false }
            },
            cutout: '70%'
        }
    });

    // Category Sales Pie/Doughnut Chart
    const categoryData = <?= json_encode($salesByCategory) ?>;
    const catColors = <?= json_encode($catColors) ?>;
    if (categoryData.length > 0) {
        const catCtx = document.getElementById('categoryChart').getContext('2d');
        new Chart(catCtx, {
            type: 'doughnut',
            data: {
                labels: categoryData.map(item => item.category_name),
                datasets: [{
                    data: categoryData.map(item => item.total_sales),
                    backgroundColor: catColors,
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false }
                },
                cutout: '65%'
            }
        });
    }
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
