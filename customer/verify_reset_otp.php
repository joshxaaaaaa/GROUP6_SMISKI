<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/password_reset.php';

$pendingUserId = (int)($_SESSION['password_reset_user_id'] ?? 0);
$pendingEmail = $_SESSION['password_reset_email'] ?? '';
$requestedAt = (int)($_SESSION['password_reset_requested_at'] ?? 0);

if (!is_string($pendingEmail) || $pendingEmail === '' || $requestedAt <= 0) {
    header("Location: forgot_password.php");
    exit;
}

$db = getDB();
$user = null;

if ($pendingUserId > 0) {
    $stmt = $db->prepare("
        SELECT id, full_name, email
        FROM users
        WHERE id = ?
          AND email = ?
          AND role = 'customer'
          AND status = 'active'
          AND email_verified_at IS NOT NULL
        LIMIT 1
    ");
    $stmt->execute([$pendingUserId, $pendingEmail]);
    $user = $stmt->fetch();
}

$error = getFlash('error');
$success = getFlash('success');
$errors = [];
$resendWait = getOtpRequestCooldown($db, 'password_reset');
$expiryRemaining = max(0, 300 - max(0, time() - $requestedAt));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = MSG_SESSION_EXPIRED;
        http_response_code(403);
    } elseif (($_POST['action'] ?? 'verify') === 'resend') {
        try {
            $limit = reserveOtpRequestLimit($db, 'password_reset');
            if (!$limit['allowed']) {
                if ($limit['reason'] === 'cooldown') {
                    $error = 'Please wait ' . $limit['remaining_seconds']
                        . ' seconds before requesting another code.';
                } else {
                    $error = 'You have requested too many verification codes. Please try again in '
                        . $limit['remaining_minutes'] . ' minutes.';
                }
                http_response_code(429);
            } else {
                $_SESSION['password_reset_requested_at'] = time();
                $_SESSION['password_reset_attempts'] = 0;

                if ($user) {
                    $otpResult = sendPasswordResetOTP(
                        (int)$user['id'],
                        $user['email'],
                        $user['full_name'],
                        true
                    );

                    if ($otpResult['status'] !== 'sent') {
                        $_SESSION['password_reset_user_id'] = 0;
                        $user = null;
                    }
                }

                setFlash(
                    'success',
                    'If an account exists for this email address, a verification code will be sent.'
                );
                header("Location: verify_reset_otp.php");
                exit;
            }
        } catch (Throwable $e) {
            error_log('Password-reset resend failed (' . get_class($e) . ').');
            $error = "We couldn't process your request right now. Please try again later.";
            http_response_code(503);
        }
    } else {
        $otp = $_POST['otp'] ?? '';

        if (!is_string($otp) || trim($otp) === '') {
            $errors['otp'] = 'Please enter the verification code sent to your email.';
            http_response_code(422);
        } elseif (!preg_match('/^[0-9]{6}$/', $otp)) {
            $errors['otp'] = 'Please enter a valid 6-digit verification code.';
            http_response_code(422);
        } elseif ($expiryRemaining === 0) {
            $errors['otp'] = 'Your verification code has expired. Please request a new one.';
            http_response_code(422);
        } elseif (!$user) {
            $attempts = (int)($_SESSION['password_reset_attempts'] ?? 0) + 1;
            $_SESSION['password_reset_attempts'] = $attempts;
            $errors['otp'] = $attempts >= 5
                ? 'You have exceeded the maximum verification attempts. Please request a new code.'
                : 'Invalid verification code. Please check your email and try again.';
            http_response_code($attempts >= 5 ? 429 : 422);
        } else {
            try {
                $db->beginTransaction();

                $stmt = $db->prepare("
                    SELECT id
                    FROM users
                    WHERE id = ?
                      AND email = ?
                      AND role = 'customer'
                      AND status = 'active'
                      AND email_verified_at IS NOT NULL
                    FOR UPDATE
                ");
                $stmt->execute([$pendingUserId, $pendingEmail]);

                if (!$stmt->fetch()) {
                    throw new RuntimeException('Customer account is no longer eligible.');
                }

                $stmt = $db->prepare("
                    SELECT id, otp_hash, expires_at, attempts, used_at,
                           (expires_at > NOW()) AS not_expired
                    FROM password_reset_otps
                    WHERE user_id = ?
                    ORDER BY id DESC
                    LIMIT 1
                    FOR UPDATE
                ");
                $stmt->execute([$pendingUserId]);
                $otpRecord = $stmt->fetch();

                if (!$otpRecord) {
                    $db->rollBack();
                    $attempts = (int)($_SESSION['password_reset_attempts'] ?? 0) + 1;
                    $_SESSION['password_reset_attempts'] = $attempts;
                    $errors['otp'] = $attempts >= 5
                        ? 'You have exceeded the maximum verification attempts. Please request a new code.'
                        : 'Invalid verification code. Please check your email and try again.';
                    http_response_code($attempts >= 5 ? 429 : 422);
                } elseif (!(bool)$otpRecord['not_expired']) {
                    if ($otpRecord['used_at'] === null) {
                        $stmt = $db->prepare("
                            UPDATE password_reset_otps
                            SET used_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$otpRecord['id']]);
                    }
                    $db->commit();
                    $errors['otp'] = 'Invalid verification code. Please check your email and try again.';
                    http_response_code(422);
                } elseif ((int)$otpRecord['attempts'] >= 5) {
                    $_SESSION['password_reset_attempts'] = 5;
                    if ($otpRecord['used_at'] === null) {
                        $stmt = $db->prepare("
                            UPDATE password_reset_otps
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
                    if (password_verify($otp, $otpRecord['otp_hash'])) {
                        $errors['otp'] = 'This verification code has already been used. Please request a new one.';
                    } else {
                        $attempts = (int)($_SESSION['password_reset_attempts'] ?? 0) + 1;
                        $_SESSION['password_reset_attempts'] = $attempts;
                        $errors['otp'] = $attempts >= 5
                            ? 'You have exceeded the maximum verification attempts. Please request a new code.'
                            : 'Invalid verification code. Please check your email and try again.';
                    }
                    http_response_code(
                        isset($attempts) && $attempts >= 5 ? 429 : 422
                    );
                } elseif (!password_verify($otp, $otpRecord['otp_hash'])) {
                    $newAttempts = max(
                        (int)$otpRecord['attempts'] + 1,
                        (int)($_SESSION['password_reset_attempts'] ?? 0) + 1
                    );
                    $_SESSION['password_reset_attempts'] = $newAttempts;
                    $stmt = $db->prepare("
                        UPDATE password_reset_otps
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
                        UPDATE password_reset_otps
                        SET used_at = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$otpRecord['id']]);
                    $db->commit();

                    session_regenerate_id(true);
                    unset(
                        $_SESSION['csrf_token'],
                        $_SESSION['password_reset_user_id'],
                        $_SESSION['password_reset_email'],
                        $_SESSION['password_reset_requested_at'],
                        $_SESSION['password_reset_attempts']
                    );
                    $_SESSION['password_reset_verified_user_id'] = $pendingUserId;
                    $_SESSION['password_reset_verified_at'] = time();
                    setFlash('success', 'Your email has been verified. You can now set a new password.');
                    header("Location: reset_password.php");
                    exit;
                }
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                error_log('Password-reset OTP verification failed (' . get_class($e) . ').');
                $error = "We couldn't process your request right now. Please try again later.";
                http_response_code(500);
            }
        }
    }

    $resendWait = getOtpRequestCooldown($db, 'password_reset');
    $expiryRemaining = max(0, 300 - max(0, time() - (int)($_SESSION['password_reset_requested_at'] ?? 0)));
}
?>
<?php
$pageShell = 'standalone';
$pageTitle = 'Verify Reset Code - Project Smiski';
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
            <h1>Verify Your Identity</h1>
            <p>Enter the six-digit password-reset code sent to your email address.</p>
            <strong><?= htmlspecialchars($pendingEmail, ENT_QUOTES, 'UTF-8') ?></strong>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success" role="status">
                <i class="fa-solid fa-circle-check"></i>
                <span><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <p id="otpExpiryCountdown" data-seconds="<?= $expiryRemaining ?>" class="muted" style="text-align:center;"></p>

        <form method="POST" action="verify_reset_otp.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="verify">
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
            <button type="submit" class="btn btn-primary btn-lg btn-block">
                <i class="fa-solid fa-shield-halved"></i> Verify Code
            </button>
        </form>

        <form method="POST" action="verify_reset_otp.php" style="margin-top:1rem;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="resend">
            <button type="submit" id="resendButton" class="btn btn-secondary btn-block" data-seconds="<?= $resendWait ?>" <?= $resendWait > 0 ? 'disabled' : '' ?>>
                Resend verification code
            </button>
            <p id="resendCountdown" class="muted" style="text-align:center;font-size:.85rem;margin-top:.5rem;"></p>
        </form>

        <div class="auth-links" style="justify-content:center;">
            <a href="forgot_password.php" class="aqua-back-button"><i class="fa-solid fa-arrow-left"></i> Back to Forgot Password</a>
        </div>
    </div>
</main>
<script src="../assets/js/form-validation.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/form-validation.js') ?>"></script>
<script src="../assets/js/otp-workflow.js"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
