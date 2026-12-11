<?php
require_once __DIR__ . '/../config/db.php';

requireAdminAccess();

$getString = function ($key, $default) {
    if (!isset($_GET[$key])) {
        return $default;
    }

    return is_string($_GET[$key]) ? $_GET[$key] : '';
};

$period = $getString('period', 'day');
$today = date('Y-m-d');
$day = $getString('day', $today);
$month = $getString('month', date('Y-m'));
$startDate = $getString('start_date', $today);
$endDate = $getString('end_date', $today);
$validOrderStatuses = ['pending', 'processing', 'shipped', 'delivered', 'cancelled'];
$requestedStatus = $getString('status', 'all');
$validStatusFilter = in_array($requestedStatus, array_merge(['all'], $validOrderStatuses), true);
$statusFilter = $validStatusFilter ? $requestedStatus : 'all';
$error = '';

$isValidDate = function ($value, $format) {
    if (!is_string($value) || $value === '') {
        return false;
    }

    $date = DateTime::createFromFormat('!' . $format, $value);
    $dateErrors = DateTime::getLastErrors();

    return $date !== false
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        && $date->format($format) === $value;
};

if (isset($_GET['export'])) {
    if (!$validStatusFilter) {
        http_response_code(422);
        $error = 'Choose a valid order status.';
    } elseif ($period === 'day' && $isValidDate($day, 'Y-m-d')) {
        $from = new DateTimeImmutable($day);
        $until = $from->modify('+1 day');
    } elseif ($period === 'month' && $isValidDate($month, 'Y-m')) {
        $from = new DateTimeImmutable($month . '-01');
        $until = $from->modify('+1 month');
    } elseif (
        $period === 'range'
        && $isValidDate($startDate, 'Y-m-d')
        && $isValidDate($endDate, 'Y-m-d')
        && $startDate <= $endDate
    ) {
        $from = new DateTimeImmutable($startDate);
        $until = (new DateTimeImmutable($endDate))->modify('+1 day');
    } else {
        http_response_code(422);
        $error = 'Choose a valid day, month, or date range. The start date must not be after the end date.';
    }

    if ($error === '') {
        require_once __DIR__ . '/../vendor/autoload.php';

        $where = 'o.created_at >= ? AND o.created_at < ?';
        $params = [
            $from->format('Y-m-d H:i:s'),
            $until->format('Y-m-d H:i:s')
        ];
        if ($statusFilter !== 'all') {
            $where .= ' AND o.status = ?';
            $params[] = $statusFilter;
        }

        $db = getDB();
        $stmt = $db->prepare("
            SELECT o.id, o.order_number, o.created_at, o.customer_name, u.email,
                   o.phone, o.delivery_address, o.subtotal, o.discount_type,
                   o.discount_amount, o.shipping_cost, o.tax_amount, o.total_amount,
                   o.payment_method, o.payment_status, o.status,
                   oi.product_name, oi.quantity
            FROM orders o
            INNER JOIN users u ON u.id = o.customer_id
            LEFT JOIN order_items oi ON oi.order_id = o.id
            WHERE $where
            ORDER BY o.id ASC, oi.id ASC
        ");
        $stmt->execute($params);

        $csv = \League\Csv\Writer::createFromString();
        $csv->insertOne([
            'Order Number',
            'Order Date',
            'Customer Name',
            'Customer Email',
            'Customer Phone',
            'Delivery Address',
            'Purchased Products',
            'Product Quantities',
            'Subtotal',
            'Discount Type',
            'Discount Amount',
            'Shipping Cost',
            'Tax Amount',
            'Total Amount',
            'Payment Method',
            'Payment Status',
            'Order Status',
        ]);

        $safeCsvText = function ($value) {
            $value = (string)$value;
            return preg_match('/^[\x00-\x20]*[=+\-@]/', $value)
                ? "'" . $value
                : $value;
        };

        $writeOrder = function ($order, array $productNames, array $productQuantities) use ($csv, $safeCsvText) {
            $row = [
                $order['order_number'],
                $order['created_at'],
                $order['customer_name'],
                $order['email'],
                $order['phone'],
                $order['delivery_address'],
                implode(' | ', $productNames),
                implode(' | ', $productQuantities),
                $order['subtotal'],
                $order['discount_type'],
                $order['discount_amount'],
                $order['shipping_cost'],
                $order['tax_amount'],
                $order['total_amount'],
                $order['payment_method'],
                $order['payment_status'],
                $order['status']
            ];
            foreach ([0, 2, 3, 4, 5, 6, 9, 14, 15, 16] as $textColumn) {
                $row[$textColumn] = $safeCsvText($row[$textColumn] ?? '');
            }
            $csv->insertOne($row);
        };

        $currentOrderId = null;
        $currentOrder = null;
        $productNames = [];
        $productQuantities = [];
        while ($record = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $recordOrderId = (int)$record['id'];
            if ($currentOrderId !== $recordOrderId) {
                if ($currentOrder !== null) {
                    $writeOrder($currentOrder, $productNames, $productQuantities);
                }
                $currentOrderId = $recordOrderId;
                $currentOrder = $record;
                $productNames = [];
                $productQuantities = [];
            }

            if ($record['product_name'] !== null) {
                $productNames[] = (string)$record['product_name'];
                $productQuantities[] = (string)(int)$record['quantity'];
            }
        }
        if ($currentOrder !== null) {
            $writeOrder($currentOrder, $productNames, $productQuantities);
        }

        $filePeriod = $period === 'day'
            ? $day
            : ($period === 'month' ? $month : $startDate . '-to-' . $endDate);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="orders-' . $filePeriod . '-' . $statusFilter . '.csv"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo "\xEF\xBB\xBF" . $csv->toString();
        exit;
    }
}

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="a-head">
    <div>
        <h1>Export orders</h1>
        <p>Choose a day, month, or custom date range for the CSV export.</p>
    </div>
    <a class="btn btn-secondary aqua-back-button" href="reports.php"><i class="fa-solid fa-arrow-left"></i> Back to reports</a>
</div>

<div class="a-card" style="max-width:680px;">
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="get" action="export_report.php">
        <div class="field">
            <label for="period">Date filter</label>
            <select class="input" id="period" name="period">
                <option value="day" <?= $period === 'day' ? 'selected' : '' ?>>Specific day</option>
                <option value="month" <?= $period === 'month' ? 'selected' : '' ?>>Month</option>
                <option value="range" <?= $period === 'range' ? 'selected' : '' ?>>Custom date range</option>
            </select>
        </div>
        <div class="field" data-period="day">
            <label for="day">Day</label>
            <input class="input" type="date" id="day" name="day" value="<?= htmlspecialchars($day, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="field" data-period="month">
            <label for="month">Month</label>
            <input class="input" type="month" id="month" name="month" value="<?= htmlspecialchars($month, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div data-period="range" style="display:flex;gap:.8rem;flex-wrap:wrap;">
            <div class="field" style="flex:1;min-width:200px;">
                <label for="start_date">From</label>
                <input class="input" type="date" id="start_date" name="start_date" value="<?= htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="field" style="flex:1;min-width:200px;">
                <label for="end_date">Through</label>
                <input class="input" type="date" id="end_date" name="end_date" value="<?= htmlspecialchars($endDate, ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>
        <div class="field">
            <label for="status">Order status</label>
            <select class="input" id="status" name="status">
                <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All statuses</option>
                <?php foreach ($validOrderStatuses as $orderStatus): ?>
                    <option value="<?= htmlspecialchars($orderStatus, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $orderStatus ? 'selected' : '' ?>>
                        <?= htmlspecialchars(ucfirst($orderStatus), ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-primary" name="export" value="1">
            <i class="fa-solid fa-file-csv"></i> Export Orders CSV
        </button>
    </form>
</div>
<script>
(function () {
    const period = document.getElementById('period');
    const groups = document.querySelectorAll('[data-period]');
    function syncFields() {
        groups.forEach(function (group) {
            const active = group.getAttribute('data-period') === period.value;
            group.hidden = !active;
            group.style.display = active
                ? (group.getAttribute('data-period') === 'range' ? 'flex' : '')
                : 'none';
            group.querySelectorAll('input').forEach(function (input) {
                input.disabled = !active;
                input.required = active;
            });
        });
    }
    period.addEventListener('change', syncFields);
    syncFields();
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
