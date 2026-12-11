<?php
require_once __DIR__ . '/../../config/db.php';
$pageTitle = $pageTitle ?? 'Project Smiski';
if (in_array($pageShell ?? '', ['standalone', 'policy'], true)) {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <script>
        (function () {
            try {
                if (localStorage.getItem('smiski-theme') === 'glow') {
                    document.documentElement.setAttribute('data-theme', 'glow');
                }
            } catch (e) {}
        })();
    </script>
    <script src="../assets/js/aqua-motion.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/aqua-motion.js') ?>" defer></script>
<?php
    return;
}
require_once __DIR__ . '/../../config/smis.php';

enforceActiveCustomerAccount();
syncCustomerCart();

$smisWidgetEnabled = false;
try {
    $smisWidgetEnabled = smisAvailableHere();
} catch (Throwable $e) {
    logAppError('SMIS availability check failed', $e);
}

$cartCount = 0;
if (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $qty) {
        $cartCount += $qty;
    }
}

$current_page = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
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
    <link rel="stylesheet" href="../assets/css/smiski.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/smiski.css') ?>">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <?php if ($smisWidgetEnabled): ?>
    <link rel="stylesheet" href="../assets/css/smis-chat.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/smis-chat.css') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/aqua-motion.css') ?>">
    <script src="../assets/js/aqua-motion.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/aqua-motion.js') ?>" defer></script>
</head>
<body<?= $current_page === 'product.php' ? ' class="product-detail-page"' : '' ?>>

