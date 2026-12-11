<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/email_verification.php';
require_once __DIR__ . '/../config/policy_consent.php';

if (empty($_SESSION['pending_verification_user_id'])) {
    header("Location: register.php");
    exit;
}

$userId = (int)$_SESSION['pending_verification_user_id'];
$email = (string)($_SESSION['pending_verification_email'] ?? '');
$db = getDB();

$stmt = $db->prepare("
    SELECT id, full_name, email, phone, address, profile_picture, email_verified_at
    FROM users
    WHERE id = ?
      AND email = ?
      AND role = 'customer'
");
$stmt->execute([$userId, $email]);
$user = $stmt->fetch();

if (!$user || $user['email_verified_at'] !== null) {
    unset(
        $_SESSION['pending_verification_user_id'],
        $_SESSION['pending_verification_email']
    );
    header("Location: login.php");
    exit;
}

$error = getFlash('error');
$success = getFlash('success');
$errors = [];
$resendWait = max(
    getVerificationOTPResendWait($userId),
    getOtpRequestCooldown($db, 'signup')
);
$expiryRemaining = getVerificationOTPExpiryRemaining($userId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = MSG_SESSION_EXPIRED;
        http_response_code(403);
    } elseif (($_POST['action'] ?? 'verify') === 'resend') {
        $resendWait = max(
            getVerificationOTPResendWait($userId),
            getOtpRequestCooldown($db, 'signup')
        );

        if ($resendWait > 0) {
            $error = "Please wait {$resendWait} seconds before requesting another code.";
            http_response_code(429);
        } else {
            try {
                $limit = reserveOtpRequestLimit($db, 'signup');

                if (!$limit['allowed']) {
                    $error = $limit['reason'] === 'cooldown'
                        ? 'Please wait ' . $limit['remaining_seconds'] . ' seconds before requesting another code.'
                        : 'You have requested too many verification codes. Please try again in '
                            . $limit['remaining_minutes'] . ' minutes.';
                    http_response_code(429);
                } else {
                    $result = sendVerificationOTP(
                        $userId,
                        $user['email'],
                        $user['full_name'],
                        true
                    );

                    if ($result['status'] === 'sent') {
                        setFlash('success', 'A new verification code has been sent to your email.');
                        header("Location: verify_otp.php");
                        exit;
                    }

                    if ($result['status'] === 'cooldown') {
                        $wait = (int)$result['remaining_seconds'];
                        $error = "Please wait {$wait} seconds before requesting another code.";
                        http_response_code(429);
                    } elseif ($result['status'] === 'rate_limited') {
                        $error = 'You have requested too many verification codes. Please try again in '
                            . (int)$result['remaining_minutes'] . ' minutes.';
                        http_response_code(429);
                    } else {
                        $error = "We couldn't send your verification code right now. Please try again later.";
                        http_response_code(503);
                    }
                }
            } catch (Throwable $e) {
                error_log('Email verification resend failed (' . get_class($e) . ').');
                $error = "We couldn't send your verification code right now. Please try again later.";
                http_response_code(503);
            }
        }
    } else {
        $otp = $_POST['otp'] ?? '';

        if (!is_string($otp) || trim($otp) === '') {
            $errors['otp'] = 'Please enter the verification code sent to your email.';
            http_response_code(422);
        } elseif (!preg_match('/^[0-9]{6}$/', $otp)) {
            $errors['otp'] = 'Please enter a valid 6-digit verification code.';
            http_response_code(422);
        } else {
            try {
                $db->beginTransaction();

                $stmt = $db->prepare("
                    SELECT id
                    FROM users
                    WHERE id = ?
                      AND role = 'customer'
                      AND status = 'inactive'
                      AND email_verified_at IS NULL
                    FOR UPDATE
                ");
                $stmt->execute([$userId]);

                if (!$stmt->fetch()) {
                    throw new RuntimeException('Pending customer account is no longer available.');
                }

                $stmt = $db->prepare("
                    SELECT id, otp_hash, expires_at, attempts, used_at,
                           (expires_at > NOW()) AS not_expired
                    FROM email_verification_otps
                    WHERE user_id = ?
                    ORDER BY id DESC
                    LIMIT 1
                    FOR UPDATE
                ");
                $stmt->execute([$userId]);
                $otpRecord = $stmt->fetch();

                if (!$otpRecord) {
                    $db->rollBack();
                    $errors['otp'] = 'Your verification code has expired. Please request a new one.';
                    http_response_code(422);
                } elseif (!(bool)$otpRecord['not_expired']) {
                    if ($otpRecord['used_at'] === null) {
                        $stmt = $db->prepare("
                            UPDATE email_verification_otps
                            SET used_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$otpRecord['id']]);
                    }
                    $db->commit();
                    $errors['otp'] = 'Your verification code has expired. Please request a new one.';
                    http_response_code(422);
                } elseif ((int)$otpRecord['attempts'] >= 5) {
                    if ($otpRecord['used_at'] === null) {
                        $stmt = $db->prepare("
                            UPDATE email_verification_otps
                            SET used_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$otpRecord['id']]);
                    }
                    $db->commit();
                    $errors['otp'] = 'You have exceeded the maximum verification attempts. Please request a new code.';
                    http_response_code(429);
                } elseif ($otpRecord['used_at'] !== null) {
                    $db->rollBack();
                    $errors['otp'] = password_verify($otp, $otpRecord['otp_hash'])
                        ? 'This verification code has already been used. Please request a new one.'
                        : 'Invalid verification code. Please check your email and try again.';
                    http_response_code(422);
                } elseif (!password_verify($otp, $otpRecord['otp_hash'])) {
                    $newAttempts = (int)$otpRecord['attempts'] + 1;
                    $stmt = $db->prepare("
                        UPDATE email_verification_otps
                        SET attempts = ?,
                            used_at = CASE WHEN ? >= 5 THEN NOW() ELSE used_at END
                        WHERE id = ?
                    ");
                    $stmt->execute([$newAttempts, $newAttempts, $otpRecord['id']]);
                    $db->commit();

                    $errors['otp'] = $newAttempts >= 5
                        ? 'You have exceeded the maximum verification attempts. Please request a new code.'
                        : 'Invalid verification code. Please check your email and try again.';
                    http_response_code($newAttempts >= 5 ? 429 : 422);
                } else {
                    $stmt = $db->prepare("
                        UPDATE email_verification_otps
                        SET used_at = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$otpRecord['id']]);

                    if (!hasAnyPolicyConsent($db, $userId)) {
                        throw new RuntimeException('Pending registration has no recorded policy consent.');
                    }

                    $stmt = $db->prepare("
                        UPDATE users
                        SET email_verified_at = NOW(),
                            status = 'active'
                        WHERE id = ?
                          AND role = 'customer'
                          AND status = 'inactive'
                          AND email_verified_at IS NULL
                    ");
                    $stmt->execute([$userId]);

                    if ($stmt->rowCount() !== 1) {
                        throw new RuntimeException('Customer account activation failed.');
                    }

                    $db->commit();
                    session_regenerate_id(true);
                    unset(
                        $_SESSION['csrf_token'],
                        $_SESSION['pending_verification_user_id'],
                        $_SESSION['pending_verification_email']
                    );
                    $_SESSION['user_id'] = (int)$user['id'];
                    $_SESSION['user_name'] = $user['full_name'];
                    $_SESSION['user_email'] = $user['email'];
                    $_SESSION['user_role'] = 'customer';
                    $_SESSION['user_phone'] = $user['phone'] ?? '';
                    $_SESSION['user_address'] = $user['address'] ?? '';
                    $_SESSION['user_profile_picture'] = $user['profile_picture'] ?? '';
                    unset($_SESSION['cart_synced_for']);
                    header("Location: welcome.php", true, 303);
                    exit;
                }
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                error_log('Email verification failed (' . get_class($e) . ').');
                $error = MSG_SERVER_ERROR;
                http_response_code(500);
            }
        }
    }

    $resendWait = max(
        getVerificationOTPResendWait($userId),
        getOtpRequestCooldown($db, 'signup')
    );
    $expiryRemaining = getVerificationOTPExpiryRemaining($userId);
}
?>
<?php
$pageShell = 'standalone';
$pageTitle = 'Verify Email - Project Smiski';
include __DIR__ . '/includes/header.php';
?>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/smiski.css">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-motion.css') ?>">
</head>
<body>
<main class="auth-page">
    <div class="auth-card">
        <div class="auth-head">
            <a href="index.php"><img src="../assets/ecommerce-logo.png" alt="Project Smiski logo"></a>
            <h1>Verify your email</h1>
            <p>Enter the six-digit verification code sent to:</p>
            <strong><?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?></strong>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success" role="status">
                <i class="fa-solid fa-circle-check"></i>
                <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <p id="otpExpiryCountdown" data-seconds="<?= $expiryRemaining ?>" class="muted" style="text-align:center;"></p>

        <form method="POST" action="verify_otp.php">
            <?= csrfField() ?>
            <div class="field">
                <label for="otp">Verification code</label>
                <input
                    type="text"
                    id="otp"
                    name="otp"
                    data-input-mask="digits"
                    class="input<?= invalidClass($errors, 'otp') ?>"
                    <?= invalidAttr($errors, 'otp') ?>
                    required
                    minlength="6"
                    maxlength="6"
                    pattern="[0-9]{6}"
                    data-msg-required="Please enter the verification code sent to your email."
                    data-msg-pattern="Please enter a valid 6-digit verification code."
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    placeholder="Enter 6-digit code"
                    autofocus
                >
                <?= fieldError($errors, 'otp') ?>
            </div>
            <div class="btn-row">
                <button type="submit" class="btn btn-primary btn-lg">
                    <i class="fa-solid fa-envelope-circle-check"></i> Verify Email
                </button>
            </div>
        </form>

        <form method="POST" action="verify_otp.php" style="margin-top:1rem;text-align:center;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="resend">
            <button type="submit" id="resendButton" class="btn btn-secondary btn-block" data-seconds="<?= $resendWait ?>" <?= $resendWait > 0 ? 'disabled' : '' ?>>
                Resend verification code
            </button>
            <p id="resendCountdown" class="muted" style="font-size:.85rem;margin-top:.5rem;"></p>
        </form>

        <div class="auth-links" style="justify-content:center;">
            <span class="muted">Already have an account? <a href="login.php">Log in</a></span>
        </div>
    </div>
</main>
<script src="../assets/js/form-validation.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/form-validation.js') ?>"></script>
<script src="../assets/js/otp-workflow.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
