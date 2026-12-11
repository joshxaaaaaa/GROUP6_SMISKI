<?php
require_once __DIR__ . '/../config/db.php';

if (!isAdminLoggedIn()) {
    http_response_code(403);
    exit;
}

$adminId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
if ($adminId === false || $adminId < 1) {
    http_response_code(403);
    exit;
}

$db = getDB();
$adminStmt = $db->prepare("SELECT 1 FROM users WHERE id = ? AND role = 'admin' AND status = 'active' LIMIT 1");
$adminStmt->execute([$adminId]);
if (!$adminStmt->fetchColumn()) {
    http_response_code(403);
    exit;
}

if (array_diff(array_keys($_GET), ['order_id'])) {
    http_response_code(404);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$rawOrderId = $_GET['order_id'] ?? null;
if (!is_string($rawOrderId) || !preg_match('/\A[1-9][0-9]*\z/', $rawOrderId)) {
    http_response_code(404);
    exit;
}

$orderStmt = $db->prepare('SELECT payment_receipt FROM orders WHERE id = ? LIMIT 1');
$orderStmt->execute([(int)$rawOrderId]);
$storedPath = $orderStmt->fetchColumn();
if (!is_string($storedPath) || $storedPath === '') {
    http_response_code(404);
    exit;
}

$filename = receiptFilenameFromStoredPath($storedPath);
if ($filename === null) {
    http_response_code(404);
    exit;
}

$resolvedReceiptPath = resolveStoredUploadPath($storedPath);
if ($resolvedReceiptPath === null) {
    http_response_code(404);
    exit;
}

$receiptPath = __DIR__ . '/../' . str_replace('/', DIRECTORY_SEPARATOR, $resolvedReceiptPath);
if (is_link($receiptPath)) {
    http_response_code(404);
    exit;
}

$realReceiptDirectory = realpath(dirname($receiptPath));
$realReceiptPath = realpath($receiptPath);
if (
    $realReceiptDirectory === false
    || $realReceiptPath === false
    || !is_file($realReceiptPath)
    || !pathIsWithinDirectory($realReceiptPath, $realReceiptDirectory)
) {
    http_response_code(404);
    exit;
}

$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
$allowedReceiptMimes = [
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png' => ['image/png'],
    'webp' => ['image/webp'],
    'heic' => ['image/heic'],
    'heif' => ['image/heif'],
    'avif' => ['image/avif'],
    'bmp' => ['image/bmp', 'image/x-ms-bmp'],
    'tiff' => ['image/tiff'],
];
$mimeType = detectMimeType($realReceiptPath);
$fileSize = filesize($realReceiptPath);
if (
    !isset($allowedReceiptMimes[$extension])
    || !in_array($mimeType, $allowedReceiptMimes[$extension], true)
    || $fileSize === false
) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string)$fileSize);
header('Content-Disposition: inline; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
readfile($realReceiptPath);
