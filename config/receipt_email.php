
<?php

use Dompdf\Dompdf;
use Dompdf\Options;
use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/receipt_template.php';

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

    $emailItemRows = '';
    $plainItemRows = [];
    foreach ($items as $item) {
        $productName = $escape($item['product_name']);
        $quantity = (int)$item['quantity'];
        $price = number_format((float)$item['price'], 2);
        $itemSubtotal = number_format((float)$item['subtotal'], 2);
        $emailItemRows .= "
            <tr>
                <td style='padding:8px 6px;border-bottom:1px solid #e8eee6;'>{$productName}</td>
                <td style='padding:8px 6px;border-bottom:1px solid #e8eee6;text-align:center;'>{$quantity}</td>
                <td style='padding:8px 6px;border-bottom:1px solid #e8eee6;text-align:right;'>&#8369;{$price}</td>
                <td style='padding:8px 6px;border-bottom:1px solid #e8eee6;text-align:right;'>&#8369;{$itemSubtotal}</td>
            </tr>
        ";
        $plainItemRows[] = '- ' . $item['product_name'] . ' x ' . $quantity
            . ' @ PHP ' . $price . ' = PHP ' . $itemSubtotal;
    }

    $discountType = trim((string)($order['discount_type'] ?? ''));
    $discountLabel = $discountType !== '' && strtolower($discountType) !== 'none'
        ? 'Discount (' . $discountType . ')'
        : 'Discount';
    $escapedDiscountLabel = $escape($discountLabel);
    $paymentStatus = receiptPaymentStatusLabel($order);
    $orderStatus = ucfirst(strtolower((string)($order['status'] ?? 'pending')));

    $options = new Options();
    $options->set('defaultFont', 'Inter');
    $options->setChroot([dirname(__DIR__)]);

    $dompdf = new Dompdf($options);
    $pdfHtml = renderOrderReceiptPdfHtml($order, $items);
    $dompdf->loadHtml($pdfHtml, 'UTF-8');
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
    $mail->addEmbeddedImage(
        __DIR__ . '/../assets/ecommerce-logo.jpg',
        'project-smiski-logo',
        'ecommerce-logo.jpg',
        'base64',
        'image/jpeg'
    );

    $mail->Body = "
        <div style='margin:0;padding:32px 16px;background:#ffffff;font-family:Arial,sans-serif;color:#333333;'>
            <div style='max-width:520px;margin:0 auto;text-align:center;'>
                <img src='cid:project-smiski-logo' width='130' alt='Project Smiski' style='display:block;width:130px;max-width:130px;height:auto;margin:0 auto 8px;'>
                <div style='margin:0 0 28px;color:#3F9B2B;font-size:20px;font-weight:600;'>Project Smiski</div>
                <div style='text-align:left;'>
                    <h1 style='margin:0 0 16px;font-size:22px;font-weight:600;color:#222222;'>Your order receipt</h1>
                    <p style='margin:0 0 14px;line-height:1.6;'>Hello {$escape($order['customer_name'])}, thank you for your order.</p>
                    <p style='margin:0 0 16px;line-height:1.6;'>Order number: <strong>{$escape($orderNumber)}</strong></p>
                    <p style='margin:0 0 8px;line-height:1.6;'>Purchase summary</p>
                    <table role='presentation' style='width:100%;margin-bottom:16px;border-collapse:collapse;font-size:13px;'>
                        <thead>
                            <tr style='background:#f8faf7;'>
                                <th style='padding:8px 6px;text-align:left;'>Product</th>
                                <th style='padding:8px 6px;text-align:center;'>Qty</th>
                                <th style='padding:8px 6px;text-align:right;'>Price</th>
                                <th style='padding:8px 6px;text-align:right;'>Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>{$emailItemRows}</tbody>
                    </table>
                    <table role='presentation' style='width:100%;margin-bottom:16px;border-collapse:collapse;font-size:13px;'>
                        <tr><td style='padding:4px 0;'>Subtotal</td><td style='padding:4px 0;text-align:right;'>&#8369;" . number_format((float)$order['subtotal'], 2) . "</td></tr>
                        <tr><td style='padding:4px 0;'>{$escapedDiscountLabel}</td><td style='padding:4px 0;text-align:right;'>-&#8369;" . number_format((float)$order['discount_amount'], 2) . "</td></tr>
                        <tr><td style='padding:4px 0;'>Shipping</td><td style='padding:4px 0;text-align:right;'>&#8369;" . number_format((float)$order['shipping_cost'], 2) . "</td></tr>
                        <tr><td style='padding:4px 0;'>Tax</td><td style='padding:4px 0;text-align:right;'>&#8369;" . number_format((float)$order['tax_amount'], 2) . "</td></tr>
                        <tr><td style='padding:8px 0;border-top:1px solid #e8eee6;font-weight:700;'>Total amount</td><td style='padding:8px 0;border-top:1px solid #e8eee6;text-align:right;font-weight:700;'>&#8369;" . number_format((float)$order['total_amount'], 2) . "</td></tr>
                    </table>
                    <p style='margin:0 0 8px;line-height:1.6;'><strong>Payment method:</strong> {$escape($order['payment_method'])}</p>
                    <p style='margin:0 0 8px;line-height:1.6;'><strong>Payment status:</strong> {$escape($paymentStatus)}</p>
                    <p style='margin:0 0 16px;line-height:1.6;'><strong>Order status:</strong> {$escape($orderStatus)}</p>
                    <p style='margin:0 0 16px;line-height:1.6;'>Your PDF receipt is attached for your records.</p>
                    <p style='margin:0;line-height:1.6;color:#666666;'>Thank you for shopping with Project Smiski!</p>
                </div>
            </div>
        </div>
    ";

    $mail->AltBody =
        "Thank you for your order.\n"
        . "Order Number: " . $orderNumber . "\n"
        . "Purchase summary:\n" . implode("\n", $plainItemRows) . "\n"
        . "Subtotal: PHP " . number_format((float)$order['subtotal'], 2) . "\n"
        . $discountLabel . ": PHP " . number_format((float)$order['discount_amount'], 2) . "\n"
        . "Shipping: PHP " . number_format((float)$order['shipping_cost'], 2) . "\n"
        . "Tax: PHP " . number_format((float)$order['tax_amount'], 2) . "\n"
        . "Total amount: PHP " . number_format((float)$order['total_amount'], 2) . "\n"
        . "Payment method: " . $order['payment_method'] . "\n"
        . "Payment status: " . $paymentStatus . "\n"
        . "Order status: " . $orderStatus . "\n"
        . "Your PDF receipt is attached.";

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
