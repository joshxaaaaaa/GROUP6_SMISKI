<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/ph_address.php';

if (isAdminLoggedIn()) {
    setFlash('error', MSG_UNAUTHORIZED . ' Admin accounts are managed from the admin panel.');
    header("Location: ../admin/index.php", true, 303);
    exit;
}
if (!isCustomerLoggedIn()) {
    $_SESSION['redirect_after_login'] = 'profile.php';
    $_SESSION['login_prompt'] = 'Please log in to view your account.';
    header("Location: login.php", true, 303);
    exit;
}

$db = getDB();
$customerId = (int)$_SESSION['user_id'];

function loadCustomerAccount(PDO $db, $customerId) {
    $stmt = $db->prepare("SELECT id, full_name, email, phone, address, profile_picture, street_address, region_code, region_name, province_code, province_name, city_code, city_name, barangay_code, barangay_name, status, created_at, updated_at FROM users WHERE id = ? AND role = 'customer'");
    $stmt->execute([$customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

$account = loadCustomerAccount($db, $customerId);
if (!$account || $account['status'] !== 'active') {
    $_SESSION = [];
    session_regenerate_id(true);
    setFlash('error', 'Your account is not available. Please log in again or contact support.');
    header("Location: login.php", true, 303);
    exit;
}

$successMessage = getFlash('success');
$formError = getFlash('error');
$errors = [];
$old = [];
$profileReturnPath = (($_POST['profile_tab'] ?? '') === 'address') ? 'profile.php?tab=address' : 'profile.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        $formError = MSG_SESSION_EXPIRED;
        http_response_code(403);
        if (isAjaxRequest()) {
            jsonResponse(403, ['success' => false, 'message' => $formError]);
        }
    } else {
        $action = (string)($_POST['action'] ?? 'update_profile');

        if ($action === 'upload_profile_picture') {
            $allowedTypes = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            ];
            $image = checkImageUpload('profile_picture', $allowedTypes, 5242880, true);
            if ($image['error'] !== null) {
                $errors['profile_picture'] = $image['error'];
                $formError = 'Your profile picture was not updated. ' . MSG_FORM_ERRORS;
                http_response_code(422);
                if (isAjaxRequest()) {
                    jsonResponse(422, ['success' => false, 'message' => $image['error']]);
                }
            } else {
                $newPath = null;
                try {
                    $newPath = storeCheckedUpload($image, 'profile-pictures', 'avatar_' . $customerId);
                    $update = $db->prepare("UPDATE users SET profile_picture = ? WHERE id = ? AND role = 'customer'");
                    $update->execute([$newPath, $customerId]);
                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException('Profile picture update did not affect the authenticated customer.');
                    }
                    $oldPath = (string)($account['profile_picture'] ?? '');
                    if ($oldPath !== '' && strpos($oldPath, 'assets/uploads/profile-pictures/') === 0 && strpos($oldPath, '..') === false) {
                        $oldAbsolute = __DIR__ . '/../' . $oldPath;
                        if (is_file($oldAbsolute)) {
                            @unlink($oldAbsolute);
                        }
                    }
                    $_SESSION['user_profile_picture'] = $newPath;
                    setFlash('success', 'Your profile picture has been updated successfully.');
                    if (isAjaxRequest()) {
                        jsonResponse(200, [
                            'success' => true,
                            'message' => 'Your profile picture has been updated successfully.',
                            'image_url' => '../' . $newPath,
                        ]);
                    }
                    header("Location: profile.php", true, 303);
                    exit;
                } catch (Exception $e) {
                    if ($newPath !== null) {
                        deleteStoredUpload($newPath);
                    }
                    $formError = 'Your profile picture was not updated. ' . safeErrorMessage($e, 'Profile picture upload failed');
                    http_response_code(500);
                    if (isAjaxRequest()) {
                        jsonResponse(500, ['success' => false, 'message' => $formError]);
                    }
                }
            }
        } elseif ($action === 'remove_profile_picture') {
            try {
                $oldPath = (string)($account['profile_picture'] ?? '');
                $update = $db->prepare("UPDATE users SET profile_picture = NULL WHERE id = ? AND role = 'customer'");
                $update->execute([$customerId]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('Profile picture removal did not affect the authenticated customer.');
                }
                if ($oldPath !== '' && strpos($oldPath, 'assets/uploads/profile-pictures/') === 0 && strpos($oldPath, '..') === false) {
                    $oldAbsolute = __DIR__ . '/../' . $oldPath;
                    if (is_file($oldAbsolute)) {
                        @unlink($oldAbsolute);
                    }
                }
                $_SESSION['user_profile_picture'] = '';
                if (isAjaxRequest()) {
                    jsonResponse(200, [
                        'success' => true,
                        'message' => 'Your profile picture has been removed.',
                        'image_url' => null,
                    ]);
                }
                setFlash('success', 'Your profile picture has been removed.');
                header("Location: profile.php", true, 303);
                exit;
            } catch (Exception $e) {
                $formError = 'Your profile picture was not removed. ' . safeErrorMessage($e, 'Profile picture removal failed');
                http_response_code(500);
                if (isAjaxRequest()) {
                    jsonResponse(500, ['success' => false, 'message' => $formError]);
                }
            }
        } elseif ($action === 'update_profile') {
            $v = new Validator($_POST);
            $name = $v->personName('full_name');
            $email = $v->email('email');
            $phone = $v->phone('phone');
            $phAddress = validatePhAddress($v, $_POST);
            $address = $phAddress['full'];
            $old = ['full_name' => $name, 'email' => $email, 'phone' => $phone] + array_intersect_key($phAddress, phAddressBlank());

            $emailChanged = !$v->hasError('email') && $email !== strtolower($account['email']);
            if ($emailChanged) {
                $dup = $db->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
                $dup->execute([$email, $customerId]);
                if ($dup->fetch()) {
                    $v->addError('email', MSG_EMAIL_TAKEN);
                }
                $currentPassword = $v->loginPassword('current_password');
                if (!$v->hasError('current_password')) {
                    $hashStmt = $db->prepare("SELECT password FROM users WHERE id = ? AND role = 'customer'");
                    $hashStmt->execute([$customerId]);
                    if (!password_verify($currentPassword, (string)$hashStmt->fetchColumn())) {
                        $v->addError('current_password', MSG_CURRENT_PASSWORD);
                    }
                }
            }

            $errors = $v->errors();
            if ($errors) {
                $formError = 'Your profile was not updated. ' . MSG_FORM_ERRORS;
                http_response_code(422);
            } elseif ($name === $account['full_name'] && !$emailChanged && $phone === (string)$account['phone'] && $address === (string)$account['address']
                && phAddressColumns($phAddress) === phAddressColumns(phAddressFromRow($account))) {
                setFlash('success', 'No changes were made to your profile.');
                header("Location: " . $profileReturnPath, true, 303);
                exit;
            } else {
                try {
                    $db->beginTransaction();
                    $addressColumns = phAddressColumns($phAddress);
                    $addressSet = implode(', ', array_map(function ($column) { return $column . ' = ?'; }, array_keys($addressColumns)));
                    $update = $db->prepare("UPDATE users SET full_name = ?, email = ?, phone = ?, address = ?, $addressSet WHERE id = ? AND role = 'customer'");
                    $update->execute(array_merge([$name, $email, $phone, $address], array_values($addressColumns), [$customerId]));
                    if ($emailChanged) {
                        $db->prepare("UPDATE contact_messages SET email = ? WHERE user_id = ?")->execute([$email, $customerId]);
                    }
                    $db->commit();

                    $_SESSION['user_name'] = $name;
                    $_SESSION['user_email'] = $email;
                    $_SESSION['user_phone'] = $phone;
                    $_SESSION['user_address'] = $address;
                    logActivity($customerId, 'PROFILE_UPDATED', 'Customer updated profile' . ($emailChanged ? ' (email changed to ' . $email . ')' : ''));
                    setFlash('success', 'Your profile has been updated successfully.');
                    header("Location: " . $profileReturnPath, true, 303);
                    exit;
                } catch (PDOException $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    if ($e->getCode() === '23000') {
                        $errors['email'] = MSG_EMAIL_TAKEN;
                        $formError = 'Your profile was not updated. ' . MSG_EMAIL_TAKEN;
                        http_response_code(409);
                    } else {
                        $formError = 'Your profile was not updated. ' . safeErrorMessage($e, 'Profile update failed');
                        http_response_code(500);
                    }
                }
            }
        }
    }
}

