<?php

error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

$error = '';
$success = getFlash('success');
$errors = [];

$userId = (int)($_SESSION['password_reset_verified_user_id'] ?? 0);
$verifiedAt = (int)($_SESSION['password_reset_verified_at'] ?? 0);

if (
    $userId <= 0 ||
    $verifiedAt <= 0 ||
    time() < $verifiedAt ||
    (time() - $verifiedAt) > 600
) {
    unset(
        $_SESSION['password_reset_verified_user_id'],
        $_SESSION['password_reset_verified_at'],
        $_SESSION['password_reset_requested_at'],
        $_SESSION['password_reset_attempts']
    );

    setFlash(
        'error',
        'Please verify your email address before resetting your password.'
    );

    header("Location: forgot_password.php");
    exit;
}

$db = getDB();

$stmt = $db->prepare("
    SELECT id, email, full_name
    FROM users
    WHERE id = ?
      AND role = 'customer'
      AND status = 'active'
      AND email_verified_at IS NOT NULL
    LIMIT 1
");

$stmt->execute([$userId]);
$user = $stmt->fetch();

if (!$user) {
    unset(
        $_SESSION['password_reset_verified_user_id'],
        $_SESSION['password_reset_verified_at'],
        $_SESSION['password_reset_requested_at'],
        $_SESSION['password_reset_attempts']
    );

    header("Location: forgot_password.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = MSG_SESSION_EXPIRED;
        http_response_code(403);
    } else {
        $v = new Validator($_POST);
        $password = $v->newPassword('password', [
            'required' => 'Please enter your new password.'
        ]);
        $v->confirmation('password_confirm', $password, [
            'required' => 'Please confirm your new password.'
        ]);
        $errors = $v->errors();

        if ($errors) {
            http_response_code(422);
        } else {
            $hashedPassword = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            if ($hashedPassword === false) {
                $error = "We couldn't reset your password right now. Please try again later.";
                http_response_code(500);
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

                    $stmt->execute([$userId]);

                    if (!$stmt->fetch()) {
                        throw new RuntimeException(
                            'Customer account is no longer eligible.'
                        );
                    }

                    $stmt = $db->prepare("
                        UPDATE users
                        SET password = ?
                        WHERE id = ?
                    ");

                    $stmt->execute([
                        $hashedPassword,
                        $userId
                    ]);
                    if ($stmt->rowCount() !== 1) {
                        throw new RuntimeException('Password update did not affect the customer account.');
                    }

                    $stmt = $db->prepare("
                        UPDATE password_reset_otps
                        SET used_at = COALESCE(used_at, NOW())
                        WHERE user_id = ?
                          AND used_at IS NULL
                    ");

                    $stmt->execute([$userId]);

                    $db->commit();
                    logActivity(
                        $userId,
                        'PASSWORD_RESET',
                        'Customer successfully reset their password.'
                    );
                    session_regenerate_id(true);
                    unset(
                        $_SESSION['csrf_token'],
                        $_SESSION['password_reset_verified_user_id'],
                        $_SESSION['password_reset_verified_at'],
                        $_SESSION['password_reset_user_id'],
                        $_SESSION['password_reset_email'],
                        $_SESSION['password_reset_requested_at'],
                        $_SESSION['password_reset_attempts']
                    );

                    setFlash(
                        'success',
                        'Your password has been reset successfully. You can now log in using your new password.'
                    );

                    header("Location: login.php");
                    exit;
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }

                    error_log('Password reset failed (' . get_class($e) . ').');
                    $error = "We couldn't reset your password right now. Please try again later.";
                    http_response_code(500);
                }
            }
        }
    }
}

?>
<?php
$pageShell = 'standalone';
$pageTitle = 'Reset Password - Project Smiski';
include __DIR__ . '/includes/header.php';
?>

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

    <link rel="stylesheet" href="../assets/css/smiski.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/smiski.css') ?>">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-motion.css') ?>">
</head>

<body>

<main class="auth-page">

    <div class="auth-card">

        <div class="auth-head">

            <a href="index.php" title="Back to the store">
                <img src="../assets/ecommerce-logo.png"
                     alt="Project Smiski logo">
            </a>

            <h1>Create a New Password</h1>

            <p>
                Enter your new password below.
                Make sure it is secure and easy for you to remember.
            </p>

        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <span>
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success" role="status">
                <i class="fa-solid fa-circle-check"></i>
                <span><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" action="reset_password.php">
            <?= csrfField() ?>
            <div class="field">
                <label for="password">New password</label>
                <div class="input-wrap">
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="input<?= invalidClass($errors, 'password') ?>"
                        <?= invalidAttr($errors, 'password') ?>
                        required
                        minlength="8"
                       
                        data-password-strength
                        data-password-rules="#resetPasswordRules"
                        data-msg-required="Please enter your new password."
                        data-msg-password-weak="Password does not meet the security requirements."
                       
                        autocomplete="new-password"
                        placeholder="Enter your new password"
                    >

                    <button
                        type="button"
                        class="input-eye"
                        title="Show password"
                        aria-label="Show password"
                        aria-controls="password"
                        aria-pressed="false"
                    >
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>

                </div>
                <ul class="password-rules" id="resetPasswordRules">
                    <li data-rule="length"><i class="fa-regular fa-circle"></i> 8+ characters</li>
                    <li data-rule="uppercase"><i class="fa-regular fa-circle"></i> At least one uppercase letter</li>
                    <li data-rule="lowercase"><i class="fa-regular fa-circle"></i> At least one lowercase letter</li>
                    <li data-rule="number"><i class="fa-regular fa-circle"></i> At least one number</li>
                    <li data-rule="symbol"><i class="fa-regular fa-circle"></i> At least one of ! @ # $ % ^ &amp; * _ -</li>
                    <li data-rule="allowed"><i class="fa-regular fa-circle"></i> Only letters, numbers, and allowed symbols</li>
                    <li data-rule="weak"><i class="fa-regular fa-circle"></i> Avoid common words, repeats, and sequences</li>
                </ul>

                <?= fieldError($errors, 'password') ?>
            </div>
            <div class="field">
                <label for="password_confirm">Confirm new password</label>
                <div class="input-wrap">
                    <input
                        type="password"
                        id="password_confirm"
                        name="password_confirm"
                        class="input<?= invalidClass($errors, 'password_confirm') ?>"
                        <?= invalidAttr($errors, 'password_confirm') ?>
                        required
                       
                        data-msg-required="Please confirm your new password."
                        data-match="#password"
                        autocomplete="new-password"
                        placeholder="Confirm your new password"
                    >

                    <button
                        type="button"
                        class="input-eye"
                        title="Show password"
                        aria-label="Show password"
                        aria-controls="password_confirm"
                        aria-pressed="false"
                    >
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>

                </div>
                <?= fieldError($errors, 'password_confirm') ?>
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block">
                <i class="fa-solid fa-lock"></i>
                Reset Password
            </button>
        </form>
    </div>

</main>

<script>
document.querySelector('form[action="reset_password.php"]').addEventListener('keydown', function (event) {
    if (event.key === 'Enter' && event.target.tagName === 'INPUT') event.preventDefault();
});
</script>
<script src="../assets/js/form-validation.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/form-validation.js') ?>"></script>
<script src="../assets/js/password-toggle.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/password-toggle.js') ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