<?php
$isAdminView = isAdminLoggedIn();
$isSignedIn = isset($_SESSION['user_id']);
$navAttrs = function (string $class, array $pages) use ($current_page) {
    $on = in_array($current_page, $pages, true);
    return 'class="' . $class . ($on ? ' active' : '') . '"' . ($on ? ' aria-current="page"' : '');
};
$accountPages = ['profile.php', 'change_password.php', 'saved.php', 'orders.php', 'reviews.php', 'messages.php'];
$accountActive = in_array($current_page, $accountPages, true);
$navProfilePicture = null;
$navUnreadReplies = ($isSignedIn && !$isAdminView && isCustomerLoggedIn()) ? count(customerUnreadReplyIds((int)$_SESSION['user_id'])) : 0;
$navUnreadLabel = $navUnreadReplies === 1 ? '1 new reply in My Messages' : $navUnreadReplies . ' new replies in My Messages';
if ($isSignedIn && !$isAdminView) {
    try {
        $navProfileStmt = getDB()->prepare("SELECT profile_picture FROM users WHERE id = ? AND role = 'customer'");
        $navProfileStmt->execute([(int)$_SESSION['user_id']]);
        $navProfilePath = (string)$navProfileStmt->fetchColumn();
        if ($navProfilePath !== '' && strpos($navProfilePath, 'assets/uploads/profile-pictures/') === 0 && strpos($navProfilePath, '..') === false) {
            $navProfileAbsolute = __DIR__ . '/../../' . $navProfilePath;
            if (is_file($navProfileAbsolute)) {
                $navProfilePicture = '../' . $navProfilePath;
            }
        }
    } catch (Exception $e) {
        logAppError('Loading navigation profile picture failed', $e);
    }
}
?>
<header class="site-nav<?= $isAdminView ? ' is-admin' : '' ?>">
    <div class="site-nav-inner">
        <a href="home.php" class="brand" aria-label="Project Smiski home">
            <img src="../assets/ecommerce-logo.png" alt="">
            <span class="brand-word">Project Smiski</span>
        </a>

        <nav class="nav-links" aria-label="Main">
            <a href="home.php" <?= $navAttrs('nav-link', ['home.php']) ?>><i class="fa-solid fa-house" aria-hidden="true"></i> Home</a>
            <a href="index.php" <?= $navAttrs('nav-link', ['index.php']) ?>><i class="fa-solid fa-store" aria-hidden="true"></i> Products</a>
            <a href="about.php" <?= $navAttrs('nav-link', ['about.php']) ?>><i class="fa-solid fa-circle-info" aria-hidden="true"></i> About Us</a>
            <?php if ($isAdminView): ?>
                <button type="button" class="nav-link" disabled title="Contact form disabled for Admin Mode"><i class="fa-solid fa-envelope" aria-hidden="true"></i> Contact Us</button>
            <?php else: ?>
                <button type="button" class="nav-link" onclick="openContactPane()"><i class="fa-solid fa-envelope" aria-hidden="true"></i> Contact Us</button>
            <?php endif; ?>
        </nav>

        <div class="nav-spacer"></div>

        <div class="nav-actions">
            <button type="button" class="theme-toggle" data-theme-toggle aria-pressed="false" aria-label="Switch to Dark Mode" title="Switch to Dark Mode">
                <i class="theme-toggle-icon fa-solid fa-sun" aria-hidden="true"></i>
            </button>

            <?php if ($isAdminView): ?>
                <a href="#" class="cart-btn-link is-off" title="Cart disabled for Admin Mode" tabindex="-1" aria-disabled="true">
                    <i class="fa-solid fa-cart-shopping" aria-hidden="true"></i>
                    <span class="cart-label">Cart</span>
                    <span class="cart-badge">0</span>
                </a>
            <?php else: ?>
                <a href="cart.php" <?= $navAttrs('cart-btn-link', ['cart.php']) ?> title="Cart">
                    <i class="fa-solid fa-cart-shopping" aria-hidden="true"></i>
                    <span class="cart-label">Cart</span>
                    <span class="cart-badge"><?= $cartCount ?></span>
                </a>
            <?php endif; ?>

            <div class="nav-account-wrap">
                <button type="button" class="nav-account<?= $accountActive ? ' active' : '' ?>" id="navAccountToggle" aria-haspopup="true" aria-expanded="false" aria-controls="navAccountMenu">
                    <?php if ($navProfilePicture): ?>
                        <img src="<?= htmlspecialchars($navProfilePicture) ?>" alt="" class="nav-account-avatar" aria-hidden="true">
                    <?php else: ?>
                        <i class="fa-solid <?= $isAdminView ? 'fa-user-shield' : 'fa-user' ?> nav-account-icon" aria-hidden="true"></i>
                    <?php endif; ?>
                    <span class="nav-account-label">My Profile</span>
                    <i class="fa-solid fa-chevron-down nav-account-caret" aria-hidden="true"></i>
                    <?php if ($navUnreadReplies): ?><?= newItemDot($navUnreadLabel) ?><?php endif; ?>
                </button>
                <div class="nav-account-menu" id="navAccountMenu" hidden>
                    <div class="nav-account-head">
                        <?php if ($isSignedIn): ?>
                            <strong><?= htmlspecialchars($_SESSION['user_name']) ?></strong>
                            <span><?= $isAdminView ? 'Admin Mode' : 'Customer account' ?></span>
                        <?php else: ?>
                            <strong>Welcome!</strong>
                            <span>Log in to track orders and view messages.</span>
                        <?php endif; ?>
                    </div>
                    <nav class="nav-account-list" aria-label="My Profile">
                        <?php if ($isAdminView): ?>
                            <a href="../admin/index.php" class="nav-account-item"><i class="fa-solid fa-gauge" aria-hidden="true"></i> Admin Dashboard</a>
                        <?php elseif ($isSignedIn): ?>
                            <a href="profile.php" <?= $navAttrs('nav-account-item', ['profile.php', 'change_password.php']) ?>><i class="fa-solid fa-user-gear" aria-hidden="true"></i> Profile Settings</a>
                        <?php endif; ?>
                        <?php if (!$isAdminView): ?>
                            <a href="saved.php" <?= $navAttrs('nav-account-item', ['saved.php']) ?>><i class="fa-solid fa-heart" aria-hidden="true"></i> Saved List</a>
                        <?php endif; ?>
                        <a href="orders.php" <?= $navAttrs('nav-account-item', ['orders.php']) ?>><i class="fa-solid fa-receipt" aria-hidden="true"></i> Track Orders</a>
                        <?php if (isCustomerLoggedIn() && !$isAdminView): ?>
                            <a href="reviews.php" <?= $navAttrs('nav-account-item', ['reviews.php']) ?>><i class="fa-solid fa-star" aria-hidden="true"></i> My Reviews</a>
                        <?php endif; ?>
                        <a href="messages.php" <?= $navAttrs('nav-account-item', ['messages.php']) ?>><i class="fa-solid fa-comments" aria-hidden="true"></i> My Messages<?php if ($navUnreadReplies): ?> <?= newItemDot($navUnreadLabel) ?><?php endif; ?></a>
                        <?php if ($isSignedIn): ?>
                            <span class="nav-account-sep" aria-hidden="true"></span>
                            <a href="logout.php" class="nav-account-item" onclick="closeNavAccount(false); return openLogoutConfirm(event)"><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i> Logout</a>
                        <?php else: ?>
                            <span class="nav-account-sep" aria-hidden="true"></span>
                            <a href="login.php" <?= $navAttrs('nav-account-item', ['login.php']) ?>><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i> Log In</a>
                            <a href="register.php" <?= $navAttrs('nav-account-item', ['register.php']) ?>><i class="fa-solid fa-user-plus" aria-hidden="true"></i> Sign Up</a>
                        <?php endif; ?>
                    </nav>
                </div>
            </div>

            <?php if ($isSignedIn): ?>
                <?php if ($isAdminView): ?>
                    <a href="../admin/index.php" class="btn btn-warning btn-sm nav-admin" aria-label="Admin Dashboard" title="Admin Dashboard"><i class="fa-solid fa-gauge" aria-hidden="true"></i> <span class="btn-label">Admin Dashboard</span></a>
                <?php endif; ?>
            <?php else: ?>
                <a href="login.php" <?= $navAttrs('btn btn-ghost btn-sm nav-auth nav-login', ['login.php']) ?>>Log In</a>
                <a href="register.php" <?= $navAttrs('btn btn-dark btn-sm nav-auth nav-signup', ['register.php']) ?>>Sign Up</a>
            <?php endif; ?>

            <button type="button" class="nav-burger" id="navBurger" aria-label="Open menu" aria-controls="navDrawer" aria-expanded="false"><i class="fa-solid fa-bars" aria-hidden="true"></i><?php if ($navUnreadReplies): ?><?= newItemDot($navUnreadLabel) ?><?php endif; ?></button>
        </div>
    </div>
