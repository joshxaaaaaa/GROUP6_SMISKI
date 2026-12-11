<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/password_reset.php';

$errors = [];
$old = [];
$error = getFlash('error');
$success = getFlash('success');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = MSG_SESSION_EXPIRED;
        http_response_code(403);
    } else {
        $v = new Validator($_POST);
        $email = $v->email('email', [
            'emptyMessage' => 'Please enter your email address.'
        ]);
        $errors = $v->errors();
        $old = ['email' => $email];

        if ($errors) {
            http_response_code(422);
        } else {
            try {
                $db = getDB();
                $limit = reserveOtpRequestLimit($db, 'password_reset', false);
                $user = null;

                if ($limit['allowed']) {
                    $stmt = $db->prepare("
                        SELECT id, full_name, email
                        FROM users
                        WHERE email = ?
                          AND role = 'customer'
                          AND status = 'active'
                          AND email_verified_at IS NOT NULL
                        LIMIT 1
                    ");
                    $stmt->execute([$email]);
                    $user = $stmt->fetch();
                }

                session_regenerate_id(true);
                unset(
                    $_SESSION['csrf_token'],
                    $_SESSION['password_reset_user_id'],
                    $_SESSION['password_reset_email'],
                    $_SESSION['password_reset_requested_at'],
                    $_SESSION['password_reset_attempts'],
                    $_SESSION['password_reset_verified_user_id'],
                    $_SESSION['password_reset_verified_at']
                );
                $_SESSION['password_reset_user_id'] =
                    $user ? (int)$user['id'] : 0;
                $_SESSION['password_reset_email'] = $email;
                $_SESSION['password_reset_requested_at'] = time();
                $_SESSION['password_reset_attempts'] = 0;

                if ($limit['allowed'] && $user) {
                    $otpResult = sendPasswordResetOTP(
                        (int)$user['id'],
                        $user['email'],
                        $user['full_name'],
                        true
                    );

                    if ($otpResult['status'] !== 'sent') {
                        $_SESSION['password_reset_user_id'] = 0;
                    }
                }

                setFlash(
                    'success',
                    'If an account exists for this email address, a verification code will be sent.'
                );
                header("Location: verify_reset_otp.php");
                exit;
            } catch (Throwable $e) {
                error_log('Password-reset request failed (' . get_class($e) . ').');
                $error = "We couldn't process your request right now. Please try again later.";
                http_response_code(503);
            }
        }
    }
}

?>
<?php
$pageShell = 'standalone';
$pageTitle = 'Forgot Password - Project Smiski';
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

    <link rel="stylesheet" href="../assets/css/smiski.css">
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

            <h1>Forgot Password?</h1>

            <p>
                Enter your registered email address.
                We'll send you a verification code
                to reset your password.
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
                <span>
                    <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
        <?php endif; ?>

        <form method="POST" action="forgot_password.php">

            <?= csrfField() ?>

            <div class="field">

                <label for="email">Email address</label>

                <input
                    type="email"
                    id="email"
                    name="email"
                    class="input<?= invalidClass($errors, 'email') ?>"
                    <?= invalidAttr($errors, 'email') ?>
                    data-msg-required="Please enter your email address."
                    required
                    maxlength="100"
                    autocomplete="email"
                    placeholder="name@example.com"
                    value="<?= oldValue($old, 'email') ?>"
                >

                <?= fieldError($errors, 'email') ?>

            </div>

            <div style="display:flex; flex-direction:column; gap:.65rem; margin-top:1.5rem;">

                <button type="submit" class="btn btn-primary btn-lg btn-block">
                    <i class="fa-solid fa-envelope"></i>
                    Send Verification Code
                </button>

                <a href="login.php" class="btn btn-secondary btn-block aqua-back-button">
                    <i class="fa-solid fa-arrow-left"></i>
                    Back to Login
                </a>

            </div>

        </form>

    </div>

</main>

<script src="../assets/js/form-validation.js"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
