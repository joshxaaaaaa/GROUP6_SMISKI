<?php
/**
 * PayMongo cancel_url: the customer left the PayMongo page without paying.
 * The PayMongo session is expired so it can no longer be paid, and no order is created.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/payment.php';

$db = getDB();
$reference = is_string($_GET['ref'] ?? null) ? $_GET['ref'] : '';
$checkout = paymentCheckoutByReference($db, $reference);

if ($checkout === null) {
    setFlash('error', 'Your payment was cancelled. No order was placed.');
    header('Location: checkout.php', true, 303);
    exit;
}
if (isCustomerLoggedIn() && (int)$_SESSION['user_id'] !== (int)$checkout['customer_id']) {
    renderErrorPage(403, MSG_UNAUTHORIZED);
    exit;
}

if ($checkout['status'] === 'paid' || !paymongoCancelCheckout($db, $checkout)) {
    // It was paid after all (e.g. paid in another tab): show the confirmed order.
    header('Location: payment_return.php?ref=' . rawurlencode($reference), true, 303);
    exit;
}

logActivity((int)$checkout['customer_id'], 'PAYMENT_CANCELLED', 'Customer cancelled a PayMongo payment of ₱'
    . number_format($checkout['amount_centavos'] / 100, 2) . '. No order was created.');
setFlash('error', 'Payment cancelled. No order was placed and you were not charged. You can try again or choose Cash on Delivery.');
header('Location: checkout.php', true, 303);
exit;
