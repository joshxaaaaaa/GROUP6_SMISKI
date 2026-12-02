<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/email_verification.php';

if (empty($_SESSION['pending_verification_user_id'])) {
    header("Location: register.php");
    exit;
}

$userId = (int) $_SESSION['pending_verification_user_id'];
$email = $_SESSION['pending_verification_email'] ?? '';

$db = getDB();

$stmt = $db->prepare("
    SELECT id, full_name, email, email_verified_at
    FROM users
    WHERE id = ? AND role = 'customer'
");
$stmt->execute([$userId]);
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
$resendWait = getVerificationOTPResendWait($userId);

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'resend'
) {
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Your session has expired. Please refresh the page.';
    } else {
        $resendWait = getVerificationOTPResendWait($userId);

        if ($resendWait > 0) {
            $error = "Please wait {$resendWait} seconds before requesting another code.";
        } else {
            $sent = sendVerificationOTP(
                $userId,
                $user['email'],
                $user['full_name']
            );

            if ($sent) {
                setFlash('success', 'A new verification code has been sent to your email.');
                header("Location: verify_otp.php");
                exit;
            }

            $error = 'Unable to send a new verification code. Please try again.';
        }
    }

} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $otp = trim($_POST['otp'] ?? '');

    if (!preg_match('/^[0-9]{6}$/', $otp)) {
        $error = 'Please enter a valid six-digit verification code.';
    } else {
        try {
            $db->beginTransaction();

            $stmt = $db->prepare("
                SELECT *,
                    (expires_at > NOW()) AS not_expired
                FROM email_verification_otps
                WHERE user_id = ?
                  AND used_at IS NULL
                ORDER BY id DESC
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$userId]);
            $otpRecord = $stmt->fetch();

            if (!$otpRecord) {
                $db->rollBack();
                $error = 'No active verification code found. Please request a new one.';
            } elseif (!(bool) $otpRecord['not_expired']) {
                $db->rollBack();
                $error = 'Your verification code has expired. Please request a new one.';
            } elseif ((int) $otpRecord['attempts'] >= 5) {
                $stmt = $db->prepare("
                    UPDATE email_verification_otps
                    SET used_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$otpRecord['id']]);

                $db->commit();
                $error = 'Maximum attempts reached. Please request a new code.';
            } elseif (!password_verify($otp, $otpRecord['otp_hash'])) {
                $newAttempts = (int) $otpRecord['attempts'] + 1;

                $stmt = $db->prepare("
                    UPDATE email_verification_otps
                    SET attempts = ?,
                        used_at = CASE WHEN ? >= 5 THEN NOW() ELSE used_at END
                    WHERE id = ?
                ");

                $stmt->execute([
                    $newAttempts,
                    $newAttempts,
                    $otpRecord['id']
                ]);

                $db->commit();

                $remaining = max(0, 5 - $newAttempts);

                $error = $remaining > 0
                    ? "Incorrect verification code. You have {$remaining} attempt(s) remaining."
                    : 'Maximum attempts reached. Please request a new code.';

            } else {
                $stmt = $db->prepare("
                    UPDATE email_verification_otps
                    SET used_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$otpRecord['id']]);

                $stmt = $db->prepare("
                    UPDATE users
                    SET email_verified_at = NOW(),
                        status = 'active'
                    WHERE id = ?
                      AND role = 'customer'
                      AND email_verified_at IS NULL
                ");

                $stmt->execute([$userId]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Unable to activate the customer account.'
                    );
                }

                $db->commit();

                unset(
                    $_SESSION['pending_verification_user_id'],
                    $_SESSION['pending_verification_email']
                );

                setFlash(
                    'success',
                    'Your email has been verified! You can now log in.'
                );

                header("Location: login.php");
                exit;
            }

        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            error_log('Email verification error: ' . $e->getMessage());
            $error = 'Something went wrong. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Email - Project Smiski</title>

    <script>
        (function () {
            try {
                if (localStorage.getItem('smiski-theme') === 'glow') {
                    document.documentElement.setAttribute('data-theme', 'glow');
                }
            } catch (e) {}
        })();
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="../assets/css/smiski.css">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
</head>

<body>

<main class="auth-page">
    <div class="auth-card">

        <div class="auth-head">
            <a href="index.php">
                <img src="../assets/ecommerce-logo.png" alt="Project Smiski logo">
            </a>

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

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" action="verify_otp.php">
            <?= csrfField() ?>

            <div class="field">
                <label for="otp">Verification code</label>

                <input
                    type="text"
                    id="otp"
                    name="otp"
                    class="input"
                    required
                    minlength="6"
                    maxlength="6"
                    pattern="[0-9]{6}"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    placeholder="Enter 6-digit OTP"
                    autofocus
                >
            </div>

            <div class="btn-row">
                <button type="submit" class="btn btn-primary btn-lg">
                    <i class="fa-solid fa-envelope-circle-check"></i>
                    Verify Email
                </button>
            </div>
        </form>

        <form method="POST" action="verify_otp.php"
            style="margin-top: 1rem; text-align: center;">

            <?= csrfField() ?>

            <input type="hidden" name="action" value="resend">

            <button
                type="submit"
                id="resendButton"
                class="btn btn-secondary btn-block"
                data-wait="<?= $resendWait ?>"
                <?= $resendWait > 0 ? 'disabled' : '' ?>
            >
                Resend verification code
            </button>
        </form>

        <p style="text-align:center; font-size:.85rem; margin-top:.5rem;"
        id="resendMessage"></p>

        <div class="auth-links" style="justify-content:center;">
            <span class="muted">
                Already have an account?
                <a href="login.php">Log in</a>
            </span>
        </div>

    </div>
</main>

<script>
(function () {
    const button = document.getElementById('resendButton');
    const message = document.getElementById('resendMessage');

    if (!button) return;

    let remaining = parseInt(button.dataset.wait || '0', 10);

    function updateCountdown() {
        if (remaining <= 0) {
            button.disabled = false;
            button.textContent = 'Resend verification code';
            message.textContent = '';
            return;
        }

        button.disabled = true;
        button.textContent = `Resend code in ${remaining}s`;
        message.textContent = 'Please wait before requesting another code.';

        remaining--;
        setTimeout(updateCountdown, 1000);
    }

    updateCountdown();
})();
</script>
</body>
</html>