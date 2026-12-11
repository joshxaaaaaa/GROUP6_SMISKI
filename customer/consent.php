<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/policy_consent.php';

if (!isCustomerLoggedIn() || isAdminLoggedIn()) {
    setFlash('error', 'Please log in to review the current policies.');
    header('Location: login.php');
    exit;
}

$db = getDB();
$userId = (int)$_SESSION['user_id'];
$versions = getActivePolicyVersions();
$revisionSnapshot = getPolicyRevisionSnapshot();

if (hasCurrentPolicyConsent($db, $userId)) {
    header('Location: home.php');
    exit;
}

$latestConsent = getLatestPolicyConsent($db, $userId);
$termsUpdated = !$latestConsent
    || $latestConsent['terms_version'] !== $versions['terms']['version'];
$privacyUpdated = !$latestConsent
    || $latestConsent['privacy_version'] !== $versions['privacy']['version'];
$error = getFlash('error');
$info = getFlash('info');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['policy_acknowledgment_snapshot'] = $revisionSnapshot;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $policySnapshotCurrent = isCurrentPolicyRevisionSnapshot($_SESSION['policy_acknowledgment_snapshot'] ?? null);
    if (!$policySnapshotCurrent) {
        $_SESSION['policy_acknowledgment_snapshot'] = $revisionSnapshot;
    }

    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = MSG_SESSION_EXPIRED;
        http_response_code(403);
    } elseif (($_POST['policy_consent'] ?? '') !== '1') {
        $error = 'You must agree to the Terms of Service and Privacy Policy before continuing.';
        http_response_code(422);
    } elseif (!$policySnapshotCurrent) {
        $error = 'The policies have changed. Please review the current versions and submit again.';
        http_response_code(409);
    } else {
        try {
            recordPolicyConsent($db, $userId, 'updated_policy_acknowledgment');
            unset($_SESSION['policy_acknowledgment_snapshot']);
            setFlash('success', 'Your acceptance has been recorded. You can continue using your account.');
            header('Location: home.php');
            exit;
        } catch (Throwable $e) {
            error_log('Updated policy consent could not be recorded (' . get_class($e) . ').');
            $error = MSG_SERVER_ERROR;
            http_response_code(500);
        }
    }
}
?>
<?php
$pageShell = 'standalone';
$pageTitle = 'Review updated policies - Project Smiski';
include __DIR__ . '/includes/header.php';
?>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-motion.css') ?>">
</head>
<body>
<main class="auth-page">
    <div class="auth-card">
        <div class="auth-head">
            <a href="home.php" title="Project Smiski home"><img src="../assets/ecommerce-logo.png" alt="Project Smiski logo"></a>
            <h1>Review our current policies</h1>
            <p>Accept the current documents to continue using your account.</p>
        </div>

        <?php if ($info): ?>
            <div class="alert alert-info" role="status"><i class="fa-solid fa-circle-info"></i> <span><?= htmlspecialchars($info, ENT_QUOTES, 'UTF-8') ?></span></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span></div>
        <?php endif; ?>

        <div class="policy-page" style="margin:0 auto 1.5rem;padding:0;">
            <?php if ($termsUpdated): ?>
                <p>The <a href="terms.php" target="_blank" rel="noopener"><strong>Terms of Service</strong></a> have been updated and require review. Current version: <?= htmlspecialchars($versions['terms']['version'], ENT_QUOTES, 'UTF-8') ?>, effective <?= htmlspecialchars($versions['terms']['effective_date'], ENT_QUOTES, 'UTF-8') ?>.</p>
            <?php endif; ?>
            <?php if ($privacyUpdated): ?>
                <p>The <a href="privacy.php" target="_blank" rel="noopener"><strong>Privacy Policy</strong></a> has been updated and requires review. Current version: <?= htmlspecialchars($versions['privacy']['version'], ENT_QUOTES, 'UTF-8') ?>, effective <?= htmlspecialchars($versions['privacy']['effective_date'], ENT_QUOTES, 'UTF-8') ?>.</p>
            <?php endif; ?>
        </div>

        <form method="POST" action="consent.php">
            <?= csrfField() ?>
            <div class="field">
                <div id="policyConsentRow" style="display:flex;align-items:flex-start;gap:.55rem;">
                    <input type="checkbox" id="policy_consent" name="policy_consent" value="1" required aria-describedby="policyConsentText" data-error-target="#policyConsentRow" data-msg-required="You must agree to the Terms of Service and Privacy Policy before continuing." style="width:auto;margin-top:.25rem;flex:0 0 auto;">
                    <div id="policyConsentText">
                        <label for="policy_consent" style="font-weight:400;">By continuing, you agree to our</label>
                        <a href="terms.php" target="_blank" rel="noopener"><strong>Terms of Service</strong></a>
                        and
                        <a href="privacy.php" target="_blank" rel="noopener"><strong>Privacy Policy</strong></a>.
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block">Accept and continue</button>
        </form>

        <div class="auth-links" style="justify-content:center;">
            <a href="logout.php">Log out</a>
        </div>
    </div>
</main>
<script src="../assets/js/form-validation.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
