<?php

function receiptPaymentStatusLabel(array $order)
{
    $paymentStatus = strtolower(trim((string)($order['payment_status'] ?? 'unpaid')));
    $paymentMethod = strtolower(trim((string)($order['payment_method'] ?? '')));
    $isGcash = strpos($paymentMethod, 'gcash') !== false
        || strpos($paymentMethod, 'wallet') !== false;

    if (
        $paymentStatus === 'pending_verification'
        || ($isGcash && in_array($paymentStatus, ['unpaid', 'pending'], true))
    ) {
        return 'Awaiting admin verification';
    }
    if ($paymentStatus === 'paid') {
        return 'Paid';
    }
    if ($paymentStatus === 'rejected') {
        return 'Rejected';
    }
    if ($paymentStatus === 'unpaid' && strpos($paymentMethod, 'cod') !== false) {
        return 'Due on delivery';
    }

    return ucfirst(str_replace('_', ' ', $paymentStatus));
}

function renderOrderReceiptPdfHtml(array $order, array $items)
{
    $escape = function ($value) {
        return htmlspecialchars(
            (string)$value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    };

    $logoPath = __DIR__ . '/../assets/ecommerce-logo.jpeg';
    if (!is_file($logoPath)) {
        throw new RuntimeException('PDF-compatible Project Smiski logo not found.');
    }
    $logoContents = file_get_contents($logoPath);
    if ($logoContents === false) {
        throw new RuntimeException('PDF-compatible Project Smiski logo could not be read.');
    }
    $logoMarkup = '<img class="logo" src="data:image/jpeg;base64,' . base64_encode($logoContents) . '" alt="Project Smiski">';

    $fontFileUrl = function ($path) {
        $realPath = realpath($path);
        if ($realPath === false) {
            throw new RuntimeException('Project Smiski receipt font could not be found.');
        }

        $normalizedPath = str_replace('\\', '/', $realPath);
        if (preg_match('/^[A-Za-z]:\//', $normalizedPath)) {
            $normalizedPath = '/' . $normalizedPath;
        }

        return 'file://' . $normalizedPath;
    };
    $interRegularFontUrl = $fontFileUrl(__DIR__ . '/../assets/fonts/Inter-Regular.ttf');
    $interBoldFontUrl = $fontFileUrl(__DIR__ . '/../assets/fonts/Inter-Bold.ttf');
    $fredokaFontUrl = $fontFileUrl(__DIR__ . '/../assets/fonts/Fredoka-SemiBold.ttf');

    $createdAt = strtotime((string)($order['created_at'] ?? ''));
    $orderDate = $createdAt === false
        ? $escape($order['created_at'] ?? '')
        : $escape(date('F d, Y h:i A', $createdAt));

    $itemRows = '';
    foreach ($items as $item) {
        $itemRows .= '
            <tr>
                <td>' . $escape($item['product_name']) . '</td>
                <td class="center">' . (int)$item['quantity'] . '</td>
                <td class="right">&#8369;' . number_format((float)$item['price'], 2) . '</td>
                <td class="right">&#8369;' . number_format((float)$item['subtotal'], 2) . '</td>
            </tr>';
    }

    $deliveryAddress = nl2br($escape($order['delivery_address'] ?? ''), false);
    $discountType = trim((string)($order['discount_type'] ?? ''));
    $discountLabel = $discountType !== '' && strtolower($discountType) !== 'none'
        ? 'Discount (' . $escape($discountType) . ')'
        : 'Discount';
    $paymentStatus = $escape(receiptPaymentStatusLabel($order));

    return '
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <style>
            @page { margin: 34px 40px; }
            @font-face { font-family: Inter; font-style: normal; font-weight: 400; src: url("' . $interRegularFontUrl . '") format("truetype"); }
            @font-face { font-family: Inter; font-style: normal; font-weight: 700; src: url("' . $interBoldFontUrl . '") format("truetype"); }
            @font-face { font-family: Fredoka; font-style: normal; font-weight: 600; src: url("' . $fredokaFontUrl . '") format("truetype"); }
            body { font-family: Inter, sans-serif; font-size: 11px; color: #1E2421; line-height: 1.5; }
            .brand { text-align: center; padding-bottom: 18px; border-bottom: 2px solid #E6F6DC; }
            .logo { width: 112px; height: auto; }
            .brand-name { margin-top: 5px; color: #3F9B2B; font-family: Fredoka, sans-serif; font-size: 20px; font-weight: 600; }
            .receipt-title { margin: 20px 0 4px; color: #1E2421; font-family: Fredoka, sans-serif; font-weight: 600; text-align: center; font-size: 20px; }
            .receipt-subtitle { margin: 0 0 20px; color: #68716A; text-align: center; font-size: 10px; }
            .details { width: 100%; margin-bottom: 20px; border-collapse: separate; border-spacing: 0; background: #F7FAF5; border: 1px solid #E4E1D6; }
            .details td { padding: 8px 10px; vertical-align: top; border-bottom: 1px solid #E4E1D6; word-wrap: break-word; }
            .details tr:last-child td { border-bottom: 0; }
            .label { width: 19%; color: #68716A; font-weight: bold; }
            .value { width: 31%; }
            .items { width: 100%; border-collapse: collapse; }
            .items th { padding: 9px 8px; background: #3F9B2B; color: #FFFFFF; text-align: left; font-size: 10px; }
            .items td { padding: 9px 8px; border-bottom: 1px solid #E4E1D6; word-wrap: break-word; }
            .items tr { page-break-inside: avoid; }
            .center { text-align: center; }
            .right { text-align: right; }
            .totals { width: 48%; margin: 18px 0 0 auto; border-collapse: collapse; }
            .totals td { padding: 5px 8px; }
            .totals .amount { text-align: right; }
            .grand-total td { padding-top: 10px; border-top: 1px solid #B9DDAE; color: #2E6E1F; font-size: 14px; font-weight: bold; }
            .thank-you { margin-top: 28px; padding-top: 12px; border-top: 1px solid #E4E1D6; color: #3F9B2B; text-align: center; font-size: 10px; font-weight: bold; }
        </style>
    </head>
    <body>
        <div class="brand">
            ' . $logoMarkup . '
            <div class="brand-name">Project Smiski</div>
        </div>

        <h1 class="receipt-title">Purchase Receipt</h1>
        <p class="receipt-subtitle">Thank you for supporting Project Smiski</p>

        <table class="details">
            <tr>
                <td class="label">Order number</td>
                <td class="value">' . $escape($order['order_number']) . '</td>
                <td class="label">Date</td>
                <td class="value">' . $orderDate . '</td>
            </tr>
            <tr>
                <td class="label">Customer</td>
                <td class="value">' . $escape($order['customer_name']) . '</td>
                <td class="label">Email</td>
                <td class="value">' . $escape($order['email'] ?? '') . '</td>
            </tr>
            <tr>
                <td class="label">Phone</td>
                <td class="value">' . $escape($order['phone'] ?? '') . '</td>
                <td class="label">Payment</td>
                <td class="value">' . $escape($order['payment_method']) . '</td>
            </tr>
            <tr>
                <td class="label">Payment status</td>
                <td class="value">' . $paymentStatus . '</td>
                <td class="label">Order status</td>
                <td class="value">' . $escape(ucfirst((string)($order['status'] ?? 'pending'))) . '</td>
            </tr>
            <tr>
                <td class="label">Delivery address</td>
                <td colspan="3">' . $deliveryAddress . '</td>
            </tr>
        </table>

        <table class="items">
            <thead>
                <tr>
                    <th>Product</th>
                    <th class="center">Qty</th>
                    <th class="right">Price</th>
                    <th class="right">Subtotal</th>
                </tr>
            </thead>
            <tbody>' . $itemRows . '</tbody>
        </table>

        <table class="totals">
            <tr><td>Subtotal</td><td class="amount">&#8369;' . number_format((float)$order['subtotal'], 2) . '</td></tr>
            <tr><td>' . $discountLabel . '</td><td class="amount">-&#8369;' . number_format((float)$order['discount_amount'], 2) . '</td></tr>
            <tr><td>Shipping</td><td class="amount">&#8369;' . number_format((float)$order['shipping_cost'], 2) . '</td></tr>
            <tr><td>Tax</td><td class="amount">&#8369;' . number_format((float)$order['tax_amount'], 2) . '</td></tr>
            <tr class="grand-total"><td>Total</td><td class="amount">&#8369;' . number_format((float)$order['total_amount'], 2) . '</td></tr>
        </table>

        <div class="thank-you">Thank you for shopping with Project Smiski!</div>
    </body>
    </html>';
}