</header>

<div class="nav-scrim" id="navScrim"></div>
<aside class="nav-drawer" id="navDrawer" role="dialog" aria-modal="true" aria-label="Menu">
    <div class="drawer-head">
        <span class="brand"><img src="../assets/ecommerce-logo.png" alt=""> <span class="brand-word">Menu</span></span>
        <button type="button" class="nav-burger aqua-close-orb" id="navClose" aria-label="Close menu" style="display:inline-flex;"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
    </div>
    <nav class="drawer-links" aria-label="Menu links">
        <a href="home.php" <?= $navAttrs('nav-link', ['home.php']) ?>>Home</a>
        <a href="index.php" <?= $navAttrs('nav-link', ['index.php']) ?>>Products</a>
        <a href="about.php" <?= $navAttrs('nav-link', ['about.php']) ?>>About Us</a>
        <?php if ($isAdminView): ?>
            <a href="../admin/index.php" class="nav-link"><i class="fa-solid fa-gauge" aria-hidden="true"></i> Admin Dashboard</a>
            <button type="button" class="nav-link" disabled>Contact Us</button>
        <?php else: ?>
            <button type="button" class="nav-link" onclick="closeNavDrawer(); openContactPane();">Contact Us</button>
        <?php endif; ?>
        <?php if (!$isAdminView): ?>
            <a href="saved.php" <?= $navAttrs('nav-link drawer-extra', ['saved.php']) ?>><i class="fa-solid fa-heart" aria-hidden="true"></i> Saved List</a>
        <?php endif; ?>
        <a href="orders.php" <?= $navAttrs('nav-link drawer-extra', ['orders.php']) ?>><i class="fa-solid fa-receipt" aria-hidden="true"></i> Track Orders</a>
        <a href="messages.php" <?= $navAttrs('nav-link drawer-extra', ['messages.php']) ?>><i class="fa-solid fa-comments" aria-hidden="true"></i> My Messages<?php if ($navUnreadReplies): ?> <?= newItemDot($navUnreadLabel) ?><?php endif; ?></a>
    </nav>

    <div class="drawer-theme">
        <button type="button" class="theme-toggle" data-theme-toggle aria-pressed="false" aria-label="Switch to Dark Mode" title="Switch to Dark Mode">
            <i class="theme-toggle-icon fa-solid fa-sun" aria-hidden="true"></i>
        </button>
    </div>

    <div class="drawer-foot">
        <?php if ($isSignedIn): ?>
            <a href="logout.php" class="btn btn-secondary btn-block" onclick="closeNavDrawer(); return openLogoutConfirm(event)"><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i> Logout</a>
        <?php else: ?>
            <a href="login.php" class="btn btn-secondary btn-block">Log In</a>
            <a href="register.php" class="btn btn-primary btn-block">Sign Up</a>
        <?php endif; ?>
    </div>
