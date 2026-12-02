
<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['user_role'] ?? '') !== 'customer'
) {
    header("Location: login.php");
    exit;
}

$orderNumber = $_GET['order_number'] ?? '';

if (!is_string($orderNumber) ||
    !preg_match('/^[A-Za-z0-9-]{1,50}$/', $orderNumber)) {
    exit('Invalid order number.');
}

$db = getDB();
$customerId = (int) $_SESSION['user_id'];

$stmt = $db->prepare("
    SELECT o.*, u.email
    FROM orders o
    INNER JOIN users u ON o.customer_id = u.id
    WHERE o.order_number = ?
    AND o.customer_id = ?
");

$stmt->execute([$orderNumber, $customerId]);
$order = $stmt->fetch();

if (!$order) {
    http_response_code(404);
    exit('Order not found.');
}

$stmt = $db->prepare("
    SELECT *
    FROM order_items
    WHERE order_id = ?
");

$stmt->execute([$order['id']]);
$items = $stmt->fetchAll();

$escape = function ($value) {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
};

$options = new Options();
$options->set('defaultFont', 'DejaVu Sans');

$dompdf = new Dompdf($options);

$html = '
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">

<style>
    body {
        font-family: DejaVu Sans, sans-serif;
        font-size: 12px;
        color: #333;
    }

    .header {
        text-align: center;
        margin-bottom: 25px;
    }

    .header h1 {
        color: #0D2F6A;
        margin-bottom: 5px;
    }

    .details {
        margin-bottom: 20px;
        line-height: 1.8;
    }

    table {
        width: 100%;
        border-collapse: collapse;
        margin-top: 15px;
    }

    th, td {
        padding: 10px 6px;
        border-bottom: 1px solid #ddd;
        text-align: left;
    }

    th {
        background-color: #f2f5fa;
    }

    .right {
        text-align: right;
    }

    .totals {
        margin-top: 20px;
        text-align: right;
        line-height: 2;
    }

    .grand-total {
        font-size: 16px;
        font-weight: bold;
        color: #0D2F6A;
    }

    .footer {
        text-align: center;
        margin-top: 35px;
    }
</style>
</head>

<body>

<div class="header">
    <h1>PROJECT SMISKI</h1>
    <p>PURCHASE RECEIPT</p>
</div>

<div class="details">
    <b>Order Number:</b> ' . $escape($order['order_number']) . '<br>
    <b>Date:</b> ' . $escape(date(
        'F d, Y h:i A',
        strtotime($order['created_at'])
    )) . '<br>
    <b>Customer:</b> ' . $escape($order['customer_name']) . '<br>
    <b>Email:</b> ' . $escape($order['email']) . '<br>
    <b>Phone:</b> ' . $escape($order['phone']) . '<br>
    <b>Address:</b> ' . $escape($order['delivery_address']) . '<br>
    <b>Payment Method:</b> ' . $escape($order['payment_method']) . '
</div>

<table>
    <thead>
        <tr>
            <th>Product</th>
            <th>Qty</th>
            <th>Price</th>
            <th class="right">Subtotal</th>
        </tr>
    </thead>
    <tbody>';

foreach ($items as $item) {
    $html .= '
        <tr>
            <td>' . $escape($item['product_name']) . '</td>
            <td>' . (int) $item['quantity'] . '</td>
            <td>&#8369;' . number_format((float)$item['price'], 2) . '</td>
            <td class="right">&#8369;' .
                number_format((float)$item['subtotal'], 2) .
            '</td>
        </tr>';
}

$html .= '
    </tbody>
</table>

<div class="totals">
    Subtotal: &#8369;' . number_format((float)$order['subtotal'], 2) . '<br>
    Discount: -&#8369;' . number_format((float)$order['discount_amount'], 2) . '<br>
    Shipping: &#8369;' . number_format((float)$order['shipping_cost'], 2) . '<br>
    Tax: &#8369;' . number_format((float)$order['tax_amount'], 2) . '<br>

    <div class="grand-total">
        Total: &#8369;' . number_format((float)$order['total_amount'], 2) . '
    </div>
</div>

<div class="footer">
    <p>Thank you for shopping with PROJECT SMISKI!</p>
</div>

</body>
</html>';

$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$dompdf->stream(
    'Receipt-' . $escape($order['order_number']) . '.pdf',
    ['Attachment' => true]
);

exit;
