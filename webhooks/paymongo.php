<?php
/**
 * PayMongo webhook: https://YOUR-DOMAIN/webhooks/paymongo.php
 * Subscribe it to the event checkout_session.payment.paid and put its secret (whsk_...)
 * in config/payment.local.php as webhook_secret.
 *
 * It confirms paid checkouts even when the customer closes the browser before returning
 * to the store. The payment is re-checked with PayMongo's API before any order is created.
 */

define('SMISKI_SIGNED_WEBHOOK', true);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/payment.php';

function webhookRespond(int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(['message' => $message]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    webhookRespond(405, 'Method not allowed.');
}

$raw = (string)file_get_contents('php://input');
$event = json_decode($raw, true);
if (!is_array($event) || !isset($event['data']['attributes'])) {
    webhookRespond(400, 'Invalid payload.');
}

$attributes = $event['data']['attributes'];
$livemode = !empty($attributes['livemode']);
$signature = (string)($_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '');
if (!paymongoVerifySignature($raw, $signature, paymongoConfig()['webhook_secret'], $livemode)) {
    logAppError('PayMongo webhook signature rejected');
    webhookRespond(401, 'Invalid signature.');
}

if ($livemode !== paymongoIsLive()) {
    webhookRespond(200, 'Ignored: event mode does not match this site.');
}

$eventId = (string)($event['data']['id'] ?? '');
$type = (string)($attributes['type'] ?? '');
$resource = is_array($attributes['data'] ?? null) ? $attributes['data'] : [];
$sessionId = (string)($resource['id'] ?? '');

$db = getDB();
if ($eventId !== '') {
    $seen = $db->prepare('SELECT 1 FROM payment_webhook_events WHERE event_id = ?');
    $seen->execute([$eventId]);
    if ($seen->fetchColumn()) {
        webhookRespond(200, 'Already processed.');
    }
}

if ($type === 'checkout_session.payment.paid' && preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId)) {
    $checkout = paymentCheckoutBySession($db, $sessionId);
    if ($checkout === null) {
        webhookRespond(200, 'Ignored: unknown checkout session.');
    }
    try {
        $result = paymongoFulfilCheckout($db, $checkout);
    } catch (Throwable $e) {
        logAppError('PayMongo webhook fulfilment failed for ' . $sessionId, $e);
        webhookRespond(500, 'Could not process the payment yet.');
    }
    if ($result['status'] !== 'paid' && $result['status'] !== 'needs_review') {
        // PayMongo says paid but the API does not show it yet: ask for a retry.
        webhookRespond(500, 'Payment not visible yet.');
    }
}

if ($eventId !== '') {
    $db->prepare('INSERT IGNORE INTO payment_webhook_events (event_id, event_type, checkout_session_id) VALUES (?, ?, ?)')
        ->execute([mb_substr($eventId, 0, 100), mb_substr($type, 0, 100), $sessionId !== '' ? mb_substr($sessionId, 0, 100) : null]);
}
webhookRespond(200, 'OK');