</aside>

<?php
$globalFlashSuccess = getFlash('success');
$globalFlashError = getFlash('error');
if ($globalFlashSuccess !== '' || $globalFlashError !== ''):
?>
<div class="container" style="padding-top: 1.25rem;">
    <?= alertBox('success', $globalFlashSuccess) ?>
    <?= alertBox('error', $globalFlashError) ?>
</div>
<?php endif; ?>

<?php if (isset($_SESSION['user_id'])): ?>
<div class="modal-overlay" id="logoutConfirmModal" role="dialog" aria-modal="true" aria-labelledby="logoutConfirmTitle" onclick="if (event.target === this) closeLogoutConfirm()">
    <div class="modal-card" style="max-width: 400px; text-align: center;">
        <div class="es-icon" style="width:60px;height:60px;margin:0 auto 1rem;border-radius:50%;display:grid;place-items:center;background:var(--surface-tint);color:var(--glow-deep);font-size:1.4rem;border:1px solid var(--line);">
            <i class="fa-solid fa-right-from-bracket"></i>
        </div>
        <h3 id="logoutConfirmTitle" style="margin-bottom: 1.4rem;">Are you sure you want to log out?</h3>
        <form method="POST" action="logout.php" style="display: flex; gap: 0.75rem;">
            <?= csrfField() ?>
            <input type="hidden" name="confirm_logout" value="1">
            <button type="button" class="btn btn-secondary" style="flex: 1;" onclick="closeLogoutConfirm()">Cancel</button>
            <button type="submit" class="btn btn-primary" style="flex: 1;">Confirm</button>
        </form>
    </div>
</div>
<?php else: ?>
<div class="modal-overlay" id="savePromptModal" role="dialog" aria-modal="true" aria-labelledby="savePromptTitle" aria-describedby="savePromptText" onclick="if (event.target === this) closeSavePrompt()">
    <div class="modal-card save-prompt">
        <button type="button" class="save-prompt-close aqua-close-orb" onclick="closeSavePrompt()" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        <div class="es-icon save-prompt-icon"><i class="fa-solid fa-heart" aria-hidden="true"></i></div>
        <h3 id="savePromptTitle">Log in to save products</h3>
        <p id="savePromptText">Log in to save <strong id="savePromptProduct">this product</strong> to your list. We'll add it for you as soon as you're signed in.</p>
        <div class="save-prompt-actions">
            <a href="login.php" class="btn btn-primary btn-block">Log In</a>
            <a href="register.php" class="btn btn-secondary btn-block">Create an account</a>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="modal-overlay" id="appConfirmModal" role="alertdialog" aria-modal="true" aria-labelledby="appConfirmTitle" aria-describedby="appConfirmMessage">
    <div class="modal-card app-confirm-card">
        <div class="app-confirm-icon"><i class="fa-solid fa-circle-question" aria-hidden="true"></i></div>
        <h3 id="appConfirmTitle">Please confirm</h3>
        <p id="appConfirmMessage" class="muted"></p>
        <div class="app-confirm-actions">
            <button type="button" class="btn btn-secondary" id="appConfirmCancel">Cancel</button>
            <button type="button" class="btn btn-primary" id="appConfirmAccept">Continue</button>
        </div>
    </div>
</div>

<div id="cartToast" role="status" aria-live="polite" aria-hidden="true">
    <div id="cartToastIcon" aria-hidden="true">
        <i class="fa-solid fa-check"></i>
    </div>
    <div class="cart-toast-copy">
        <div id="cartToastTitle">Item added to cart!</div>
        <div id="cartToastSub">Shopping cart updated successfully</div>
    </div>
    <a id="cartToastAction" href="cart.php" tabindex="-1"><span>View cart</span></a>
