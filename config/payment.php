<?php
/**
 * PayMongo online payments (hosted Checkout + webhook).
 *
 * Keys live in config/payment.local.php (not committed; copy payment.local.example.php)
 * or in environment variables PAYMONGO_SECRET_KEY, PAYMONGO_PUBLIC_KEY,
 * PAYMONGO_WEBHOOK_SECRET and APP_URL on hosts that use them.
 *
 * Flow: checkout.php stores a cart snapshot in payment_checkouts and sends the customer
 * to PayMongo. The order is created only by paymongoFulfilCheckout(), after the payment is
 * confirmed with PayMongo's API (from the return page or the webhook). Cancelled or failed
 * payments therefore never create an order.
 */

require_once __DIR__ . '/orders.php';

const PAYMONGO_API_BASE = 'https://api.paymongo.com/v1/';
const PAYMENT_METHOD_ONLINE = 'Online payment (PayMongo)';
const PAYMENT_METHOD_COD = 'Cash on Delivery (COD)';

class PaymentGatewayException extends RuntimeException {}

function paymongoConfig(): array {
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $local = [];
    $file = __DIR__ . '/payment.local.php';
    if (is_file($file)) {
        $loaded = require $file;
        if (is_array($loaded)) {
            $local = $loaded;
        }
    }
    $pick = function ($key, $env) use ($local) {
        $value = $local[$key] ?? '';
        if ((!is_string($value) || trim($value) === '') && getenv($env) !== false) {
            $value = getenv($env);
        }
        return is_string($value) ? trim($value) : '';
    };
    $types = $local['payment_method_types'] ?? ['card', 'gcash', 'paymaya'];
    $config = [
        'secret_key' => $pick('secret_key', 'PAYMONGO_SECRET_KEY'),
        'public_key' => $pick('public_key', 'PAYMONGO_PUBLIC_KEY'),
        'webhook_secret' => $pick('webhook_secret', 'PAYMONGO_WEBHOOK_SECRET'),
        'app_url' => rtrim($pick('app_url', 'APP_URL'), '/'),
        'payment_method_types' => array_values(array_filter(is_array($types) ? $types : [], 'is_string')),
        // Testing only: point the client at a local PayMongo mock. Ignored unless it is a localhost URL.
        'api_base' => preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?/#', (string)($local['api_base'] ?? '')) ? (string)$local['api_base'] : '',
    ];
    return $config;
}

function paymongoEnabled(): bool {
    $config = paymongoConfig();
    return (bool)preg_match('/^sk_(test|live)_[A-Za-z0-9]+$/', $config['secret_key']) && $config['payment_method_types'];
}

function paymongoIsLive(): bool {
    return strpos(paymongoConfig()['secret_key'], 'sk_live_') === 0;
}

/**
 * Absolute URL of the project root, e.g. https://shop.example.com or http://localhost/GROUP6_SMISKI.
 */
function appBaseUrl(): string {
    $configured = paymongoConfig()['app_url'];
    if ($configured !== '') {
        return $configured;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) {
        $host = 'localhost';
    }
    $path = '';
    $docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $projectRoot = realpath(__DIR__ . '/..');
    if ($docRoot && $projectRoot && stripos($projectRoot, $docRoot) === 0) {
        $path = str_replace('\\', '/', substr($projectRoot, strlen($docRoot)));
    }
    $path = '/' . trim($path, '/');
    return ($https ? 'https' : 'http') . '://' . $host . ($path === '/' ? '' : $path);
}

/**
 * Call the PayMongo API. Returns the decoded JSON body; throws PaymentGatewayException on failure.
 */
function paymongoRequest(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array {
    $secret = paymongoConfig()['secret_key'];
    if ($secret === '') {
        throw new PaymentGatewayException('PayMongo is not configured.');
    }
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($idempotencyKey !== null) {
        $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
    }
    $ch = curl_init((paymongoConfig()['api_base'] ?: PAYMONGO_API_BASE) . ltrim($path, '/'));
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => $secret . ':',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'ProjectSmiski/1.0',
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        throw new PaymentGatewayException('PayMongo request failed: ' . $curlError);
    }
    $json = json_decode((string)$raw, true);
    if ($status < 200 || $status >= 300 || !is_array($json)) {
        $detail = is_array($json) && isset($json['errors'][0]) ? json_encode($json['errors'][0]) : substr((string)$raw, 0, 300);
        throw new PaymentGatewayException('PayMongo ' . $method . ' ' . $path . ' returned HTTP ' . $status . ': ' . $detail);
    }
    return $json;
}

function paymongoRetrieveCheckoutSession(string $sessionId): array {
    if (!preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId)) {
        throw new PaymentGatewayException('Invalid checkout session id.');
    }
    return paymongoRequest('GET', 'checkout_sessions/' . $sessionId)['data'] ?? [];
}

