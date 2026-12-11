<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/policy_consent.php';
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
        $password = $v->newPassword('password');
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

$registrationStep = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['registration_step'] ?? '') === '2'
    ? 2
    : 1;
if (array_intersect(['name', 'email', 'password', 'password_confirm'], array_keys($errors))) {
    $registrationStep = 1;
}
?>
<?php
$pageShell = 'standalone';
$pageTitle = 'Create account - Project Smiski';
include __DIR__ . '/includes/header.php';
?>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/smiski.css') ?>">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-motion.css') ?>">
    <link rel="stylesheet" href="../assets/css/auth-background.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/auth-background.css') ?>">
</head>
<body>
<main class="auth-page registration-page">
    <?php require __DIR__ . '/includes/auth-background.php'; ?>
    <button type="button" class="theme-toggle auth-theme" data-theme-toggle aria-pressed="false" aria-label="Switch to Dark Mode" title="Switch to Dark Mode">
        <i class="theme-toggle-icon fa-solid fa-sun" aria-hidden="true"></i>
    </button>
    <div class="auth-card wide register-card">
        <div class="registration-topbar">
            <a id="registrationBackLogin" class="registration-back aqua-back-button" href="login.php" aria-label="Back to Log in" title="Back to Log in"<?= $registrationStep === 1 ? '' : ' hidden' ?>>
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            </a>
            <button id="registrationBackStep" type="button" class="registration-back aqua-back-button" onclick="showRegistrationStep(1)" aria-label="Back to account details" title="Back to account details"<?= $registrationStep === 2 ? '' : ' hidden' ?>>
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            </button>
            <div id="registrationStepCount" class="registration-step-count" role="status" aria-label="Step <?= $registrationStep ?> of 2"><?= $registrationStep ?>/2</div>
        </div>

        <div class="auth-head registration-heading">
            <h1 id="registrationHeading" tabindex="-1" aria-live="polite"><?= $registrationStep === 1 ? 'Create account' : 'Finish signing up' ?></h1>
        </div>

        <?php if ($error): ?>
            <div id="registrationErrorAlert" class="alert alert-danger" role="alert">
                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> <span><?= htmlspecialchars($error) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success" role="status">
                <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                <div>
                    <?= htmlspecialchars($success) ?>
                    <div style="margin-top: .4rem;"><a href="login.php">Click here to log in</a></div>
                </div>
            </div>
        <?php endif; ?>

        <form id="registerForm" method="POST" action="register.php">
            <?= csrfField() ?>
            <input type="hidden" name="registration_step" value="<?= $registrationStep ?>">

            <section id="registrationStep1" class="registration-step registration-account-grid" aria-labelledby="registrationHeading"<?= $registrationStep === 1 ? '' : ' hidden' ?>>
                <div class="field">
                    <label for="name">Full name</label>
                    <input type="text" id="name" name="name" class="input<?= invalidClass($errors, 'name') ?>"<?= invalidAttr($errors, 'name') ?> required minlength="2" maxlength="100" autocomplete="name" placeholder="Full name" value="<?= oldValue($old, 'name') ?>">
                    <?= fieldError($errors, 'name') ?>
                </div>
                <div class="field">
                    <label for="email">Email address</label>
                    <input type="email" id="email" name="email" class="input<?= invalidClass($errors, 'email') ?>"<?= invalidAttr($errors, 'email') ?> required maxlength="100" autocomplete="email" placeholder="name@example.com" value="<?= oldValue($old, 'email') ?>">
                    <?= fieldError($errors, 'email') ?>
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <div class="input-wrap">
                        <input type="password" id="password" name="password" class="input<?= invalidClass($errors, 'password') ?>"<?= invalidAttr($errors, 'password') ?> required minlength="8" data-password-strength data-password-rules="#registrationPasswordRules" data-msg-password-weak="Password does not meet the security requirements." autocomplete="new-password">
                        <button type="button" class="input-eye" title="Show password" aria-label="Show password" aria-controls="password" aria-pressed="false">
                            <i class="fa-solid fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <ul class="password-rules" id="registrationPasswordRules">
                        <li data-rule="length"><i class="fa-regular fa-circle" aria-hidden="true"></i><span>8+ characters</span></li>
                        <li data-rule="uppercase"><i class="fa-regular fa-circle" aria-hidden="true"></i><span>Uppercase letter</span></li>
                        <li data-rule="lowercase"><i class="fa-regular fa-circle" aria-hidden="true"></i><span>Lowercase letter</span></li>
                        <li data-rule="number"><i class="fa-regular fa-circle" aria-hidden="true"></i><span>Number</span></li>
                        <li data-rule="symbol"><i class="fa-regular fa-circle" aria-hidden="true"></i><span>Symbol: ! @ # $ % ^ &amp; * _ -</span></li>
                        <li data-rule="weak"><i class="fa-regular fa-circle" aria-hidden="true"></i><span>No common words or sequences</span></li>
                    </ul>
                    <?= fieldError($errors, 'password') ?>
                </div>
                <div class="field">
                    <label for="password_confirm">Confirm password</label>
                    <div class="input-wrap">
                        <input type="password" id="password_confirm" name="password_confirm" class="input<?= invalidClass($errors, 'password_confirm') ?>"<?= invalidAttr($errors, 'password_confirm') ?> required data-msg-required="Please confirm your password." autocomplete="new-password">
                        <button type="button" class="input-eye" title="Show password" aria-label="Show password" aria-controls="password_confirm" aria-pressed="false">
                            <i class="fa-solid fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="passwordMatchStatus" class="registration-match-status" role="status" aria-live="polite"></div>
                    <?= fieldError($errors, 'password_confirm') ?>
                </div>
                <div class="registration-actions registration-actions--account">
                    <button id="registrationContinue" type="button" class="btn btn-primary btn-lg" onclick="continueRegistration()" disabled>Continue</button>
                </div>
            </section>

            <section id="registrationStep2" class="registration-step registration-step--contact" aria-labelledby="registrationHeading"<?= $registrationStep === 2 ? '' : ' hidden' ?>>
                <div class="field">
                    <label for="phone">Phone number</label>
                    <input type="tel" id="phone" name="phone" class="input<?= invalidClass($errors, 'phone') ?>"<?= invalidAttr($errors, 'phone') ?> required placeholder="09XXXXXXXXX" data-phone-input inputmode="numeric" pattern="[0-9]{7,15}" maxlength="15" autocomplete="tel" title="Numbers only (7 to 15 digits)" value="<?= oldValue($old, 'phone') ?>">
                    <?= fieldError($errors, 'phone') ?>
                </div>

                <div class="registration-address">
                    <?= renderPhAddressFields(array_intersect_key($old, phAddressBlank()), $errors, ['idPrefix' => 'addr_']) ?>
                </div>

                <div class="field registration-consent">
                    <div id="policyConsentRow">
                        <input type="checkbox" id="policy_consent" name="policy_consent" value="1" required aria-label="I agree to the Terms of Service and Privacy Policy." data-error-target="#policyConsentRow" data-msg-required="You must agree to the Terms of Service and Privacy Policy before creating an account." class="<?= invalidClass($errors, 'policy_consent') ?>"<?= invalidAttr($errors, 'policy_consent') ?><?= (($_POST['policy_consent'] ?? '') === '1') ? ' checked' : '' ?>>
                        <div id="policyConsentText" class="policy-consent-text">
                            <label for="policy_consent">I agree to the</label>
                            <a href="terms.php" target="_blank" rel="noopener">Terms of Service</a>
                            <span>and</span>
                            <a href="privacy.php" target="_blank" rel="noopener">Privacy Policy</a>.
                        </div>
                    </div>
                    <?= fieldError($errors, 'policy_consent') ?>
                </div>

                <div class="registration-actions registration-actions--contact">
                    <button type="submit" class="btn btn-primary btn-lg registration-submit"<?= (($_POST['policy_consent'] ?? '') === '1') ? '' : ' disabled' ?>>Create account</button>
                </div>
            </section>
        </form>

        <div id="registrationLoginLink" class="auth-links registration-login-link"<?= $registrationStep === 1 ? '' : ' hidden' ?>>
            <span>Already have an account? <a href="login.php">Log in</a></span>
        </div>
    </div>