$statsStmt = $db->prepare("SELECT COUNT(*) AS total_orders, SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) AS delivered_orders, SUM(CASE WHEN status IN ('pending', 'processing', 'shipped') THEN 1 ELSE 0 END) AS open_orders FROM orders WHERE customer_id = ?");
$statsStmt->execute([$customerId]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

$reviewCount = 0;
try {
    ensureStoreSchema();
    $reviewStmt = $db->prepare("SELECT COUNT(*) FROM product_reviews WHERE customer_id = ? AND deleted_at IS NULL");
    $reviewStmt->execute([$customerId]);
    $reviewCount = (int)$reviewStmt->fetchColumn();
} catch (Exception $e) {
    logAppError('Loading review count failed', $e);
}

$form = $old ?: ['full_name' => $account['full_name'], 'email' => $account['email'], 'phone' => $account['phone']] + phAddressFromRow($account);
$memberSince = date('F j, Y', strtotime($account['created_at']));
$originalAddress = phAddressFromRow($account);
$profileOriginalValues = [
    'full_name' => (string)$account['full_name'],
    'email' => strtolower((string)$account['email']),
    'phone' => (string)($account['phone'] ?? ''),
] + $originalAddress;
$activeProfileTab = ($_GET['tab'] ?? '') === 'address' ? 'address' : 'profile';
if (array_intersect(['street_address', 'region_code', 'province_code', 'city_code', 'barangay_code'], array_keys($errors))) {
    $activeProfileTab = 'address';
}
$profilePictureUrl = null;
$storedProfilePicture = (string)($account['profile_picture'] ?? '');
if ($storedProfilePicture !== '' && strpos($storedProfilePicture, 'assets/uploads/profile-pictures/') === 0 && strpos($storedProfilePicture, '..') === false) {
    $profileAbsolute = __DIR__ . '/../' . $storedProfilePicture;
    if (is_file($profileAbsolute)) {
        $profilePictureUrl = '../' . $storedProfilePicture;
    }
}

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="container profile-page">
    <div class="page-head profile-page-head">
        <div>
            <h1>My profile</h1>
            <p>View your account details and keep your contact and delivery information up to date.</p>
        </div>
    </div>
    <div class="profile-alerts">
        <?= alertBox('success', $successMessage) ?>
        <?= alertBox('error', $formError) ?>
    </div>

    <div class="profile-layout">
        <aside class="card profile-sidebar">
            <div class="account-id profile-identity">
                <div class="profile-avatar-wrap">
                    <button type="button" class="account-avatar account-avatar-button" id="openProfilePicture" aria-label="Open profile picture settings" aria-haspopup="dialog" aria-controls="profilePictureModal" title="Change profile picture">
                        <?php if ($profilePictureUrl): ?>
                            <img src="<?= htmlspecialchars($profilePictureUrl) ?>" alt="">
                        <?php else: ?>
                            <i class="fa-solid fa-user" aria-hidden="true"></i>
                        <?php endif; ?>
                    </button>
                    <button type="button" class="profile-avatar-camera" id="openProfilePictureCamera" aria-label="Change profile picture" aria-haspopup="dialog" aria-controls="profilePictureModal" title="Change profile picture">
                        <i class="fa-solid fa-camera" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="profile-identity-copy">
                    <h3><?= htmlspecialchars($account['full_name']) ?></h3>
                    <div class="faint profile-email"><?= htmlspecialchars($account['email']) ?></div>
                </div>
            </div>

            <div class="profile-member-since">
                <span>Member since</span>
                <strong><?= htmlspecialchars($memberSince) ?></strong>
            </div>

            <nav class="profile-tabs" aria-label="Profile sections">
                <div class="profile-tablist" role="tablist" aria-label="Editable profile sections">
                    <button type="button" class="profile-tab<?= $activeProfileTab === 'profile' ? ' is-active' : '' ?>" id="profileTab" role="tab" aria-selected="<?= $activeProfileTab === 'profile' ? 'true' : 'false' ?>" aria-controls="profilePanel" tabindex="<?= $activeProfileTab === 'profile' ? '0' : '-1' ?>" data-profile-tab="profile">
                        <i class="fa-solid fa-user" aria-hidden="true"></i><span>Profile</span>
                    </button>
                    <button type="button" class="profile-tab<?= $activeProfileTab === 'address' ? ' is-active' : '' ?>" id="addressTab" role="tab" aria-selected="<?= $activeProfileTab === 'address' ? 'true' : 'false' ?>" aria-controls="addressPanel" tabindex="<?= $activeProfileTab === 'address' ? '0' : '-1' ?>" data-profile-tab="address">
                        <i class="fa-solid fa-location-dot" aria-hidden="true"></i><span>Address</span>
                    </button>
                </div>
                <a href="change_password.php" class="profile-tab">
                    <i class="fa-solid fa-shield-halved" aria-hidden="true"></i><span>Security</span>
                </a>
            </nav>
        </aside>

        <main class="profile-main">
            <div class="account-stats profile-stats">
                <div class="account-stat"><strong><?= (int)$stats['total_orders'] ?></strong><span>Orders</span></div>
                <div class="account-stat"><strong><?= (int)$stats['open_orders'] ?></strong><span>In progress</span></div>
                <div class="account-stat"><strong><?= (int)$stats['delivered_orders'] ?></strong><span>Completed</span></div>
                <div class="account-stat"><strong><?= $reviewCount ?></strong><span>Reviews</span></div>
            </div>

            <section class="card profile-content">
                <form method="POST" action="profile.php" id="profileForm" data-original="<?= htmlspecialchars(json_encode($profileOriginalValues, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_profile">

                <input type="hidden" name="profile_tab" id="profileTabValue" value="<?= htmlspecialchars($activeProfileTab) ?>">

                <div class="profile-panel-heading">
                    <h2 id="profileContentTitle"><?= $activeProfileTab === 'address' ? 'Delivery address' : 'Profile details' ?></h2>
                    <p id="profileContentDescription"><?= $activeProfileTab === 'address' ? 'Keep your delivery location up to date.' : 'Manage the personal details for your account.' ?></p>
                </div>

                <section id="profilePanel" class="profile-tab-panel" role="tabpanel" aria-labelledby="profileTab"<?= $activeProfileTab !== 'profile' ? ' hidden' : '' ?>>
                    <div class="field">
                        <label for="full_name">Full name</label>
                        <input type="text" id="full_name" name="full_name" required minlength="2" maxlength="100" autocomplete="name" value="<?= oldValue($form, 'full_name') ?>" class="input<?= invalidClass($errors, 'full_name') ?>"<?= invalidAttr($errors, 'full_name') ?>>
                        <?= fieldError($errors, 'full_name') ?>
                    </div>

                    <div class="field">
                        <label for="email">Email address</label>
                        <input type="email" id="email" name="email" required maxlength="100" autocomplete="email" data-original="<?= htmlspecialchars(strtolower($account['email'])) ?>" value="<?= oldValue($form, 'email') ?>" class="input<?= invalidClass($errors, 'email') ?>"<?= invalidAttr($errors, 'email') ?>>
                        <?= fieldError($errors, 'email') ?>
                        <small class="field-hint">Changing your email also moves your support messages to the new address.</small>
                    </div>

                    <div class="field">
                        <label for="phone">Phone number</label>
                        <input type="tel" id="phone" name="phone" required data-phone-input inputmode="numeric" pattern="[0-9]{7,15}" maxlength="15" autocomplete="tel" placeholder="09123456789" title="Numbers only (7 to 15 digits)" value="<?= oldValue($form, 'phone') ?>" class="input<?= invalidClass($errors, 'phone') ?>"<?= invalidAttr($errors, 'phone') ?>>
                        <?= fieldError($errors, 'phone') ?>
                    </div>

                    <div class="field" id="currentPasswordGroup" style="<?= isset($errors['current_password']) || (($old['email'] ?? strtolower($account['email'])) !== strtolower($account['email'])) ? '' : 'display: none;' ?>">
                        <label for="current_password">Current password</label>
                        <div class="input-wrap">
                            <input type="password" id="current_password" name="current_password" autocomplete="current-password" placeholder="Enter your current password" class="input<?= invalidClass($errors, 'current_password') ?>"<?= invalidAttr($errors, 'current_password') ?>>
                            <button type="button" class="input-eye" title="Show password" aria-label="Show password" aria-controls="current_password" aria-pressed="false">
                                <i class="fa-solid fa-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                        <?= fieldError($errors, 'current_password') ?>
                        <small class="field-hint">Required to confirm it's you when you change your email address.</small>
                    </div>
                </section>

                <section id="addressPanel" class="profile-tab-panel" role="tabpanel" aria-labelledby="addressTab"<?= $activeProfileTab !== 'address' ? ' hidden' : '' ?>>
                    <div class="profile-address-fields">
                        <?= renderPhAddressFields(array_intersect_key($form, phAddressBlank()), $errors, ['idPrefix' => 'addr_', 'legacy' => $account['address'] ?? '']) ?>
                    </div>
                </section>

                <div class="btn-row profile-form-actions">
                    <button type="submit" class="btn btn-primary profile-save" id="profileSave" disabled>
                        <i class="fa-solid fa-floppy-disk"></i> Save changes
                    </button>
                    <a href="profile.php" class="btn btn-secondary profile-discard" id="profileDiscard" aria-disabled="true" tabindex="-1">
                        <i class="fa-solid fa-rotate-left"></i> Discard changes
                    </a>
                </div>
                </form>
            </section>
        </main>
    </div>
</div>

<div class="modal-overlay profile-picture-overlay" id="profilePictureModal" role="dialog" aria-modal="true" aria-labelledby="profilePictureTitle" aria-describedby="profilePictureDescription">
    <section class="modal-card profile-picture-modal">
        <button type="button" class="modal-close profile-picture-close" id="profilePictureClose" aria-label="Close profile picture dialog">&times;</button>
        <header class="profile-picture-header">
            <h2 id="profilePictureTitle">Profile picture</h2>
            <p id="profilePictureDescription">Choose a photo that helps people recognize your account.</p>
        </header>

        <div class="profile-picture-preview-wrap">
            <div class="profile-picture-preview" id="profilePicturePreview">
                <?php if ($profilePictureUrl): ?>
                    <img src="<?= htmlspecialchars($profilePictureUrl) ?>" alt="<?= htmlspecialchars($account['full_name']) ?> profile picture">
                <?php else: ?>
                    <i class="fa-solid fa-camera" aria-hidden="true"></i>
                <?php endif; ?>
            </div>
        </div>

        <form method="POST" action="profile.php" enctype="multipart/form-data" class="profile-picture-form" id="profilePictureUploadForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="upload_profile_picture">
            <input type="file" id="profile_picture" name="profile_picture" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" required hidden>
            <button type="button" class="btn btn-secondary profile-picture-upload" id="profilePictureChoose">
                <i class="fa-solid fa-upload" aria-hidden="true"></i>
                <span><?= $profilePictureUrl ? 'Change Photo' : 'Upload Photo' ?></span>
            </button>
            <p class="profile-picture-filename" id="profilePictureFilename" aria-live="polite"><?= $profilePictureUrl ? '' : 'No new photo selected' ?></p>
            <p class="profile-picture-requirements">JPEG, PNG, or WebP. Maximum 5 MB.</p>
            <div class="profile-picture-status" id="profilePictureStatus" role="status" aria-live="polite"><?= isset($errors['profile_picture']) ? htmlspecialchars($errors['profile_picture']) : '' ?></div>

            <div class="profile-picture-actions">
                <button type="submit" class="btn btn-primary" id="profilePictureSave" disabled>
                    <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> <span id="profilePictureSaveLabel">Save Changes</span>
                </button>
                <button type="button" class="btn btn-secondary" id="profilePictureCancel">Cancel</button>
            </div>
        </form>

        <form method="POST" action="profile.php" id="removeProfilePictureForm" class="profile-picture-remove-form">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="remove_profile_picture">
            <button type="submit" class="profile-picture-remove" id="profilePictureRemove"<?= $profilePictureUrl ? '' : ' hidden' ?>>
                Remove Photo
            </button>
        </form>
    </section>
</div>

<script src="../assets/js/ph-address.js"></script>
<script>
const profilePictureInput = document.getElementById('profile_picture');
const profilePicturePreview = document.getElementById('profilePicturePreview');
const profilePictureSave = document.getElementById('profilePictureSave');
const profilePictureSaveLabel = document.getElementById('profilePictureSaveLabel');
const profilePictureModal = document.getElementById('profilePictureModal');
const openProfilePicture = document.getElementById('openProfilePicture');
const openProfilePictureCamera = document.getElementById('openProfilePictureCamera');
const profilePictureChoose = document.getElementById('profilePictureChoose');
const profilePictureChooseLabel = profilePictureChoose ? profilePictureChoose.querySelector('span') : null;
const profilePictureFilename = document.getElementById('profilePictureFilename');
const profilePictureStatus = document.getElementById('profilePictureStatus');
const profilePictureClose = document.getElementById('profilePictureClose');
const profilePictureCancel = document.getElementById('profilePictureCancel');
const profilePictureRemoveForm = document.getElementById('removeProfilePictureForm');
const profilePictureRemove = document.getElementById('profilePictureRemove');
const profilePictureUploadForm = document.getElementById('profilePictureUploadForm');
const navAccountToggle = document.getElementById('navAccountToggle');
const profileAvatar = document.getElementById('openProfilePicture');
let currentProfilePictureUrl = <?= json_encode($profilePictureUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let profilePictureReturnFocus = null;
let profilePictureProcessing = false;
let selectedProfilePictureIsValid = false;

function openProfilePictureModal() {
    if (!profilePictureModal) return;
    profilePictureReturnFocus = document.activeElement;
    resetProfilePictureSelection();
    profilePictureModal.classList.add('active');
    document.body.style.overflow = 'hidden';
    if (profilePictureClose) setTimeout(function () { profilePictureClose.focus(); }, 30);
}

function closeProfilePictureModal() {
    if (!profilePictureModal || profilePictureProcessing) return;
    resetProfilePictureSelection();
    setProfilePictureStatus('', '');
    profilePictureModal.classList.remove('active');
    document.body.style.overflow = '';
    if (profilePictureReturnFocus && typeof profilePictureReturnFocus.focus === 'function') {
        profilePictureReturnFocus.focus();
    }
}

function setProfilePictureStatus(message, state) {
    if (!profilePictureStatus) return;
    profilePictureStatus.textContent = message;
    if (state) profilePictureStatus.dataset.state = state;
    else delete profilePictureStatus.dataset.state;
}

function renderProfilePicturePreview(url) {
    if (!profilePicturePreview) return;
    profilePicturePreview.replaceChildren();
    if (url) {
        const image = document.createElement('img');
        image.src = url;
        image.alt = 'Profile picture preview';
        profilePicturePreview.appendChild(image);
    } else {
        const camera = document.createElement('i');
        camera.className = 'fa-solid fa-camera';
        camera.setAttribute('aria-hidden', 'true');
        profilePicturePreview.appendChild(camera);
    }
}

function updateProfilePictureDisplays(url) {
    currentProfilePictureUrl = url;
    renderProfilePicturePreview(url);
    if (profileAvatar) {
        profileAvatar.replaceChildren();
        if (url) {
            const image = document.createElement('img');
            image.src = url;
            image.alt = '';
            profileAvatar.appendChild(image);
        } else {
            const camera = document.createElement('i');
            camera.className = 'fa-solid fa-camera';
            camera.setAttribute('aria-hidden', 'true');
            profileAvatar.appendChild(camera);
        }
    }
    if (navAccountToggle) {
        const label = navAccountToggle.querySelector('.nav-account-label');
        const currentImage = navAccountToggle.querySelector('.nav-account-avatar');
        const currentIcon = navAccountToggle.querySelector('.nav-account-icon');
        if (currentImage) currentImage.remove();
        if (currentIcon) currentIcon.remove();
        if (url) {
            const image = document.createElement('img');
            image.src = url;
            image.alt = '';
            image.className = 'nav-account-avatar';
            image.setAttribute('aria-hidden', 'true');
            navAccountToggle.insertBefore(image, label);
        } else {
            const icon = document.createElement('i');
            icon.className = 'fa-solid fa-user nav-account-icon';
            icon.setAttribute('aria-hidden', 'true');
            navAccountToggle.insertBefore(icon, label);
        }
    }
    if (profilePictureRemove) profilePictureRemove.hidden = !url;
    if (profilePictureChooseLabel) profilePictureChooseLabel.textContent = url ? 'Change Photo' : 'Upload Photo';
}

function syncProfilePictureSaveState() {
    if (profilePictureSave) profilePictureSave.disabled = profilePictureProcessing || !selectedProfilePictureIsValid;
}

function resetProfilePictureSelection() {
    if (profilePictureInput) profilePictureInput.value = '';
    selectedProfilePictureIsValid = false;
    if (profilePictureFilename) profilePictureFilename.textContent = currentProfilePictureUrl ? '' : 'No new photo selected';
    renderProfilePicturePreview(currentProfilePictureUrl);
    syncProfilePictureSaveState();
}

function setProfilePictureProcessing(processing, operation) {
    profilePictureProcessing = processing;
    profilePictureModal.setAttribute('aria-busy', processing ? 'true' : 'false');
    [profilePictureClose, profilePictureCancel, profilePictureChoose, profilePictureRemove, profilePictureInput].forEach(function (control) {
        if (control) control.disabled = processing;
    });
    if (profilePictureSaveLabel) {
        profilePictureSaveLabel.textContent = processing
            ? (operation === 'remove' ? 'Removing...' : 'Saving...')
            : 'Save Changes';
    }
    syncProfilePictureSaveState();
}

function submitProfilePictureForm(form, expectedAction, formData) {
    const requestUrl = new URL(form.getAttribute('action') || window.location.href, window.location.href);
    requestUrl.searchParams.set('ajax', '1');

    return fetch(requestUrl, {
        method: 'POST',
        body: formData,
        credentials: 'same-origin',
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        }
    }).then(function (response) {
        return response.text().then(function (responseText) {
            let payload;
            try {
                payload = JSON.parse(responseText);
            } catch (error) {
                throw new Error('The server returned an unexpected response. Please reload the page and try again.');
            }
            if (!response.ok || !payload || payload.success !== true) {
                throw new Error(payload && payload.message ? payload.message : 'The request could not be completed. Please try again.');
            }
            if (expectedAction === 'upload' && typeof payload.image_url !== 'string') {
                throw new Error('The saved profile picture could not be displayed. Please reload your profile.');
            }
            return payload;
        });
    });
}

function profilePictureRequestError(error, operation) {
    if (error instanceof TypeError) {
        return operation === 'remove'
            ? 'Your profile picture could not be removed right now. Check your connection and try again.'
            : 'Your profile picture could not be saved right now. Check your connection and try again.';
    }
    return error.message || 'The request could not be completed. Please try again.';
}

if (openProfilePicture) {
    openProfilePicture.addEventListener('click', openProfilePictureModal);
}
if (openProfilePictureCamera) {
    openProfilePictureCamera.addEventListener('click', openProfilePictureModal);
}

if (profilePictureClose) profilePictureClose.addEventListener('click', closeProfilePictureModal);
if (profilePictureCancel) profilePictureCancel.addEventListener('click', closeProfilePictureModal);
if (profilePictureModal) {
    profilePictureModal.addEventListener('click', function (event) {
        if (event.target === profilePictureModal) closeProfilePictureModal();
    });
}
if (profilePictureChoose && profilePictureInput) {
    profilePictureChoose.addEventListener('click', function () {
        if (!profilePictureProcessing) profilePictureInput.click();
    });
}

document.addEventListener('keydown', function (event) {
    if (!profilePictureModal || !profilePictureModal.classList.contains('active')) return;
    if (event.key === 'Escape') {
        if (!profilePictureProcessing) closeProfilePictureModal();
        else event.preventDefault();
        event.stopPropagation();
    }
    if (event.key === 'Tab') {
        if (profilePictureProcessing) {
            event.preventDefault();
            return;
        }
        const focusable = Array.prototype.filter.call(profilePictureModal.querySelectorAll('a[href], button:not([disabled]), input:not([disabled])'), function (element) {
            return element.offsetParent !== null;
        });
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
});

if (profilePictureInput && profilePicturePreview && profilePictureSave) {
    profilePictureInput.addEventListener('change', function () {
        const file = this.files && this.files[0];
        if (!file) {
            selectedProfilePictureIsValid = false;
            if (profilePictureFilename) profilePictureFilename.textContent = currentProfilePictureUrl ? '' : 'No new photo selected';
            renderProfilePicturePreview(currentProfilePictureUrl);
            setProfilePictureStatus('', '');
            syncProfilePictureSaveState();
            return;
        }

        if (profilePictureFilename) profilePictureFilename.textContent = file.name;
        selectedProfilePictureIsValid = false;
        syncProfilePictureSaveState();
        const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!allowedTypes.includes(file.type)) {
            setProfilePictureStatus('Please select a valid JPEG, PNG, or WebP image.', 'error');
            renderProfilePicturePreview(currentProfilePictureUrl);
            syncProfilePictureSaveState();
            return;
        }
        if (file.size > 5242880) {
            setProfilePictureStatus('The selected image exceeds the 5 MB size limit.', 'error');
            renderProfilePicturePreview(currentProfilePictureUrl);
            syncProfilePictureSaveState();
            return;
        }

        renderProfilePicturePreview(currentProfilePictureUrl);
        setProfilePictureStatus('Preparing preview...', '');
        const reader = new FileReader();
        reader.onload = function (event) {
            if (!profilePictureInput.files || profilePictureInput.files[0] !== file) return;
            if (typeof event.target.result !== 'string') {
                setProfilePictureStatus('The selected image could not be previewed. Please choose another file.', 'error');
                syncProfilePictureSaveState();
                return;
            }
            renderProfilePicturePreview(event.target.result);
            selectedProfilePictureIsValid = true;
            setProfilePictureStatus('', '');
            syncProfilePictureSaveState();
        };
        reader.onerror = function () {
            if (!profilePictureInput.files || profilePictureInput.files[0] !== file) return;
            selectedProfilePictureIsValid = false;
            setProfilePictureStatus('The selected image could not be previewed. Please choose another file.', 'error');
            syncProfilePictureSaveState();
        };
        reader.readAsDataURL(file);
    });
}

if (profilePictureUploadForm) {
    profilePictureUploadForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (profilePictureProcessing || !selectedProfilePictureIsValid) return;
        const formData = new FormData(profilePictureUploadForm);
        setProfilePictureProcessing(true, 'save');
        setProfilePictureStatus('Saving your profile picture...', '');
        submitProfilePictureForm(profilePictureUploadForm, 'upload', formData).then(function () {
            window.location.assign('profile.php');
        }).catch(function (error) {
            setProfilePictureStatus(profilePictureRequestError(error, 'save'), 'error');
        }).finally(function () {
            setProfilePictureProcessing(false);
        });
    });
}