function paymongoExpireCheckoutSession(string $sessionId): void {
    if (!preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId)) {
        return;
    }
    try {
        paymongoRequest('POST', 'checkout_sessions/' . $sessionId . '/expire');
    } catch (PaymentGatewayException $e) {
        // Already expired or paid sessions cannot be expired; nothing else to do.
        logAppError('PayMongo expire skipped', $e);
    }
}

/**
 * The paid payment of a checkout session, or null when nothing has been paid.
 */
function paymongoPaidPayment(array $session): ?array {
    foreach ($session['attributes']['payments'] ?? [] as $payment) {
        if (is_array($payment) && ($payment['attributes']['status'] ?? '') === 'paid') {
            return $payment;
        }
    }
    return null;
}

/**
 * Human-readable payment method, e.g. "PayMongo - GCash" or "PayMongo - Card (Visa ending 4345)".
 */
function paymongoMethodLabel(array $payment): string {
    $source = $payment['attributes']['source'] ?? [];
    $type = is_array($source) ? (string)($source['type'] ?? '') : '';
    $names = ['card' => 'Card', 'gcash' => 'GCash', 'paymaya' => 'Maya', 'grab_pay' => 'GrabPay', 'qrph' => 'QR Ph',
        'shopee_pay' => 'ShopeePay', 'billease' => 'BillEase', 'dob' => 'Online banking', 'dob_ubp' => 'UnionBank online'];
    $label = 'PayMongo - ' . ($names[$type] ?? ($type !== '' ? ucwords(str_replace('_', ' ', $type)) : 'Online payment'));
    if ($type === 'card' && !empty($source['last4'])) {
        $brand = !empty($source['brand']) ? ucfirst((string)$source['brand']) . ' ' : '';
        $label .= ' (' . $brand . 'ending ' . preg_replace('/\D/', '', (string)$source['last4']) . ')';
    }
    return mb_substr($label, 0, 50);
}

/**
 * Verify the Paymongo-Signature header against the raw request body.
 * Header format: t=<timestamp>,te=<test signature>,li=<live signature>, where each signature is
 * HMAC-SHA256("<timestamp>.<raw body>", webhook secret). A bare hex HMAC of the body is also accepted.
 */
function paymongoVerifySignature(string $rawBody, string $header, string $secret, bool $livemode): bool {
    $header = trim($header);
    if ($secret === '' || $header === '') {
        return false;
    }
    if (strpos($header, '=') === false) {
        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $header);
    }
    $parts = [];
    foreach (explode(',', $header) as $piece) {
        $pair = explode('=', trim($piece), 2);
        if (count($pair) === 2) {
            $parts[$pair[0]] = $pair[1];
        }
    }
    if (!isset($parts['t'])) {
        return false;
    }
    $signature = $livemode ? ($parts['li'] ?? '') : ($parts['te'] ?? '');
    return $signature !== '' && hash_equals(hash_hmac('sha256', $parts['t'] . '.' . $rawBody, $secret), $signature);
}

/**
 * Store the checkout snapshot and create the PayMongo checkout session.
 * Returns the PayMongo checkout URL to redirect to. Throws PaymentGatewayException.
 *
 * $snapshot keys: customer_id, customer_name, email, phone, address (validated, with 'full'),
 *   items, subtotal, discount_id, discount_type, discount_amount, shipping_cost, tax_amount, total_amount.
 */