</main>

    <script src="../assets/js/form-validation.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/form-validation.js') ?>"></script>
<script>
var registrationStep = <?= (int)$registrationStep ?>;
var registrationAccountFields = ['name', 'email', 'password', 'password_confirm'];
var registrationContactFields = ['phone', 'addr_region', 'addr_province', 'addr_city', 'addr_barangay', 'addr_street', 'policy_consent'];

function registrationScrollBehavior() {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
}

function updatePasswordMatchStatus() {
    var password = document.getElementById('password').value;
    var confirmation = document.getElementById('password_confirm').value;
    var status = document.getElementById('passwordMatchStatus');

    if (!confirmation) {
        status.textContent = '';
        status.removeAttribute('data-state');
    } else if (password === confirmation) {
        status.textContent = 'Passwords match';
        status.dataset.state = 'match';
    } else {
        status.textContent = "Passwords don't match";
        status.dataset.state = 'mismatch';
    }
}

function updateRegistrationState() {
    var name = document.getElementById('name');
    var email = document.getElementById('email');
    var password = document.getElementById('password');
    var confirmation = document.getElementById('password_confirm');
    var continueButton = document.getElementById('registrationContinue');
    var consent = document.getElementById('policy_consent');
    var submitButton = document.querySelector('.registration-submit');
    var passwordRules = document.querySelectorAll('#registrationPasswordRules li[data-rule]');
    var validName = name.checkValidity()
        && /^[\p{L}\p{M}][\p{L}\p{M} .'\u2019-]*$/u.test(name.value.trim());
    var validPasswordCharacters = /^[A-Za-z0-9!@#$%^&*_-]*$/.test(password.value);

    if (password.value && !validPasswordCharacters) {
        var symbolRule = document.querySelector('#registrationPasswordRules [data-rule="symbol"]');
        symbolRule.classList.remove('met');
        var symbolIcon = symbolRule.querySelector('i');
        if (symbolIcon) symbolIcon.className = 'fa-regular fa-circle';
    }

    var passwordRulesMet = passwordRules.length > 0
        && Array.prototype.every.call(passwordRules, function (rule) { return rule.classList.contains('met'); });

    continueButton.disabled = !(
        validName
        && email.checkValidity()
        && password.checkValidity()
        && passwordRulesMet
        && validPasswordCharacters
        && confirmation.checkValidity()
        && password.value === confirmation.value
    );
    submitButton.disabled = !consent.checked;
    updatePasswordMatchStatus();
}

function setRegistrationStep(step, moveFocus) {
    registrationStep = step === 2 ? 2 : 1;
    document.getElementById('registrationStep1').hidden = registrationStep !== 1;
    document.getElementById('registrationStep2').hidden = registrationStep !== 2;
    document.querySelector('[name="registration_step"]').value = String(registrationStep);

    var title = document.getElementById('registrationHeading');
    title.textContent = registrationStep === 1 ? 'Create account' : 'Finish signing up';
    document.getElementById('registrationBackLogin').hidden = registrationStep !== 1;
    document.getElementById('registrationBackStep').hidden = registrationStep !== 2;
    document.getElementById('registrationLoginLink').hidden = registrationStep !== 1;

    var stepCount = document.getElementById('registrationStepCount');
    stepCount.textContent = registrationStep + '/2';
    stepCount.setAttribute('aria-label', 'Step ' + registrationStep + ' of 2');

    if (moveFocus) {
        title.focus();
        document.querySelector('.register-card').scrollIntoView({ behavior: registrationScrollBehavior(), block: 'start' });
    }
}

function validateRegistrationFields(ids) {
    var firstInvalid = null;
    ids.forEach(function (id) {
        var field = document.getElementById(id);
        if (field.disabled) {
            if (field.getAttribute('aria-busy') === 'true') {
                FormValidation.showError(field, 'Please wait for this location list to finish loading.');
                if (!firstInvalid) firstInvalid = field;
            } else {
                FormValidation.clearError(field);
            }
            return;
        }
        var valid = FormValidation.validateField(field);
        if (valid && id === 'password_confirm' && field.value !== document.getElementById('password').value) {
            FormValidation.showError(field, "Passwords don't match.");
            valid = false;
        }
        if (valid && id === 'name' && !/^[\p{L}\p{M}][\p{L}\p{M} .'\u2019-]*$/u.test(field.value.trim())) {
            FormValidation.showError(field, 'Please enter a valid name using letters, spaces, periods, apostrophes or hyphens only.');
            valid = false;
        }
        if (!valid && !firstInvalid) firstInvalid = field;
    });
    return firstInvalid;
}

function focusRegistrationField(field) {
    var focusTarget = field && field.disabled ? document.getElementById('addr_region') : field;
    if (!focusTarget || focusTarget.disabled) return;
    focusTarget.focus();
    focusTarget.scrollIntoView({ behavior: registrationScrollBehavior(), block: 'center' });
}

function continueRegistration() {
    var firstInvalid = validateRegistrationFields(registrationAccountFields);
    if (firstInvalid) {
        focusRegistrationField(firstInvalid);
        return;
    }
    setRegistrationStep(2, true);
}

function showRegistrationStep(step) {
    setRegistrationStep(step, true);
}

document.getElementById('registerForm').addEventListener('submit', function (event) {
    var accountInvalid = validateRegistrationFields(registrationAccountFields);
    if (accountInvalid) {
        event.preventDefault();
        setRegistrationStep(1, true);
        focusRegistrationField(accountInvalid);
        return;
    }
    if (registrationStep === 1) {
        event.preventDefault();
        continueRegistration();
        return;
    }
    var contactInvalid = validateRegistrationFields(registrationContactFields);
    if (contactInvalid) {
        event.preventDefault();
        focusRegistrationField(contactInvalid);
    }
});

setRegistrationStep(registrationStep, false);
registrationAccountFields.forEach(function (id) {
    document.getElementById(id).addEventListener('input', function () {
        window.setTimeout(updateRegistrationState, 0);
    });
});
document.getElementById('policy_consent').addEventListener('change', updateRegistrationState);
document.addEventListener('DOMContentLoaded', updateRegistrationState);
</script>
<script src="../assets/js/ph-address.js"></script>
<script src="../assets/js/theme-toggle.js"></script>
<script src="../assets/js/password-toggle.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/password-toggle.js') ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>