if (profilePictureRemoveForm) {
    profilePictureRemoveForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (profilePictureProcessing || !currentProfilePictureUrl) return;
        window.requestAppConfirmation('Remove your profile picture?').then(function (confirmed) {
            if (!confirmed || profilePictureProcessing || !currentProfilePictureUrl) return;
            const formData = new FormData(profilePictureRemoveForm);
            setProfilePictureProcessing(true, 'remove');
            setProfilePictureStatus('Removing your profile picture...', '');
            submitProfilePictureForm(profilePictureRemoveForm, 'remove', formData).then(function (payload) {
                updateProfilePictureDisplays(payload.image_url);
                resetProfilePictureSelection();
                setProfilePictureStatus(payload.message, 'success');
            }).catch(function (error) {
                setProfilePictureStatus(profilePictureRequestError(error, 'remove'), 'error');
            }).finally(function () {
                setProfilePictureProcessing(false);
            });
        });
    });
}

(function () {
    const form = document.getElementById('profileForm');
    if (!form) return;

    const original = JSON.parse(form.dataset.original);
    const trackedFields = ['full_name', 'email', 'phone', 'street_address', 'region_code', 'province_code', 'city_code', 'barangay_code'];
    const saveButton = document.getElementById('profileSave');
    const discardLink = document.getElementById('profileDiscard');
    const activeTabInput = document.getElementById('profileTabValue');
    const title = document.getElementById('profileContentTitle');
    const description = document.getElementById('profileContentDescription');
    const tabs = Array.from(document.querySelectorAll('[data-profile-tab]'));
    const panels = {
        profile: document.getElementById('profilePanel'),
        address: document.getElementById('addressPanel')
    };

    function currentValue(name) {
        const field = form.elements.namedItem(name);
        if (!field) return '';
        const value = String(field.value || '').trim();
        return name === 'email' ? value.toLowerCase() : value;
    }

    function syncChangedState() {
        const changed = trackedFields.some(function (name) {
            const initial = String(original[name] || '').trim();
            return currentValue(name) !== (name === 'email' ? initial.toLowerCase() : initial);
        });

        saveButton.disabled = !changed;
        discardLink.setAttribute('aria-disabled', changed ? 'false' : 'true');
        discardLink.tabIndex = changed ? 0 : -1;
        discardLink.classList.toggle('is-disabled', !changed);
    }

    function selectProfileTab(name, focus) {
        tabs.forEach(function (tab) {
            const active = tab.dataset.profileTab === name;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
            tab.tabIndex = active ? 0 : -1;
        });
        Object.keys(panels).forEach(function (key) {
            panels[key].hidden = key !== name;
        });

        const addressActive = name === 'address';
        title.textContent = addressActive ? 'Delivery address' : 'Profile details';
        description.textContent = addressActive ? 'Keep your delivery location up to date.' : 'Manage the personal details for your account.';
        activeTabInput.value = name;
        if (focus) {
            const selectedTab = tabs.find(function (tab) { return tab.dataset.profileTab === name; });
            if (selectedTab) selectedTab.focus();
        }
    }

    tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () {
            selectProfileTab(tab.dataset.profileTab, false);
        });
        tab.addEventListener('keydown', function (event) {
            if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft' && event.key !== 'Home' && event.key !== 'End') return;
            event.preventDefault();
            const nextIndex = event.key === 'Home'
                ? 0
                : event.key === 'End'
                    ? tabs.length - 1
                    : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
            selectProfileTab(tabs[nextIndex].dataset.profileTab, true);
        });
    });

    form.addEventListener('input', syncChangedState);
    form.addEventListener('change', syncChangedState);
    syncChangedState();
})();

(function () {
    const emailInput = document.getElementById('email');
    const group = document.getElementById('currentPasswordGroup');
    const passwordInput = document.getElementById('current_password');
    function syncPasswordRequirement() {
        const changed = emailInput.value.trim().toLowerCase() !== emailInput.dataset.original;
        if (!changed && window.FormValidation) {
            FormValidation.clearError(passwordInput);
        }
        group.style.display = changed || passwordInput.classList.contains('is-invalid') ? '' : 'none';
        passwordInput.required = changed;
    }
    emailInput.addEventListener('input', syncPasswordRequirement);
    syncPasswordRequirement();
})();

<?php if (isset($errors['profile_picture'])): ?>
openProfilePictureModal();
<?php endif; ?>
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
