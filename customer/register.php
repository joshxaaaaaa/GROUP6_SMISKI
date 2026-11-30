<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config/db.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = sanitize($_POST['name'] ?? '');
    $email = sanitize($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $address = sanitize($_POST['address'] ?? '');
    $phone = trim($_POST['phone'] ?? '');

    if (empty($name) || empty($email) || empty($password) || empty($address) || $phone === '') {
        $error = 'Please fill in all required fields.';
    } elseif (!isValidPhone($phone)) {
        $error = 'Phone number must contain numbers only (7 to 15 digits, no letters, spaces or special characters).';
    } else {
        $db = getDB();
        $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $error = 'Email address is already registered.';
        } else {
            // I-hash ang password para secure bago i-save sa database
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $db->prepare("INSERT INTO users (full_name, email, password, address, phone, role, status) VALUES (?, ?, ?, ?, ?, 'customer', 'active')");
            if ($stmt->execute([$name, $email, $hashedPassword, $address, $phone])) {
                $newUserId = $db->lastInsertId();
                if (function_exists('logActivity')) {
                    logActivity($newUserId, 'CUSTOMER_REGISTER', 'New customer registered: ' . $email);
                }

                $_SESSION['user_id'] = $newUserId;
                $_SESSION['user_name'] = $name;
                $_SESSION['user_email'] = $email;
                $_SESSION['user_role'] = 'customer';
                $_SESSION['user_phone'] = $phone;
                $_SESSION['user_address'] = $address;

                // Save any items added to the cart before signing up
                unset($_SESSION['cart_synced_for']);
                syncCustomerCart();

                $redirect = $_SESSION['redirect_after_login'] ?? 'index.php';
                unset($_SESSION['redirect_after_login']);
                header("Location: $redirect");
                exit;
            } else {
                $error = 'Failed to create account. Please try again.';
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
            <div class="field">
                <label for="name">Full name</label>
                <input type="text" id="name" name="name" class="input" required placeholder="John Doe" value="<?= htmlspecialchars($_POST['name'] ?? '') ?>">
            </div>

            <div class="field">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email" class="input" required placeholder="john@example.com" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="input-wrap">
                    <input type="password" id="password" name="password" class="input" required placeholder="••••••••">
                    <button type="button" class="input-eye" onclick="togglePassword('password', 'toggleIcon')" title="Show or hide password" aria-label="Show or hide password">
                        <i id="toggleIcon" class="fa-solid fa-eye"></i>
                    </button>
                </div>
            </div>

            <div class="field">
                <label for="phone">Phone number</label>
                <input type="tel" id="phone" name="phone" class="input" required placeholder="09123456789" inputmode="numeric" pattern="[0-9]{7,15}" minlength="7" maxlength="15" autocomplete="tel" title="Numbers only (7 to 15 digits)" value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>">
                <small id="phoneError" class="field-error">
                    <i class="fa-solid fa-circle-exclamation"></i> <span></span>
                </small>
            </div>

            <div class="field">
                <label for="address">Delivery address</label>
                <textarea id="address" name="address" class="textarea" rows="3" required placeholder="Complete delivery address..."><?= htmlspecialchars($_POST['address'] ?? '') ?></textarea>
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

(function () {
    const phoneInput = document.getElementById('phone');
    const phoneError = document.getElementById('phoneError');
    const form = document.getElementById('registerForm');

    function showPhoneError(msg) {
        if (!phoneError) return;
        phoneError.querySelector('span').textContent = msg;
        phoneError.style.display = msg ? 'block' : 'none';
    }

    function validatePhone() {
        const value = phoneInput.value;
        if (value === '') {
            phoneInput.setCustomValidity('Please enter your phone number.');
            return false;
        }
        if (!/^[0-9]+$/.test(value)) {
            phoneInput.setCustomValidity('Phone number must contain numbers only.');
            return false;
        }
        if (value.length < 7 || value.length > 15) {
            phoneInput.setCustomValidity('Phone number must be 7 to 15 digits long.');
            return false;
        }
        phoneInput.setCustomValidity('');
        return true;
    }

    // Block letters and special characters as they are typed
    phoneInput.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey || e.key.length !== 1) return; // allow shortcuts, arrows, backspace...
        if (!/[0-9]/.test(e.key)) {
            e.preventDefault();
            showPhoneError('Only numbers (0-9) are allowed.');
        }
    });

    // Strip anything that is not a digit (paste, autofill, mobile keyboards)
    phoneInput.addEventListener('input', function () {
        const digitsOnly = phoneInput.value.replace(/[^0-9]/g, '').slice(0, 15);
        if (digitsOnly !== phoneInput.value) {
            phoneInput.value = digitsOnly;
            showPhoneError('Only numbers (0-9) are allowed.');
        } else {
            showPhoneError('');
        }
        validatePhone();
    });

    form.addEventListener('submit', function (e) {
        if (!validatePhone()) {
            e.preventDefault();
            showPhoneError(phoneInput.validationMessage);
            phoneInput.reportValidity();
            phoneInput.focus();
        }
    });
})();

function clearForm() {
    document.getElementById('registerForm').reset();
    const pwdInput = document.getElementById('password');
    const icon = document.getElementById('toggleIcon');
    if (pwdInput && icon) {
        pwdInput.type = 'password';
        icon.className = 'fa-solid fa-eye';
    }
}
</script>
<script>
/* Lights Off / Glow Mode (presentation only) */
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