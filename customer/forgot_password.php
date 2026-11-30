<?php
require_once __DIR__ . '/../config/db.php';

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = sanitize($_POST['email'] ?? '');
    if (!empty($email)) {
        $message = "If an account exists with $email, a password reset link has been generated. (Demo Mode: Contact admin to reset).";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot password - Project Smiski</title>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css">
</head>
<body>
<main class="auth-page">
    <div class="auth-card">
        <div class="auth-head">
            <a href="index.php" title="Back to the store"><img src="../assets/ecommerce-logo.png" alt="Project Smiski logo"></a>
            <h1>Forgot password</h1>
            <p>Enter your email to receive password reset instructions.</p>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-info" role="status"><i class="fa-solid fa-info-circle"></i> <span><?= htmlspecialchars($message) ?></span></div>
        <?php endif; ?>

        <form method="POST">
            <div class="field">
                <label for="fp_email">Email address</label>
                <input type="email" id="fp_email" name="email" class="input" required placeholder="name@example.com">
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block"><i class="fa-solid fa-paper-plane"></i> Reset password</button>
        </form>

        <div class="auth-links" style="justify-content:center;">
            <a href="login.php"><i class="fa-solid fa-arrow-left"></i> Back to log in</a>
        </div>
    </div>
</main>
</body>
</html>
