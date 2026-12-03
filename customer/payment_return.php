<?php
/**
 * PayMongo success_url. Never trusts the redirect itself: the payment is confirmed with
 * PayMongo's API, and only then is the order created (see paymongoFulfilCheckout()).
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/payment.php';

$db = getDB();
$reference = is_string($_GET['ref'] ?? null) ? $_GET['ref'] : '';
$attempt = is_string($_GET['try'] ?? null) && ctype_digit($_GET['try']) ? min((int)$_GET['try'], 10) : 0;
$checkout = paymentCheckoutByReference($db, $reference);

if ($checkout === null) {
    renderErrorPage(404, 'We could not find this payment. If you were charged, please contact us with your PayMongo receipt.');
    exit;
}
if (isCustomerLoggedIn() && (int)$_SESSION['user_id'] !== (int)$checkout['customer_id']) {
    renderErrorPage(403, MSG_UNAUTHORIZED);
    exit;
}

$failureMessage = 'Your online payment was not completed, so no order was placed and you were not charged. Please try again or choose Cash on Delivery.';

try {
    $result = paymongoFulfilCheckout($db, $checkout);
} catch (PaymentGatewayException $e) {
    logAppError('PayMongo confirmation failed', $e);
    $result = ['status' => 'pending'];
} catch (Throwable $e) {
    logAppError('Creating paid order failed', $e);
    $result = ['status' => 'pending'];
}

if ($result['status'] === 'paid') {
    $_SESSION['latest_order'] = [
        'order_number' => $result['order_number'],
        'total_amount' => $result['total'],
        'payment_method' => $result['method'],
        'payment_provider' => 'paymongo',
        'receipt_email_sent' => $result['receipt_email_sent'],
    ];
    header('Location: success.php', true, 303);
    exit;
}

if ($result['status'] === 'needs_review') {
    setFlash('error', 'We received your payment but could not confirm the order automatically. Our team will review it and contact you. Please do not pay again.');
    header('Location: orders.php', true, 303);
    exit;
}

if ($result['status'] === 'pending' && $attempt < 5) {
    // Payment may still be settling at PayMongo: check again shortly.
    $next = 'payment_return.php?ref=' . rawurlencode($reference) . '&try=' . ($attempt + 1);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="refresh" content="3;url=<?= htmlspecialchars($next) ?>">
    <title>Confirming payment - Project Smiski</title>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css">
</head>
<body>
<main class="success-wrap">
    <div class="success-card" role="status" aria-live="polite">
        <div class="success-badge"><i class="fa-solid fa-spinner fa-spin"></i></div>
        <h1 style="font-size: 1.6rem; margin-bottom: .5rem;">Confirming your payment…</h1>
        <p class="muted">Please keep this page open. This usually takes a few seconds.</p>
    </div>
</main>
</body>
</html>
    <?php
    exit;
}

// Not paid: make sure the PayMongo session can no longer be paid, then report the failure.
if ($result['status'] === 'pending') {
    $fresh = paymentCheckoutByReference($db, $reference);
    if ($fresh && !paymongoCancelCheckout($db, $fresh, 'Payment not completed')) {
        header('Location: payment_return.php?ref=' . rawurlencode($reference), true, 303);
        exit;
    }
}
setFlash('error', $failureMessage);
header('Location: checkout.php', true, 303);
exit;
