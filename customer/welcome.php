<?php
require_once __DIR__ . '/../config/db.php';

if (!isCustomerLoggedIn() || isAdminLoggedIn()) {
    header('Location: login.php', true, 303);
    exit;
}

enforceActiveCustomerAccount();

$nameParts = preg_split('/\s+/u', trim((string)($_SESSION['user_name'] ?? '')), 2);
$welcomeName = $nameParts[0] ?? '';
if ($welcomeName === '') {
    header('Location: login.php', true, 303);
    exit;
}

$pageShell = 'standalone';
$pageTitle = 'Welcome - Project Smiski';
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
    <link rel="stylesheet" href="../assets/css/smiski.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/smiski.css') ?>">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-motion.css') ?>">
</head>
<body>
<main class="auth-page login-page signup-welcome-page">
    <section class="auth-card signup-welcome" role="status" aria-labelledby="signupWelcomeHeading">
        <img class="signup-welcome-avatar" src="../assets/account-avatar.png" alt="Your account avatar">
        <h1 id="signupWelcomeHeading">Welcome, <?= htmlspecialchars($welcomeName, ENT_QUOTES, 'UTF-8') ?>!</h1>
        <p>Your account is ready. Start exploring the collection.</p>
        <a href="index.php" class="btn btn-primary btn-lg btn-block">Start shopping</a>
    </section>
</main>
</body>
</html>
