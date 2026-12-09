<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/policy_consent.php';

$error = getFlash('error');
$success = getFlash('success');
$signupWelcomeName = trim((string)($_SESSION['signup_welcome_name'] ?? ''));
unset($_SESSION['signup_welcome_name']);
$prompt = $_SESSION['login_prompt'] ?? '';
unset($_SESSION['login_prompt']);
$errors = [];
$old = [];
$wrongLogin = false;

if (isAdminLoggedIn()) {
    header("Location: ../admin/index.php", true, 303);
    exit;
}

if (isCustomerLoggedIn()) {
    enforceActiveCustomerAccount();
    try {
        if (hasCurrentPolicyConsent(getDB(), (int)$_SESSION['user_id'])) {
            header("Location: index.php", true, 303);
            exit;
        }
        setFlash('info', 'Please review and accept the current Terms of Service and Privacy Policy to continue.');
        header("Location: consent.php", true, 303);
        exit;
    } catch (Throwable $e) {
        error_log('Policy consent login redirect check failed (' . get_class($e) . ').');
        $error = MSG_SERVER_ERROR;
        http_response_code(503);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = MSG_SESSION_EXPIRED;
        http_response_code(403);
    } else {
        $v = new Validator($_POST);
        $email = $v->email('email');
        $password = $v->loginPassword('password');
        $errors = $v->errors();
        $old = ['email' => $email];

        if (isLoginThrottled()) {
            $error = msgLoginThrottled();
            $errors = [];
            http_response_code(429);
        } elseif ($errors) {
            $error = MSG_FORM_ERRORS;
            http_response_code(422);
        } else {
            $db = getDB();
            $stmt = $db->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            $storedPassword = $user ? (string)$user['password'] : '';
            $passwordInfo = $user ? password_get_info($storedPassword) : ['algo' => null];
            $isHashedPassword = $user
                && $passwordInfo['algo'] !== null
                && $passwordInfo['algo'] !== 0;
            $passwordIsValid = $user
                && $isHashedPassword
                && password_verify($password, $storedPassword);

            if (
                $passwordIsValid &&
                $user['role'] === 'customer' &&
                empty($user['email_verified_at'])
            ) {
                session_regenerate_id(true);
                unset($_SESSION['csrf_token']);
                $_SESSION['pending_verification_user_id'] = (int)$user['id'];
                $_SESSION['pending_verification_email'] = $user['email'];

                setFlash(
                    'error',
                    'Your email is not verified. Please enter the verification code sent to your email.'
                );

                header("Location: verify_otp.php");
                exit;
            }

            $policyConsentCurrent = true;
            $policyConsentCheckFailed = false;
            if (
                $passwordIsValid
                && $user['status'] === 'active'
                && $user['role'] === 'customer'
            ) {
                try {
                    $policyConsentCurrent = hasCurrentPolicyConsent($db, (int)$user['id']);
                } catch (Throwable $e) {
                    error_log('Policy consent login check failed (' . get_class($e) . ').');
                    $error = MSG_SERVER_ERROR;
                    $policyConsentCheckFailed = true;
                    http_response_code(503);
                }
            }

            if (
                !$policyConsentCheckFailed
                && $passwordIsValid
                && in_array($user['role'], ['admin', 'customer'], true)
                && $user['status'] === 'active'
            ) {
                regenerateSessionAfterLogin();
                if (!$isHashedPassword || password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                    $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                }
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_name'] = $user['full_name'];
                $_SESSION['user_email'] = $user['email'];
                $_SESSION['user_role'] = $user['role'];
                $_SESSION['user_phone'] = $user['phone'] ?? '';
                $_SESSION['user_address'] = $user['address'] ?? '';
                $_SESSION['user_profile_picture'] = $user['profile_picture'] ?? '';

                if ($user['role'] === 'admin') {
                    logActivity($user['id'], 'ADMIN_LOGIN', 'Admin logged in via unified login: ' . $user['email']);
                    setFlash('success', 'Welcome back, ' . $user['full_name'] . '!');
                    header("Location: ../admin/index.php", true, 303);
                    exit;
                } else {
                    logActivity($user['id'], 'CUSTOMER_LOGIN', 'Customer logged in: ' . $user['email']);

                    if (!$policyConsentCurrent) {
                        setFlash('info', 'Please review and accept the current Terms of Service and Privacy Policy to continue.');
                        header("Location: consent.php");
                        exit;
                    }

                    unset($_SESSION['cart_synced_for']);
                    syncCustomerCart();

                    $redirect = safeCustomerDestination($_SESSION['redirect_after_login'] ?? 'index.php');
                    if ($redirect === null) {
                        $redirect = 'index.php';
                    }
                    unset($_SESSION['redirect_after_login']);
                    setFlash('success', 'Welcome back, ' . $user['full_name'] . '! You are now logged in.');
                    header("Location: $redirect");
                    exit;
                }
            } elseif (!$policyConsentCheckFailed) {
                recordFailedLogin($email, 'unified');
                $error = 'Wrong email or password. Please try again.';
                $wrongLogin = true;
                http_response_code(401);
            }
        }
    }
}
?>
<?php
$pageShell = 'standalone';
$pageTitle = 'Log in - Project Smiski';
include __DIR__ . '/includes/header.php';
?>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <script>
        (function () {
            var root = document.documentElement;
            try {
                if (sessionStorage.getItem('project-smiski-login-intro') === 'played') return;
                sessionStorage.setItem('project-smiski-login-intro', 'played');
                var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                root.classList.add(reducedMotion ? 'login-intro-reduced' : 'login-intro-pending');
            } catch (error) {
                console.warn('Unable to access session storage for the login intro.', error);
            }
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/smiski.css') ?>">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/login-intro.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/login-intro.css') ?>">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <script src="../assets/js/login-intro.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/login-intro.js') ?>" defer></script>
</head>
<body>
<div class="login-intro" id="loginIntro" aria-label="Project Smiski intro">
    <button type="button" class="login-intro-skip" aria-label="Skip intro">Skip</button>
    <div class="login-intro-bubbles" aria-hidden="true">
        <span class="login-intro-bubble" style="--bubble-size: 16px; --bubble-left: 8%; --bubble-delay: 0s; --bubble-duration: 3.2s; --bubble-drift: 18px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 24px; --bubble-left: 17%; --bubble-delay: .12s; --bubble-duration: 3.5s; --bubble-drift: -22px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 32px; --bubble-left: 27%; --bubble-delay: .24s; --bubble-duration: 3.7s; --bubble-drift: 28px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 42px; --bubble-left: 37%; --bubble-delay: .36s; --bubble-duration: 3.8s; --bubble-drift: -18px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 60px; --bubble-left: 47%; --bubble-delay: .48s; --bubble-duration: 4s; --bubble-drift: 22px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 20px; --bubble-left: 58%; --bubble-delay: .6s; --bubble-duration: 3.4s; --bubble-drift: -26px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 28px; --bubble-left: 68%; --bubble-delay: .72s; --bubble-duration: 3.6s; --bubble-drift: 18px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 36px; --bubble-left: 78%; --bubble-delay: .84s; --bubble-duration: 3.7s; --bubble-drift: -24px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 48px; --bubble-left: 88%; --bubble-delay: .96s; --bubble-duration: 3.7s; --bubble-drift: 20px;"></span>
        <span class="login-intro-bubble" style="--bubble-size: 56px; --bubble-left: 96%; --bubble-delay: 1.04s; --bubble-duration: 3.6s; --bubble-drift: -20px;"></span>
    </div>
    <div class="login-intro-rings" aria-hidden="true">
        <span class="login-intro-ring" style="--ring-delay: 0s;"></span>
        <span class="login-intro-ring" style="--ring-delay: .6s;"></span>
        <span class="login-intro-ring" style="--ring-delay: 1.2s;"></span>
    </div>
    <div class="login-intro-stage">
        <div class="login-intro-character">
            <span class="login-intro-glow" aria-hidden="true"></span>
            <img src="../assets/ecommerce-logo.png" alt="" width="210" height="210">
        </div>
        <div class="login-intro-lockup">
            <h1 class="login-intro-title" aria-label="Project Smiski">
                <span aria-hidden="true" style="--letter-delay: 1.3s;">P</span>
                <span aria-hidden="true" style="--letter-delay: 1.36s;">r</span>
                <span aria-hidden="true" style="--letter-delay: 1.42s;">o</span>
                <span aria-hidden="true" style="--letter-delay: 1.48s;">j</span>
                <span aria-hidden="true" style="--letter-delay: 1.54s;">e</span>
                <span aria-hidden="true" style="--letter-delay: 1.6s;">c</span>
                <span aria-hidden="true" style="--letter-delay: 1.66s;">t</span>
                <span class="login-intro-space" aria-hidden="true" style="--letter-delay: 1.72s;"></span>
                <span aria-hidden="true" style="--letter-delay: 1.78s;">S</span>
                <span aria-hidden="true" style="--letter-delay: 1.84s;">m</span>
                <span aria-hidden="true" style="--letter-delay: 1.9s;">i</span>
                <span aria-hidden="true" style="--letter-delay: 1.96s;">s</span>
                <span aria-hidden="true" style="--letter-delay: 2.02s;">k</span>
                <span aria-hidden="true" style="--letter-delay: 2.08s;">i</span>
            </h1>
            <div class="login-intro-bar" aria-hidden="true"></div>
            <span class="login-intro-shine" aria-hidden="true"></span>
        </div>
    </div>
</div>
<button type="button" class="theme-toggle auth-theme" data-theme-toggle aria-pressed="false" aria-label="Switch to Dark Mode" title="Switch to Dark Mode">
    <i class="theme-toggle-icon fa-solid fa-sun" aria-hidden="true"></i>
</button>

<main class="auth-page login-page">
    <div class="auth-card">
        <?php if ($signupWelcomeName !== ''): ?>
            <section class="signup-welcome" role="status" aria-labelledby="signupWelcomeHeading">
                <div class="signup-happy-figure" aria-hidden="true">
                    <span class="signup-happy-figure-head"><i class="fa-solid fa-face-smile-beam"></i></span>
                    <span class="signup-happy-figure-body"></span>
                </div>
                <h1 id="signupWelcomeHeading">Welcome, <?= htmlspecialchars($signupWelcomeName, ENT_QUOTES, 'UTF-8') ?>!</h1>
                <p>Your account is ready. Start exploring the collection.</p>
                <a href="index.php" class="btn btn-primary btn-lg btn-block">Start shopping</a>
                <a href="login.php" class="signup-welcome-login">Log in to your account</a>
            </section>
        <?php else: ?>
            <div class="auth-head auth-head--login">
                <a class="auth-logo-tile" href="index.php" title="Back to the store">
                    <img src="../assets/ecommerce-logo.png" alt="Project Smiski logo">
                </a>
                <div>
                    <h1>Welcome back</h1>
                </div>
            </div>

            <?php if ($prompt): ?>
                <div class="alert alert-info" role="status">
                    <i class="fa-solid fa-circle-info"></i> <span><?= htmlspecialchars($prompt) ?></span>
                </div>
            <?php endif; ?>

            <?php if ($success && $signupWelcomeName === ''): ?>
                <div class="alert alert-success" role="status">
                    <i class="fa-solid fa-circle-check"></i> <span><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php endif; ?>

            <?php if ($error && !$wrongLogin): ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="login.php">
                <?= csrfField() ?>
                <div class="field">
                    <label for="email">Email address</label>
                    <input type="email" id="email" name="email" class="input<?= invalidClass($errors, 'email') ?>"<?= invalidAttr($errors, 'email') ?> required maxlength="100" autocomplete="email" placeholder="name@example.com" value="<?= oldValue($old, 'email') ?>">
                    <?= fieldError($errors, 'email') ?>
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="input-wrap">
                        <input type="password" id="password" name="password" class="input<?= invalidClass($errors, 'password') ?>"<?= invalidAttr($errors, 'password') ?> required autocomplete="current-password">
                        <button type="button" class="input-eye" title="Show password" aria-label="Show password" aria-controls="password" aria-pressed="false">
                            <i class="fa-solid fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <?= fieldError($errors, 'password') ?>
                </div>

                <?php if ($wrongLogin): ?>
                    <div class="login-inline-error" role="alert">
                        <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                        <span>Wrong email or password. Please try again.</span>
                    </div>
                <?php endif; ?>

                <div class="login-forgot-link">
                    <a href="forgot_password.php">Forgot password?</a>
                </div>

                <div class="login-actions">
                    <button type="submit" class="btn btn-primary btn-lg btn-block">Log in</button>
                </div>
            </form>

            <div class="auth-links login-signup-link">
                <span>New here? <a href="register.php">Create an account</a></span>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="../assets/js/form-validation.js"></script>
<script src="../assets/js/theme-toggle.js"></script>
<script src="../assets/js/password-toggle.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/password-toggle.js') ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>