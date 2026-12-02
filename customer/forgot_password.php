<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/password_reset.php';

$error = getFlash('error');
$success = getFlash('success');

$errors = [];
$old = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $v = new Validator($_POST);
    $email = $v->email('email');

    $errors = $v->errors();
    $old = ['email' => $email];

    if ($errors) {
        $error = MSG_FORM_ERRORS;
        http_response_code(422);

    } else {
        $db = getDB();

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

        $_SESSION['password_reset_user_id'] =
            $user ? (int) $user['id'] : 0;

        $_SESSION['password_reset_email'] = $email;

        if ($user) {
            sendPasswordResetOTP(
                (int) $user['id'],
                $user['email'],
                $user['full_name']
            );
        }

        setFlash(
            'success',
            'If an eligible account exists for that email, a password-reset code has been sent. Please check your inbox.'
        );

        header("Location: verify_reset_otp.php");
        exit;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Forgot Password - Project Smiski</title>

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

                <a href="login.php" class="btn btn-secondary btn-block">
                    <i class="fa-solid fa-arrow-left"></i>
                    Back to Login
                </a>

            </div>

        </form>

    </div>

</main>

<script src="../assets/js/form-validation.js"></script>

</body>
</html>