function paymongoStartCheckout(PDO $db, array $snapshot): string {
    $config = paymongoConfig();
    $amount = (int)round((float)$snapshot['total_amount'] * 100);
    if ($amount < 2000) {
        throw new UserFacingException('Online payment needs an order total of at least ₱20.00. Please choose Cash on Delivery.', 422);
    }
    $reference = bin2hex(random_bytes(16));
    $base = appBaseUrl();

    $db->prepare('INSERT INTO payment_checkouts (reference, customer_id, amount_centavos, snapshot, livemode) VALUES (?, ?, ?, ?, ?)')
        ->execute([$reference, (int)$snapshot['customer_id'], $amount, json_encode($snapshot), paymongoIsLive() ? 1 : 0]);

    $itemSummary = implode(', ', array_map(function ($item) {
        return $item['quantity'] . ' x ' . $item['name'];
    }, $snapshot['items']));

    $attributes = [
        'line_items' => [[
            'name' => 'Project Smiski order',
            'description' => mb_substr($itemSummary, 0, 255),
            'amount' => $amount,
            'currency' => 'PHP',
            'quantity' => 1,
        ]],
        'payment_method_types' => $config['payment_method_types'],
        'description' => mb_substr('Project Smiski order: ' . $itemSummary, 0, 255),
        'reference_number' => 'SMISKI-' . strtoupper(substr($reference, 0, 12)),
        'success_url' => $base . '/customer/payment_return.php?ref=' . $reference,
        'cancel_url' => $base . '/customer/payment_cancel.php?ref=' . $reference,
        'send_email_receipt' => false,
        'show_description' => true,
        'show_line_items' => true,
        'billing' => array_filter([
            'name' => $snapshot['customer_name'],
            'email' => $snapshot['email'] ?? '',
            'phone' => $snapshot['phone'],
        ]),
        'metadata' => ['checkout_reference' => $reference, 'customer_id' => (string)$snapshot['customer_id']],
    ];

    try {
        $session = paymongoRequest('POST', 'checkout_sessions', ['data' => ['attributes' => $attributes]], $reference)['data'] ?? [];
    } catch (PaymentGatewayException $e) {
        $db->prepare("UPDATE payment_checkouts SET status = 'failed', failure_reason = ? WHERE reference = ?")
            ->execute(['Checkout session could not be created', $reference]);
        throw $e;
    }
    $sessionId = (string)($session['id'] ?? '');
    $url = (string)($session['attributes']['checkout_url'] ?? '');
    if (!preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId) || (strpos($url, 'https://') !== 0 && $config['api_base'] === '')) {
        $db->prepare("UPDATE payment_checkouts SET status = 'failed', failure_reason = ? WHERE reference = ?")
            ->execute(['Unexpected checkout session response', $reference]);
        throw new PaymentGatewayException('PayMongo returned an unexpected checkout session.');
    }
    $db->prepare('UPDATE payment_checkouts SET checkout_session_id = ? WHERE reference = ?')->execute([$sessionId, $reference]);
    return $url;
}