</div>

<script src="../assets/js/form-validation.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/form-validation.js') ?>"></script>
<script src="../assets/js/confirm-dialog.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/confirm-dialog.js') ?>"></script>
<script src="../assets/js/saved-list.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/saved-list.js') ?>"></script>
<script src="../assets/js/undo-pill.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/undo-pill.js') ?>"></script>
<script src="../assets/js/theme-toggle.js"></script>
<script>
window.CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;

function addToCart(productId, productName, button) {
    const id = parseInt(productId, 10);
    if (!id || id < 1) {
        showToast(productName, 'This operation cannot be completed. Please check your input.');
        return;
    }
    const cartPageAdd = button && button.dataset.cartPageAdd === 'true';
    if (button) {
        if (button.disabled || button.getAttribute('aria-busy') === 'true') return;
        const icon = button.querySelector('i');
        if (icon && !button.dataset.defaultIconClass) button.dataset.defaultIconClass = icon.className;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
    }
    fetch('cart.php?action=add&id=' + id + '&ajax=1' + (cartPageAdd ? '&cart_page=1' : '') + '&csrf_token=' + encodeURIComponent(window.CSRF_TOKEN), {
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        credentials: 'same-origin'
    })
        .then(res => res.json().catch(() => ({ success: false, message: 'Something went wrong. Please try again later.' })))
        .then(data => {
            const badges = document.querySelectorAll('.cart-badge');
            if (typeof data.cartCount !== 'undefined') {
                badges.forEach(b => b.textContent = data.cartCount);
            }
            if (data.success) {
                if (button) {
                    button.classList.add('is-success');
                    const icon = button.querySelector('i');
                    if (icon) {
                        icon.className = 'fa-solid fa-check';
                    }
                    clearTimeout(button.cartStateTimer);
                    button.cartStateTimer = setTimeout(() => {
                        button.classList.remove('is-success');
                        if (icon) icon.className = button.dataset.defaultIconClass || 'fa-solid fa-cart-plus';
                        button.removeAttribute('aria-busy');
                        button.disabled = false;
                    }, 1000);
                }
                showToast(productName);
                if (cartPageAdd) {
                    window.setTimeout(() => window.location.reload(), 800);
                }
            } else {
                resetCartButton(button);
                showToast(productName, data.message || 'Unable to add this item to your cart.');
            }
        })
        .catch(err => {
            console.error('Add to cart error:', err);
            resetCartButton(button);
            showToast(productName, 'Something went wrong. Please check your connection and try again.');
        });
}

function resetCartButton(button) {
    if (!button) return;
    button.classList.remove('is-success');
    const icon = button.querySelector('i');
    if (icon) icon.className = button.dataset.defaultIconClass || 'fa-solid fa-cart-plus';
    button.removeAttribute('aria-busy');
    button.disabled = false;
}

function showToast(productName, errorMessage) {
    const toast = document.getElementById('cartToast');
    const title = document.getElementById('cartToastTitle');
    const sub = document.getElementById('cartToastSub');
    const icon = document.getElementById('cartToastIcon');
    const action = document.getElementById('cartToastAction');
    if (toast && title) {
        if (errorMessage) {
            title.textContent = 'Could not add to cart';
            if (sub) sub.textContent = errorMessage;
            if (icon) icon.innerHTML = '<i class="fa-solid fa-xmark"></i>';
        } else {
            title.textContent = productName ? '"' + productName + '" added to cart!' : 'Item added to cart!';
            if (sub) sub.textContent = 'Shopping cart updated successfully';
            if (icon) icon.innerHTML = '<i class="fa-solid fa-check"></i>';
        }

        toast.classList.toggle('is-error', Boolean(errorMessage));
        toast.classList.toggle('has-action', !errorMessage);
        toast.classList.add('is-visible');
        toast.setAttribute('aria-hidden', 'false');
        if (action) action.tabIndex = errorMessage ? -1 : 0;

        clearTimeout(window.cartToastTimer);
        window.cartToastTimer = setTimeout(() => {
            toast.classList.remove('is-visible', 'has-action');
            toast.setAttribute('aria-hidden', 'true');
            if (action) action.tabIndex = -1;
        }, 3000);
    }
}

