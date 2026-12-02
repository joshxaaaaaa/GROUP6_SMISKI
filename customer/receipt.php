
<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/receipt_template.php';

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

$options = new Options();
$options->set('defaultFont', 'Inter');
$options->setChroot([dirname(__DIR__)]);

$dompdf = new Dompdf($options);
$html = renderOrderReceiptPdfHtml($order, $items);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$safeOrderNumber = preg_replace('/[^A-Za-z0-9_-]/', '', $order['order_number']);
$dompdf->stream(
    'Receipt-' . $safeOrderNumber . '.pdf',
    ['Attachment' => true]
);

exit;
