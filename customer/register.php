<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

if (isset($_SESSION['user_id'])) {
    header("Location: " . (isAdminLoggedIn() ? '../admin/index.php' : 'index.php'));
    exit;
}

$error = '';
$success = '';
$errors = [];
$old = [];


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);

    $name = $v->personName('name');
    $email = $v->email('email');
    $password = $v->newPassword('password');
    $v->confirmation('password_confirm', $password);
    $phone = $v->phone('phone');

    $address = $v->text('address', [
        'required' => true,
        'min' => 5,
        'max' => 500,
        'multiline' => true,
        'minMessage' => 'Please enter your complete delivery address (at least 5 characters).'
    ]);

    $errors = $v->errors();

    $old = [
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'address' => $address
    ];

    $db = getDB();

    if (empty($errors['email'])) {
        $stmt = $db->prepare(
            "SELECT id FROM users WHERE email = ?"
        );
        $stmt->execute([$email]);

        if ($stmt->fetch()) {
            $errors['email'] = MSG_EMAIL_TAKEN;
        }
    }

    if ($errors) {
        http_response_code(422);

        $error = isset($errors['email']) &&
                 $errors['email'] === MSG_EMAIL_TAKEN &&
                 count($errors) === 1
            ? MSG_EMAIL_TAKEN . ' Please log in instead or use a different email address.'
            : MSG_FORM_ERRORS;

    } else {
        $hashedPassword = password_hash(
            $password,
            PASSWORD_DEFAULT
        );

        try {
            $stmt = $db->prepare("
                INSERT INTO users
                    (full_name, email, password, address, phone,
                     role, status, email_verified_at)
                VALUES (?, ?, ?, ?, ?, 'customer', 'inactive', NULL)
            ");

            $stmt->execute([
                $name,
                $email,
                $hashedPassword,
                $address,
                $phone
            ]);

            $newUserId = (int) $db->lastInsertId();

            $_SESSION['pending_verification_user_id'] = $newUserId;
            $_SESSION['pending_verification_email'] = $email;

            unset($_SESSION['cart_synced_for']);

            require_once __DIR__ . '/../config/email_verification.php';

            $otpSent = sendVerificationOTP(
                (int) $newUserId,
                $email,
                $name
            );

            if ($otpSent) {
                setFlash(
                    'success',
                    'A verification code has been sent to your email address.'
                );
            } else {
                setFlash(
                    'error',
                    'We could not send your verification code. Please try requesting another code.'
                );
            }

            header("Location: verify_otp.php");
            exit;

        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $errors['email'] = MSG_EMAIL_TAKEN;
                $error = MSG_EMAIL_TAKEN;
                http_response_code(409);
            } else {
                $error = safeErrorMessage($e, 'Registration failed');
                http_response_code(500);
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
    <title>Create account - Project Smiski</title>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
</head>
<body>
<button type="button" class="lamp-toggle auth-theme" id="lampToggle" aria-pressed="false" title="Switch between day and Glow Mode">
    <span class="lamp-label-off">Lights on</span><span class="lamp-label-on">Lights off</span>
    <span class="lamp-track"><span class="lamp-knob"></span></span>
</button>

<main class="auth-page">
    <div class="auth-card wide">
        <div class="auth-head">
            <a href="index.php" title="Back to the store"><img src="../assets/ecommerce-logo.png" alt="Project Smiski logo"></a>
            <h1>Create your account</h1>
            <p>Sign up to start collecting.</p>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success" role="status">
                <i class="fa-solid fa-circle-check"></i>
                <div>
                    <?= htmlspecialchars($success) ?>
                    <div style="margin-top: .4rem;"><a href="login.php">Click here to log in</a></div>
                </div>
            </div>
        <?php endif; ?>

        <form id="registerForm" method="POST" action="register.php">
            <?= csrfField() ?>
            <div class="field">
                <label for="name">Full name</label>
                <input type="text" id="name" name="name" class="input<?= invalidClass($errors, 'name') ?>"<?= invalidAttr($errors, 'name') ?> required minlength="2" maxlength="100" autocomplete="name" placeholder="John Doe" value="<?= oldValue($old, 'name') ?>">
                <?= fieldError($errors, 'name') ?>
            </div>

            <div class="field">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email" class="input<?= invalidClass($errors, 'email') ?>"<?= invalidAttr($errors, 'email') ?> required maxlength="100" autocomplete="email" placeholder="john@example.com" value="<?= oldValue($old, 'email') ?>">
                <?= fieldError($errors, 'email') ?>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="input-wrap">
                    <input type="password" id="password" name="password" class="input<?= invalidClass($errors, 'password') ?>"<?= invalidAttr($errors, 'password') ?> required minlength="8" maxlength="72" data-password-strength autocomplete="new-password" placeholder="••••••••">
                    <button type="button" class="input-eye" onclick="togglePassword('password', 'toggleIcon')" title="Show or hide password" aria-label="Show or hide password">
                        <i id="toggleIcon" class="fa-solid fa-eye"></i>
                    </button>
                </div>
                <small class="field-hint">At least 8 characters, with at least one letter and one number.</small>
                <?= fieldError($errors, 'password') ?>
            </div>

            <div class="field">
                <label for="password_confirm">Confirm password</label>
                <div class="input-wrap">
                    <input type="password" id="password_confirm" name="password_confirm" class="input<?= invalidClass($errors, 'password_confirm') ?>"<?= invalidAttr($errors, 'password_confirm') ?> required maxlength="72" data-match="#password" autocomplete="new-password" placeholder="••••••••">
                    <button type="button" class="input-eye" onclick="togglePassword('password_confirm', 'toggleIconConfirm')" title="Show or hide password" aria-label="Show or hide password">
                        <i id="toggleIconConfirm" class="fa-solid fa-eye"></i>
                    </button>
                </div>
                <?= fieldError($errors, 'password_confirm') ?>
            </div>

            <div class="field">
                <label for="phone">Phone number</label>
                <input type="tel" id="phone" name="phone" class="input<?= invalidClass($errors, 'phone') ?>"<?= invalidAttr($errors, 'phone') ?> required placeholder="09123456789" data-phone-input inputmode="numeric" pattern="[0-9]{7,15}" maxlength="15" autocomplete="tel" title="Numbers only (7 to 15 digits)" value="<?= oldValue($old, 'phone') ?>">
                <?= fieldError($errors, 'phone') ?>
            </div>

            <div class="field">
                <label for="address">Delivery address</label>
                <textarea id="address" name="address" class="textarea<?= invalidClass($errors, 'address') ?>"<?= invalidAttr($errors, 'address') ?> rows="3" required minlength="5" maxlength="500" data-counter placeholder="Complete delivery address..."><?= oldValue($old, 'address') ?></textarea>
                <?= fieldError($errors, 'address') ?>
            </div>

            <div class="btn-row">
                <button type="submit" class="btn btn-primary btn-lg">
                    <i class="fa-solid fa-paper-plane"></i> Create account
                </button>
                <button type="button" class="btn btn-secondary btn-lg" onclick="clearForm()">
                    <i class="fa-solid fa-rotate-left"></i> Clear
                </button>
            </div>
        </form>

        <div class="auth-links" style="justify-content:center;">
            <span class="muted">Already have an account? <a href="login.php">Log in here</a></span>
        </div>
    </div>
</main>

<script>
function togglePassword(inputId, iconId) {
    const input = document.getElementById(inputId);
    const icon = document.getElementById(iconId);
    if (input.type === 'password') {
        input.type = 'text';
        icon.className = 'fa-solid fa-eye-slash';
    } else {
        input.type = 'password';
        icon.className = 'fa-solid fa-eye';
    }
}

function clearForm() {
    const form = document.getElementById('registerForm');
    form.reset();
    if (window.FormValidation) FormValidation.clearErrors(form);
    const pwdInput = document.getElementById('password');
    const icon = document.getElementById('toggleIcon');
    if (pwdInput && icon) {
        pwdInput.type = 'password';
        icon.className = 'fa-solid fa-eye';
    }
}
</script>
<script src="../assets/js/form-validation.js"></script>
<script>
(function () {
    const btn = document.getElementById('lampToggle'); if (!btn) return;
    const root = document.documentElement;
    function sync() { btn.setAttribute('aria-pressed', root.getAttribute('data-theme') === 'glow' ? 'true' : 'false'); }
    sync();
    btn.addEventListener('click', function () {
        const glow = root.getAttribute('data-theme') === 'glow';
        if (glow) { root.removeAttribute('data-theme'); } else { root.setAttribute('data-theme', 'glow'); }
        try { localStorage.setItem('smiski-theme', glow ? 'day' : 'glow'); } catch (e) {}
        sync();
    });
})();
</script>

</body>
</html>