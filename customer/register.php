<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/policy_consent.php';
// Load the mailer before any account is created, so a load failure cannot leave
// behind a committed account that never received a verification code.
require_once __DIR__ . '/../config/email_verification.php';
require_once __DIR__ . '/../config/ph_address.php';

if (isset($_SESSION['user_id'])) {
    header("Location: " . (isAdminLoggedIn() ? '../admin/index.php' : 'index.php'));
    exit;
}

$error = getFlash('error');
$success = getFlash('success');
$errors = [];
$old = $_SESSION['registration_retry'] ?? [];
if (!is_array($old)) {
    $old = [];
}
unset($_SESSION['registration_retry']);

$policyRevisionSnapshot = getPolicyRevisionSnapshot();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['registration_policy_snapshot'] = $policyRevisionSnapshot;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $policySnapshotCurrent = isCurrentPolicyRevisionSnapshot($_SESSION['registration_policy_snapshot'] ?? null);
    if (!$policySnapshotCurrent) {
        $_SESSION['registration_policy_snapshot'] = $policyRevisionSnapshot;
    }

    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = MSG_SESSION_EXPIRED;
        http_response_code(403);
    } else {
        $v = new Validator($_POST);
        $name = $v->personName('name');
        $email = $v->email('email');
        $password = $v->newPassword('password', [
            'requirements' => 'Password must meet the required security requirements.'
        ]);
        $v->confirmation('password_confirm', $password, [
            'required' => 'Please confirm your password.'
        ]);
        $phone = $v->phone('phone');
        $phAddress = validatePhAddress($v, $_POST);
        $address = $phAddress['full'];

        $errors = $v->errors();
        if (($_POST['policy_consent'] ?? '') !== '1') {
            $errors['policy_consent'] = 'You must agree to the Terms of Service and Privacy Policy before creating an account.';
        } elseif (!$policySnapshotCurrent) {
            $errors['policy_consent'] = 'The policies have changed. Please review the current versions and submit again.';
        }

        $old = [
            'name' => $name,
            'email' => $email,
            'phone' => $phone
        ] + array_intersect_key($phAddress, phAddressBlank());

        $db = null;

        if (!$errors) {
            try {
                $db = getDB();
                $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
                $stmt->execute([$email]);

                if ($stmt->fetch()) {
                    $errors['email'] = 'An account with this email address already exists. Please log in or use a different email address.';
                }
            } catch (Throwable $e) {
                error_log('Registration lookup failed (' . get_class($e) . ').');
                $error = MSG_SERVER_ERROR;
                http_response_code(500);
            }
        }

        if (!$error && $errors) {
            http_response_code(422);
            $error = isset($errors['email']) &&
                     $errors['email'] === 'An account with this email address already exists. Please log in or use a different email address.'
                ? $errors['email']
                : MSG_FORM_ERRORS;
        } elseif (!$error) {
            require_once __DIR__ . '/../config/otp_rate_limit.php';

            try {
                $rateLimit = reserveOtpRequestLimit($db, 'signup', false);
            } catch (Throwable $e) {
                error_log('Registration OTP rate-limit failure (' . get_class($e) . ').');
                $error = MSG_SERVER_ERROR;
                http_response_code(500);
                $rateLimit = ['allowed' => false, 'remaining_minutes' => 0];
            }

            if (!$error && !$rateLimit['allowed']) {
                $error = 'You have requested too many verification codes. Please try again in '
                    . $rateLimit['remaining_minutes'] . ' minutes.';
                http_response_code(429);
            } elseif (!$error) {
                try {
                    $db->beginTransaction();
                    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                    if ($hashedPassword === false) {
                        throw new RuntimeException('Unable to hash registration password.');
                    }

                    $addressColumns = phAddressColumns($phAddress);
                    $stmt = $db->prepare("
                        INSERT INTO users
                            (full_name, email, password, address, phone,
                             " . implode(', ', array_keys($addressColumns)) . ",
                             role, status, email_verified_at)
                        VALUES (?, ?, ?, ?, ?, " . implode(', ', array_fill(0, count($addressColumns), '?')) . ", 'customer', 'inactive', NULL)
                    ");
                    $stmt->execute(array_merge([
                        $name,
                        $email,
                        $hashedPassword,
                        $address,
                        $phone
                    ], array_values($addressColumns)));

                    $newUserId = (int)$db->lastInsertId();
                    if (!recordPolicyConsent($db, $newUserId, 'website_registration')) {
                        throw new RuntimeException('Initial policy consent was already recorded.');
                    }
                    $db->commit();

                    session_regenerate_id(true);
                    unset($_SESSION['csrf_token']);
                    $_SESSION['pending_verification_user_id'] = $newUserId;
                    $_SESSION['pending_verification_email'] = $email;
                    unset($_SESSION['cart_synced_for']);

                    $otpResult = sendVerificationOTP($newUserId, $email, $name, true);

                    if ($otpResult['status'] === 'sent') {
                        setFlash('success', 'A verification code has been sent to your email address.');
                        header("Location: verify_otp.php");
                        exit;
                    } else {
                        try {
                            $db->beginTransaction();
                            $db->prepare('DELETE FROM user_consents WHERE user_id = ?')->execute([$newUserId]);
                            $deleteStmt = $db->prepare("
                                DELETE FROM users
                                WHERE id = ?
                                  AND email_verified_at IS NULL
                                  AND status = 'inactive'
                            ");
                            $deleteStmt->execute([$newUserId]);

                            if ($deleteStmt->rowCount() !== 1) {
                                throw new RuntimeException('Pending registration could not be removed.');
                            }
                            $db->commit();

                            unset(
                                $_SESSION['pending_verification_user_id'],
                                $_SESSION['pending_verification_email']
                            );
                            $_SESSION['registration_retry'] = [
                                'name' => $name,
                                'email' => $email,
                                'phone' => $phone
                            ] + array_intersect_key($phAddress, phAddressBlank());
                            setFlash('error', "We couldn't send your verification code right now. Please try again later.");
                            header("Location: register.php");
                            exit;
                        } catch (Throwable $e) {
                            if ($db->inTransaction()) {
                                $db->rollBack();
                            }
                            error_log('Failed to clean up an unsent registration (' . get_class($e) . ').');
                            setFlash('error', "We couldn't send your verification code right now. Please try again later.");
                            header("Location: verify_otp.php");
                            exit;
                        }
                    }
                } catch (PDOException $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    if ($e->getCode() === '23000') {
                        $errors['email'] = 'An account with this email address already exists. Please log in or use a different email address.';
                        $error = $errors['email'];
                        http_response_code(409);
                    } else {
                        error_log('Registration failed (' . get_class($e) . ').');
                        $error = MSG_SERVER_ERROR;
                        http_response_code(500);
                    }
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    error_log('Registration failed (' . get_class($e) . ').');
                    $error = MSG_SERVER_ERROR;
                    http_response_code(500);
                }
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
<button type="button" class="theme-toggle auth-theme" data-theme-toggle aria-pressed="false" aria-label="Switch to Dark Mode" title="Switch to Dark Mode">
    <i class="theme-toggle-icon fa-solid fa-sun" aria-hidden="true"></i>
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
                    <input type="password" id="password" name="password" class="input<?= invalidClass($errors, 'password') ?>"<?= invalidAttr($errors, 'password') ?> required minlength="8" maxlength="72" data-password-strength data-msg-password-weak="Password must meet the required security requirements." data-msg-maxlength="Password must meet the required security requirements." autocomplete="new-password" placeholder="••••••••">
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
                    <input type="password" id="password_confirm" name="password_confirm" class="input<?= invalidClass($errors, 'password_confirm') ?>"<?= invalidAttr($errors, 'password_confirm') ?> required maxlength="72" data-msg-required="Please confirm your password." data-match="#password" autocomplete="new-password" placeholder="••••••••">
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

            <span class="label">Delivery address</span>
            <?= renderPhAddressFields(array_intersect_key($old, phAddressBlank()), $errors, ['idPrefix' => 'addr_']) ?>

            <div class="field">
                <div id="policyConsentRow" style="display:flex; align-items:flex-start; gap:.55rem;">
                    <input type="checkbox" id="policy_consent" name="policy_consent" value="1" required aria-describedby="policyConsentText" data-error-target="#policyConsentRow" data-msg-required="You must agree to the Terms of Service and Privacy Policy before creating an account." class="<?= invalidClass($errors, 'policy_consent') ?>" style="width:auto;margin-top:.25rem;flex:0 0 auto;"<?= invalidAttr($errors, 'policy_consent') ?>>
                    <div id="policyConsentText" class="policy-consent-text">
                        <label for="policy_consent">By creating an account, you agree to our</label>
                        <a href="terms.php" target="_blank" rel="noopener">Terms of Service</a>
                        <span> and </span>
                        <a href="privacy.php" target="_blank" rel="noopener">Privacy Policy</a>.
                    </div>
                </div>
                <?= fieldError($errors, 'policy_consent') ?>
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
<script src="../assets/js/ph-address.js"></script>
<script src="../assets/js/theme-toggle.js"></script>

</body>
</html>