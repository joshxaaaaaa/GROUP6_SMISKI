<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

if (!isCustomerLoggedIn()) {
    $_SESSION['redirect_after_login'] = 'success.php';
    $_SESSION['login_prompt'] = 'Please log in to view your recent order.';
    header("Location: login.php", true, 303);
    exit;
}

$orderInfo = $_SESSION['latest_order'] ?? null;
if (
    !is_array($orderInfo)
    || !isset($orderInfo['order_number'], $orderInfo['total_amount'], $orderInfo['payment_method'])
    || !is_string($orderInfo['order_number'])
    || !preg_match('/\AORD-\d{8}-\d{4}\z/', $orderInfo['order_number'])
    || !is_numeric($orderInfo['total_amount'])
    || !is_string($orderInfo['payment_method'])
    || $orderInfo['payment_method'] === ''
) {
    unset($_SESSION['latest_order']);
    setFlash('error', 'No recent order was found. Check your order history for your latest order.');
    header("Location: orders.php", true, 303);
    exit;
}
unset($_SESSION['latest_order']);
$pageShell = 'standalone';
$pageTitle = 'Order placed - Project Smiski';
?>
<?php include __DIR__ . '/includes/header.php'; ?>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-motion.css') ?>">
</head>
<body>

<main class="success-wrap">
    <div class="success-card">
        <a href="home.php" class="success-store-link aqua-back-button" aria-label="Back to the store" title="Back to the store">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
        </a>

        <div class="success-badge"><i class="fa-solid fa-check"></i></div>

        <h1 style="font-size: 1.8rem; margin-bottom: .5rem;">Order placed!</h1>
        <p class="muted">Thank you for your purchase. Your order has been placed. You can track its status below.</p>

        <?php if ($orderInfo): ?>
            <?php $receiptEmailSent = !empty($orderInfo['receipt_email_sent']); ?>
            <div class="alert <?= $receiptEmailSent ? 'alert-success' : 'alert-warning' ?>" role="<?= $receiptEmailSent ? 'status' : 'alert' ?>" style="margin-top: 1rem; text-align: left;">
                <i class="fa-solid <?= $receiptEmailSent ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" aria-hidden="true"></i>
                <span>
                    <?= $receiptEmailSent
                        ? 'Your PDF receipt was emailed to your registered email address.'
                        : 'We could not email your receipt. You can still download it below or from your order history.' ?>
                </span>
            </div>
            <div class="receipt">
                <div class="row">
                    <span>Order number</span>
                    <b style="font-family: ui-monospace, Menlo, monospace;"><?= htmlspecialchars($orderInfo['order_number']) ?></b>
                </div>
                <div class="row">
                    <span>Payment method</span>
                    <b><?= htmlspecialchars($orderInfo['payment_method']) ?></b>
                </div>
                <div class="row total">
                    <?php
                    $pMethod = strtolower($orderInfo['payment_method'] ?? '');
                    $isGcash = strpos($pMethod, 'gcash') !== false || strpos($pMethod, 'wallet') !== false;
                    $isCod = strpos($pMethod, 'cod') !== false;
                    ?>
                    <span><?= $isGcash ? 'Amount (Pending Verification)' : ($isCod ? 'Amount Due on Delivery' : 'Total Amount Paid') ?></span>
                    <b class="price">₱<?= number_format($orderInfo['total_amount'], 2) ?></b>
                </div>
            </div>
        <?php else: ?>
            <div style="height: 1.5rem;"></div>
        <?php endif; ?>

        <div style="display: flex; flex-direction: column; gap: .65rem;">

            <?php if ($orderInfo): ?>
                <a href="receipt.php?order_number=<?= rawurlencode($orderInfo['order_number']) ?>"
                    class="btn btn-secondary btn-block">
                    <i class="fa-solid fa-file-pdf"></i>
                    Download Receipt
                </a>
            <?php endif; ?>

            <a href="orders.php" class="btn btn-primary btn-lg btn-block">
                <i class="fa-solid fa-truck-fast"></i> Track my order
            </a>

        </div>
    </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>