function paymentCheckoutByReference(PDO $db, string $reference): ?array {
    if (!preg_match('/^[a-f0-9]{32}$/', $reference)) {
        return null;
    }
    $stmt = $db->prepare('SELECT * FROM payment_checkouts WHERE reference = ?');
    $stmt->execute([$reference]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function paymentCheckoutBySession(PDO $db, string $sessionId): ?array {
    $stmt = $db->prepare('SELECT * FROM payment_checkouts WHERE checkout_session_id = ?');
    $stmt->execute([$sessionId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Check a checkout attempt with PayMongo and create the order if it has been paid.
 * Safe to call repeatedly and concurrently (return page + webhook).
 *
 * @return array{status:string, order_number:?string, order_id:?int, total:?float, method:?string, receipt_email_sent:bool}
 *   status: paid | pending | cancelled | failed | expired | needs_review
 */
function paymongoFulfilCheckout(PDO $db, array $checkout): array {
    $result = ['status' => $checkout['status'], 'order_number' => null, 'order_id' => null, 'total' => null, 'method' => null, 'receipt_email_sent' => false];
    if ($checkout['status'] === 'paid' && $checkout['order_id']) {
        return paymentCheckoutResult($db, $checkout, $result);
    }
    if (empty($checkout['checkout_session_id'])) {
        return $result;
    }

    $session = paymongoRetrieveCheckoutSession($checkout['checkout_session_id']);
    $payment = paymongoPaidPayment($session);
    if ($payment === null) {
        if (($session['attributes']['status'] ?? '') === 'expired' && $checkout['status'] === 'pending') {
            $db->prepare("UPDATE payment_checkouts SET status = 'expired' WHERE id = ? AND status = 'pending'")->execute([$checkout['id']]);
            $result['status'] = 'expired';
        }
        return $result;
    }

    $snapshot = json_decode($checkout['snapshot'], true);
    $paidAmount = (int)($payment['attributes']['amount'] ?? 0);
    $currency = strtoupper((string)($payment['attributes']['currency'] ?? 'PHP'));
    $shortfalls = [];
    $created = null;

    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT * FROM payment_checkouts WHERE id = ? FOR UPDATE');
        $lock->execute([$checkout['id']]);
        $locked = $lock->fetch(PDO::FETCH_ASSOC);
        if ($locked['status'] === 'paid' && $locked['order_id']) {
            $db->commit();
            return paymentCheckoutResult($db, $locked, $result);
        }
        $methodLabel = paymongoMethodLabel($payment);

        if (!is_array($snapshot) || $paidAmount !== (int)$locked['amount_centavos'] || $currency !== 'PHP') {
            $db->prepare("UPDATE payment_checkouts SET status = 'needs_review', payment_id = ?, payment_method_label = ?, failure_reason = ? WHERE id = ?")
                ->execute([$payment['id'] ?? null, $methodLabel, 'Paid amount ' . $paidAmount . ' ' . $currency . ' does not match ' . $locked['amount_centavos'] . ' PHP', $locked['id']]);
            $db->commit();
            logActivity((int)$locked['customer_id'], 'PAYMENT_REVIEW', 'PayMongo payment ' . ($payment['id'] ?? '?') . ' needs review: amount mismatch.');
            $result['status'] = 'needs_review';
            return $result;
        }

        $created = createOrderRecord($db, [
            'customer_id' => (int)$locked['customer_id'],
            'customer_name' => $snapshot['customer_name'],
            'phone' => $snapshot['phone'],
            'address' => $snapshot['address'],
            'payment_method' => $methodLabel,
            'payment_status' => 'paid',
            'payment_provider' => 'paymongo',
            'payment_reference' => $payment['id'] ?? null,
            'checkout_session_id' => $locked['checkout_session_id'],
            'subtotal' => $snapshot['subtotal'],
            'discount_type' => $snapshot['discount_type'],
            'discount_amount' => $snapshot['discount_amount'],
            'discount_id' => $snapshot['discount_id'],
            'shipping_cost' => $snapshot['shipping_cost'],
            'tax_amount' => $snapshot['tax_amount'],
            'total_amount' => $snapshot['total_amount'],
            'status' => 'pending',
        ], $snapshot['items'], false);
        $shortfalls = $created['shortfalls'];

        $db->prepare("UPDATE payment_checkouts SET status = 'paid', order_id = ?, payment_id = ?, payment_method_label = ?, completed_at = NOW(), failure_reason = NULL WHERE id = ?")
            ->execute([$created['id'], $payment['id'] ?? null, $methodLabel, $locked['id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $customerId = (int)$checkout['customer_id'];
    removeOrderedItemsFromCart($customerId, $snapshot['items']);
    logActivity($customerId, 'ORDER_PLACED', 'Order ' . $created['order_number'] . ' paid online via ' . $methodLabel
        . ' (₱' . number_format((float)$snapshot['total_amount'], 2) . ', PayMongo ' . ($payment['id'] ?? '') . ')');
    foreach ($shortfalls as $short) {
        logActivity($customerId, 'PAYMENT_REVIEW', 'Order ' . $created['order_number'] . ' was paid but "' . $short['name'] . '" had only '
            . $short['available'] . ' in stock for ' . $short['ordered'] . ' ordered. Follow up or refund.');
    }

    $emailSent = false;
    try {
        require_once __DIR__ . '/receipt_email.php';
        $emailSent = (bool)sendOrderReceiptEmail($created['order_number'], $customerId);
    } catch (Throwable $emailException) {
        error_log('Project Smiski receipt email failed for order ' . $created['order_number'] . ' (' . get_class($emailException) . ').');
    }

    return [
        'status' => 'paid',
        'order_number' => $created['order_number'],
        'order_id' => $created['id'],
        'total' => (float)$snapshot['total_amount'],
        'method' => $methodLabel,
        'receipt_email_sent' => $emailSent,
    ];
}

function paymentCheckoutResult(PDO $db, array $checkout, array $result): array {
    $stmt = $db->prepare('SELECT order_number, total_amount, payment_method FROM orders WHERE id = ?');
    $stmt->execute([$checkout['order_id']]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    $result['status'] = 'paid';
    $result['order_id'] = (int)$checkout['order_id'];
    $result['order_number'] = $order ? $order['order_number'] : null;
    $result['total'] = $order ? (float)$order['total_amount'] : null;
    $result['method'] = $order ? $order['payment_method'] : $checkout['payment_method_label'];
    $result['receipt_email_sent'] = null;
    return $result;
}

/**
 * Mark a pending attempt cancelled and expire its PayMongo session so it can no longer be paid.
 * Returns false if PayMongo shows it was actually paid (caller should fulfil instead).
 */
function paymongoCancelCheckout(PDO $db, array $checkout, string $reason = 'Cancelled by customer'): bool {
    if ($checkout['status'] !== 'pending') {
        return $checkout['status'] !== 'paid';
    }
    if (!empty($checkout['checkout_session_id'])) {
        try {
            if (paymongoPaidPayment(paymongoRetrieveCheckoutSession($checkout['checkout_session_id'])) !== null) {
                return false;
            }
        } catch (PaymentGatewayException $e) {
            logAppError('PayMongo lookup before cancel failed', $e);
        }
        paymongoExpireCheckoutSession($checkout['checkout_session_id']);
    }
    $db->prepare("UPDATE payment_checkouts SET status = 'cancelled', failure_reason = ? WHERE id = ? AND status = 'pending'")
        ->execute([$reason, $checkout['id']]);
    return true;
}
