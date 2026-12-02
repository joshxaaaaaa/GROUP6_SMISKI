<?php

error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/password_reset.php';

$pendingUserId = (int)($_SESSION['password_reset_user_id'] ?? 0);
$pendingEmail = $_SESSION['password_reset_email'] ?? '';

if ($pendingEmail === '') {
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? 'verify';

    if ($action === 'resend') {

        if ($user) {
            sendPasswordResetOTP(
                (int)$user['id'],
                $user['email'],
                $user['full_name']
            );
        }

        setFlash(
            'success',
            'If your account is eligible and the resend limit has passed, a new code will be emailed. Please check your inbox.'
        );

        header("Location: verify_reset_otp.php");
        exit;
    }

    if ($action === 'verify') {

        $otp = trim($_POST['otp'] ?? '');

        if (!preg_match('/^[0-9]{6}$/', $otp)) {

            $error = 'Please enter a valid six-digit verification code.';

        } elseif (!$user) {

            $error = 'The verification code is invalid or expired. Please request a new one.';

        } else {

            try {
                $db->beginTransaction();

                $stmt = $db->prepare("
                    SELECT id
                    FROM users
                    WHERE id = ?
                      AND role = 'customer'
                      AND status = 'active'
                      AND email_verified_at IS NOT NULL
                    FOR UPDATE
                ");

                $stmt->execute([$pendingUserId]);

                if (!$stmt->fetch()) {
                    throw new RuntimeException('Customer account is no longer eligible.');
                }

                $stmt = $db->prepare("
                    SELECT *,
                        (expires_at > NOW()) AS not_expired
                    FROM password_reset_otps
                    WHERE user_id = ?
                      AND used_at IS NULL
                    ORDER BY id DESC
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute([$pendingUserId]);
                $otpRecord = $stmt->fetch();

                if (!$otpRecord) {

                    $db->rollBack();
                    $error = 'The verification code is invalid or expired. Please request a new one.';

                } elseif (!(bool)$otpRecord['not_expired']) {

                    $stmt = $db->prepare("
                        UPDATE password_reset_otps
                        SET used_at = NOW()
                        WHERE id = ?
                    ");

                    $stmt->execute([$otpRecord['id']]);
                    $db->commit();

                    $error = 'Your verification code has expired. Please request a new one.';

                } elseif ((int)$otpRecord['attempts'] >= 5) {

                    $stmt = $db->prepare("
                        UPDATE password_reset_otps
                        SET used_at = NOW()
                        WHERE id = ?
                    ");

                    $stmt->execute([$otpRecord['id']]);
                    $db->commit();

                    $error = 'Maximum attempts reached. Please request a new code.';

                } elseif (!password_verify($otp, $otpRecord['otp_hash'])) {

                    $newAttempts = (int)$otpRecord['attempts'] + 1;

                    $stmt = $db->prepare("
                        UPDATE password_reset_otps
                        SET attempts = ?,
                            used_at = CASE
                                WHEN ? >= 5 THEN NOW()
                                ELSE used_at
                            END
                        WHERE id = ?
                    ");

                    $stmt->execute([
                        $newAttempts,
                        $newAttempts,
                        $otpRecord['id']
                    ]);

                    $db->commit();

                    $error = $newAttempts >= 5
                        ? 'Maximum attempts reached. Please request a new code.'
                        : 'Incorrect verification code. Please try again.';

                } else {

                    $stmt = $db->prepare("
                        UPDATE password_reset_otps
                        SET used_at = NOW()
                        WHERE id = ?
                    ");

                    $stmt->execute([$otpRecord['id']]);

                    $db->commit();

                    $_SESSION['password_reset_verified_user_id'] = $pendingUserId;
                    $_SESSION['password_reset_verified_at'] = time();

                    unset(
                        $_SESSION['password_reset_user_id'],
                        $_SESSION['password_reset_email']
                    );

                    header("Location: reset_password.php");
                    exit;
                }

            } catch (Throwable $e) {

                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                error_log('Password-reset OTP verification error: ' . $e->getMessage());

                $error = 'Something went wrong. Please try again.';
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Verify Reset Code - Project Smiski</title>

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

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <link rel="stylesheet" href="../assets/css/smiski.css">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
</head>

<body>

<main class="auth-page">

    <div class="auth-card">

        <div class="auth-head">

            <a href="index.php" title="Back to the store">
                <img src="../assets/ecommerce-logo.png" alt="Project Smiski logo">
            </a>

            <h1>Verify Your Identity</h1>

            <p>
                Enter the six-digit password-reset code
                sent to your email address.
            </p>

            <strong>
                <?= htmlspecialchars($pendingEmail, ENT_QUOTES, 'UTF-8') ?>
            </strong>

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

        <form method="POST" action="verify_reset_otp.php">

            <?= csrfField() ?>

            <input type="hidden" name="action" value="verify">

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

            <button type="submit" class="btn btn-primary btn-lg btn-block">
                <i class="fa-solid fa-shield-halved"></i>
                Verify Code
            </button>

        </form>

        <form method="POST"
              action="verify_reset_otp.php"
              style="margin-top: 1rem;">

            <?= csrfField() ?>

            <input type="hidden" name="action" value="resend">

            <button type="submit" class="btn btn-secondary btn-block">
                <i class="fa-solid fa-rotate"></i>
                Resend Verification Code
            </button>

            <p style="text-align:center; font-size:.85rem; margin-top:.5rem;">
                You can request another code once the 60-second cooldown has passed.
            </p>

        </form>

        <div class="auth-links" style="justify-content:center;">
            <a href="forgot_password.php">
                <i class="fa-solid fa-arrow-left"></i>
                Back to Forgot Password
            </a>
        </div>

    </div>

</main>

</body>
</html>