function openLogoutConfirm(e) {
    const modal = document.getElementById('logoutConfirmModal');
    if (!modal) return true;
    if (e) e.preventDefault();
    modal.classList.add('active');
    return false;
}

function closeLogoutConfirm() {
    const modal = document.getElementById('logoutConfirmModal');
    if (modal) modal.classList.remove('active');
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeLogoutConfirm(); closeNavDrawer(); closeNavAccount(true); }
});

let navReturnFocus = null;
function navDrawerFocusables() {
    const d = document.getElementById('navDrawer');
    if (!d) return [];
    return Array.from(d.querySelectorAll('a[href], button:not([disabled]), input')).filter(function (el) { return el.offsetParent !== null; });
}
function openNavDrawer() {
    closeNavAccount(false);
    navReturnFocus = document.activeElement;
    document.body.classList.add('nav-open');
    const b = document.getElementById('navBurger'); if (b) b.setAttribute('aria-expanded', 'true');
    const c = document.getElementById('navClose'); if (c) setTimeout(function () { c.focus(); }, 60);
}
function closeNavDrawer() {
    if (!document.body.classList.contains('nav-open')) return;
    document.body.classList.remove('nav-open');
    const b = document.getElementById('navBurger'); if (b) b.setAttribute('aria-expanded', 'false');
    if (navReturnFocus && navReturnFocus.offsetParent !== null) navReturnFocus.focus();
    navReturnFocus = null;
}
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Tab' || !document.body.classList.contains('nav-open')) return;
    const items = navDrawerFocusables();
    if (!items.length) return;
    const first = items[0], last = items[items.length - 1];
    if (!document.getElementById('navDrawer').contains(document.activeElement)) { e.preventDefault(); first.focus(); }
    else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
});

function navAccountItems() {
    const menu = document.getElementById('navAccountMenu');
    return menu ? Array.from(menu.querySelectorAll('a[href]')) : [];
}
function openNavAccount(focusFirst) {
    const menu = document.getElementById('navAccountMenu');
    const toggle = document.getElementById('navAccountToggle');
    if (!menu || !toggle) return;
    menu.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    if (focusFirst) { const items = navAccountItems(); if (items.length) items[0].focus(); }
}
function closeNavAccount(restoreFocus) {
    const menu = document.getElementById('navAccountMenu');
    const toggle = document.getElementById('navAccountToggle');
    if (!menu || !toggle || menu.hidden) return;
    menu.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    if (restoreFocus) toggle.focus();
}

(function () {
    const burger = document.getElementById('navBurger');
    const close = document.getElementById('navClose');
    const scrim = document.getElementById('navScrim');
    if (burger) burger.addEventListener('click', openNavDrawer);
    if (close) close.addEventListener('click', closeNavDrawer);
    if (scrim) scrim.addEventListener('click', closeNavDrawer);

    const toggle = document.getElementById('navAccountToggle');
    const menu = document.getElementById('navAccountMenu');
    const wrap = toggle ? toggle.closest('.nav-account-wrap') : null;
    if (toggle && menu && wrap) {
        toggle.addEventListener('click', function (e) {
            if (menu.hidden) { openNavAccount(e.detail === 0); } else { closeNavAccount(false); }
        });
        toggle.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                openNavAccount(false);
                const items = navAccountItems();
                if (items.length) (e.key === 'ArrowDown' ? items[0] : items[items.length - 1]).focus();
            }
        });
        menu.addEventListener('keydown', function (e) {
            const items = navAccountItems();
            const i = items.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
            else if (e.key === 'Home') { e.preventDefault(); items[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); items[items.length - 1].focus(); }
        });
        wrap.addEventListener('focusout', function (e) {
            if (e.relatedTarget && !wrap.contains(e.relatedTarget)) closeNavAccount(false);
        });
        document.addEventListener('click', function (e) {
            if (!menu.hidden && !wrap.contains(e.target)) closeNavAccount(false);
        });
    }

    if (window.matchMedia) {
        const wide = window.matchMedia('(min-width: 1120px)');
        const onWide = function () { if (wide.matches) closeNavDrawer(); };
        if (wide.addEventListener) { wide.addEventListener('change', onWide); }
        else if (wide.addListener) { wide.addListener(onWide); }
    }
})();

</script>
