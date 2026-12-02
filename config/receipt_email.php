
<?php

use Dompdf\Dompdf;
use Dompdf\Options;
use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/db.php';

function sendOrderReceiptEmail($orderNumber, $customerId)
{
    $db = getDB();

    $stmt = $db->prepare("
        SELECT o.*, u.email
        FROM orders o
        INNER JOIN users u ON o.customer_id = u.id
        WHERE o.order_number = ?
        AND o.customer_id = ?
    ");

    $stmt->execute([$orderNumber, $customerId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order || !filter_var($order['email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Order or customer email not found.');
    }

    $stmt = $db->prepare("
        SELECT *
        FROM order_items
        WHERE order_id = ?
    ");

    $stmt->execute([$order['id']]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $escape = function ($value) {
        return htmlspecialchars(
            (string)$value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    };

    $itemRows = '';

    foreach ($items as $item) {
        $itemRows .= '
        <tr>
            <td>' . $escape($item['product_name']) . '</td>
            <td>' . (int)$item['quantity'] . '</td>
            <td>₱' . number_format((float)$item['price'], 2) . '</td>
            <td>₱' . number_format((float)$item['subtotal'], 2) . '</td>
        </tr>';
    }

    $html = '
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            body {
                font-family: DejaVu Sans, sans-serif;
                font-size: 12px;
                color: #333;
            }

            h2 {
                color: #0D2F6A;
                text-align: center;
            }

            .center {
                text-align: center;
            }

            table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 20px;
            }

            th, td {
                padding: 9px;
                border-bottom: 1px solid #ddd;
                text-align: left;
            }

            .total {
                text-align: right;
                margin-top: 20px;
                line-height: 2;
                font-weight: bold;
                color: #0D2F6A;
            }
        </style>
    </head>
    <body>

        <h2>Project Smiski</h2>
        <p class="center">PURCHASE RECEIPT</p>

        <p>
            <b>Order Number:</b> ' . $escape($order['order_number']) . '<br>
            <b>Customer:</b> ' . $escape($order['customer_name']) . '<br>
            <b>Email:</b> ' . $escape($order['email']) . '<br>
            <b>Date:</b> ' . $escape(date('F d, Y h:i A', strtotime($order['created_at']))) . '<br>
            <b>Payment Method:</b> ' . $escape($order['payment_method']) . '
        </p>

        <table>
            <tr>
                <th>Product</th>
                <th>Qty</th>
                <th>Price</th>
                <th>Subtotal</th>
            </tr>

            ' . $itemRows . '

        </table>

        <div class="total">
            Subtotal: ₱' . number_format((float)$order['subtotal'], 2) . '<br>
            Discount: -₱' . number_format((float)$order['discount_amount'], 2) . '<br>
            Shipping: ₱' . number_format((float)$order['shipping_cost'], 2) . '<br>
            Tax: ₱' . number_format((float)$order['tax_amount'], 2) . '<br>
            <h3>Total: ₱' . number_format((float)$order['total_amount'], 2) . '</h3>
        </div>

        <p class="center">Thank you for shopping with Project Smiski!</p>

    </body>
    </html>';

    $options = new Options();
    $options->set('defaultFont', 'DejaVu Sans');

    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    $pdfContent = $dompdf->output();

    $config = require __DIR__ . '/mail.php';

    $mail = new PHPMailer(true);

    $mail->isSMTP();
    $mail->Host = $config['host'];
    $mail->SMTPAuth = true;
    $mail->Username = $config['username'];
    $mail->Password = trim($config['password']);
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = (int)$config['port'];
    $mail->CharSet = 'UTF-8';

    $mail->setFrom(
        $config['from_email'],
        $config['from_name']
    );

    $mail->addAddress(
        $order['email'],
        $order['customer_name']
    );

    $mail->isHTML(true);
    $mail->Subject = 'Your Project Smiski Purchase Receipt';

    $mail->Body = '
        <h2>Thank you for shopping with Project Smiski!</h2>
        <p>Hello ' . $escape($order['customer_name']) . ',</p>
        <p>Your order has been successfully placed.</p>
        <p>Your purchase receipt is attached to this email as a PDF.</p>
        <p>Order Number: <b>' . $escape($orderNumber) . '</b></p>
        <p>Thank you for your purchase!</p>
    ';

    $mail->AltBody = 
        "Thank you for shopping with Project Smiski!\n" .
        "Your order receipt is attached as a PDF.\n" .
        "Order Number: " . $orderNumber;

    $safeOrderNumber = preg_replace(
        '/[^A-Za-z0-9_-]/',
        '',
        $orderNumber
    );

    $mail->addStringAttachment(
        $pdfContent,
        'Receipt-' . $safeOrderNumber . '.pdf',
        PHPMailer::ENCODING_BASE64,
        'application/pdf'
    );

    $mail->send();

    return true;
}
