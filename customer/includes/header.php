<?php
require_once __DIR__ . '/../../config/db.php';

// Make sure a logged-in customer's saved cart is loaded so the badge is accurate
syncCustomerCart();

$cartCount = 0;
if (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $qty) {
        $cartCount += $qty;
    }
}

// Kunin ang pangalan ng kasalukuyang PHP file para sa active state
$current_page = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Project Smiski</title>
    <script>
        /* Apply the saved theme before first paint to avoid a light flash in Glow Mode */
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
</head>
<body>

<header class="site-nav">
    <div class="site-nav-inner">
        <a href="home.php" class="brand">
            <img src="../assets/ecommerce-logo.png" alt="Project Smiski logo">
            <span class="brand-word">Project Smiski</span>
        </a>

        <nav class="nav-links" aria-label="Main">
            <a href="home.php" class="nav-link <?= ($current_page == 'home.php') ? 'active' : '' ?>"><i class="fa-solid fa-house"></i> Home</a>
            <a href="index.php" class="nav-link <?= ($current_page == 'index.php') ? 'active' : '' ?>"><i class="fa-solid fa-store"></i> Products</a>
            <a href="about.php" class="nav-link <?= ($current_page == 'about.php') ? 'active' : '' ?>"><i class="fa-solid fa-circle-info"></i> About Us</a>
            <a href="orders.php" class="nav-link <?= ($current_page == 'orders.php') ? 'active' : '' ?>"><i class="fa-solid fa-receipt"></i> Track Orders</a>
            <a href="messages.php" class="nav-link <?= ($current_page == 'messages.php') ? 'active' : '' ?>"><i class="fa-solid fa-comments"></i> My Messages</a>
            <?php if (isAdminLoggedIn()): ?>
                <button type="button" class="nav-link" disabled title="Contact form disabled for Admin Mode"><i class="fa-solid fa-envelope"></i> Contact Us</button>
            <?php else: ?>
                <button type="button" class="nav-link" onclick="openContactPane()"><i class="fa-solid fa-envelope"></i> Contact Us</button>
            <?php endif; ?>
        </nav>

        <div class="nav-spacer"></div>

        <form method="GET" action="index.php" class="nav-search" role="search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" name="search" placeholder="Search figures" aria-label="Search products">
        </form>

        <div class="nav-actions">
            <button type="button" class="lamp-toggle" id="lampToggle" aria-pressed="false" title="Switch between day and Glow Mode">
                <span class="lamp-label-off">Lights on</span><span class="lamp-label-on">Lights off</span>
                <span class="lamp-track"><span class="lamp-knob"></span></span>
            </button>

            <?php if (isAdminLoggedIn()): ?>
                <a href="#" class="cart-btn-link is-off" title="Cart disabled for Admin Mode" tabindex="-1" aria-disabled="true">
                    <i class="fa-solid fa-cart-shopping"></i>
                    <span>Cart</span>
                    <span class="cart-badge">0</span>
                </a>
            <?php else: ?>
                <a href="cart.php" class="cart-btn-link <?= ($current_page == 'cart.php') ? 'active' : '' ?>">
                    <i class="fa-solid fa-cart-shopping"></i>
                    <span>Cart</span>
                    <span class="cart-badge"><?= $cartCount ?></span>
                </a>
            <?php endif; ?>

            <?php if (isset($_SESSION['user_id'])): ?>
                <span class="user-chip">
                    <i class="fa-solid <?= isAdminLoggedIn() ? 'fa-user-shield' : 'fa-user' ?>"></i>
                    <span><?= htmlspecialchars($_SESSION['user_name']) ?></span>
                </span>
                <?php if (isAdminLoggedIn()): ?>
                    <a href="../admin/index.php" class="btn btn-warning btn-sm"><i class="fa-solid fa-gauge"></i> Admin Dashboard</a>
                <?php endif; ?>
                <a href="logout.php" class="btn btn-secondary btn-sm nav-auth" onclick="return openLogoutConfirm(event)"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
            <?php else: ?>
                <a href="login.php" class="btn btn-ghost btn-sm nav-auth <?= ($current_page == 'login.php') ? 'active' : '' ?>">Log In</a>
                <a href="register.php" class="btn btn-dark btn-sm nav-auth <?= ($current_page == 'register.php') ? 'active' : '' ?>">Sign Up</a>
            <?php endif; ?>

            <button type="button" class="nav-burger" id="navBurger" aria-label="Open menu" aria-controls="navDrawer" aria-expanded="false"><i class="fa-solid fa-bars"></i></button>
        </div>
    </div>
</header>

<!-- Mobile drawer -->
<div class="nav-scrim" id="navScrim"></div>
<aside class="nav-drawer" id="navDrawer" aria-label="Menu">
    <div class="drawer-head">
        <span class="brand"><img src="../assets/ecommerce-logo.png" alt=""> <span class="brand-word">Menu</span></span>
        <button type="button" class="nav-burger" id="navClose" aria-label="Close menu" style="display:inline-flex;"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <form method="GET" action="index.php" class="drawer-search" role="search">
        <i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" name="search" placeholder="Search figures" aria-label="Search products">
    </form>
    <a href="home.php" class="nav-link <?= ($current_page == 'home.php') ? 'active' : '' ?>"><i class="fa-solid fa-house"></i> Home</a>
    <a href="index.php" class="nav-link <?= ($current_page == 'index.php') ? 'active' : '' ?>"><i class="fa-solid fa-store"></i> Products</a>
    <a href="about.php" class="nav-link <?= ($current_page == 'about.php') ? 'active' : '' ?>"><i class="fa-solid fa-circle-info"></i> About Us</a>
    <a href="orders.php" class="nav-link <?= ($current_page == 'orders.php') ? 'active' : '' ?>"><i class="fa-solid fa-receipt"></i> Track Orders</a>
    <a href="messages.php" class="nav-link <?= ($current_page == 'messages.php') ? 'active' : '' ?>"><i class="fa-solid fa-comments"></i> My Messages</a>
    <?php if (isAdminLoggedIn()): ?>
        <button type="button" class="nav-link" disabled><i class="fa-solid fa-envelope"></i> Contact Us</button>
    <?php else: ?>
        <button type="button" class="nav-link" onclick="closeNavDrawer(); openContactPane();"><i class="fa-solid fa-envelope"></i> Contact Us</button>
    <?php endif; ?>

    <div class="drawer-foot">
        <?php if (isset($_SESSION['user_id'])): ?>
            <span class="user-chip" style="max-width:none;"><i class="fa-solid <?= isAdminLoggedIn() ? 'fa-user-shield' : 'fa-user' ?>"></i> <span><?= htmlspecialchars($_SESSION['user_name']) ?></span></span>
            <a href="logout.php" class="btn btn-secondary btn-block" onclick="closeNavDrawer(); return openLogoutConfirm(event)"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
        <?php else: ?>
            <a href="login.php" class="btn btn-secondary btn-block">Log In</a>
            <a href="register.php" class="btn btn-primary btn-block">Sign Up</a>
        <?php endif; ?>
    </div>
</aside>

<?php if (isset($_SESSION['user_id'])): ?>
<!-- Logout Confirmation Dialog -->
<div class="modal-overlay" id="logoutConfirmModal" role="dialog" aria-modal="true" aria-labelledby="logoutConfirmTitle" onclick="if (event.target === this) closeLogoutConfirm()">
    <div class="modal-card" style="max-width: 400px; text-align: center;">
        <div class="es-icon" style="width:60px;height:60px;margin:0 auto 1rem;border-radius:50%;display:grid;place-items:center;background:var(--surface-tint);color:var(--glow-deep);font-size:1.4rem;border:1px solid var(--line);">
            <i class="fa-solid fa-right-from-bracket"></i>
        </div>
        <h3 id="logoutConfirmTitle" style="margin-bottom: 1.4rem;">Are you sure you want to log out?</h3>
        <form method="POST" action="logout.php" style="display: flex; gap: 0.75rem;">
            <input type="hidden" name="confirm_logout" value="1">
            <button type="button" class="btn btn-secondary" style="flex: 1;" onclick="closeLogoutConfirm()">Cancel</button>
            <button type="submit" class="btn btn-primary" style="flex: 1;">Confirm</button>
        </form>
    </div>
</div>
<?php endif; ?>

<div id="cartToast" role="status" aria-live="polite">
    <div id="cartToastIcon">
        <i class="fa-solid fa-check"></i>
    </div>
    <div>
        <div id="cartToastTitle" style="font-weight: 700;">Added to Cart!</div>
        <div id="cartToastSub" style="font-size: 0.8rem; opacity: .8;">Item successfully added to your shopping cart</div>
    </div>
</div>

<script>
function addToCart(productId, productName) {
    fetch('cart.php?action=add&id=' + productId + '&ajax=1')
        .then(res => res.json())
        .then(data => {
            const badges = document.querySelectorAll('.cart-badge');
            if (typeof data.cartCount !== 'undefined') {
                badges.forEach(b => b.textContent = data.cartCount);
            }
            if (data.success) {
                showToast(productName);
            } else {
                showToast(productName, data.message || 'Unable to add this item to your cart.');
            }
        })
        .catch(err => {
            console.error('Add to cart error:', err);
            showToast(productName, 'Something went wrong. Please try again.');
        });
}

function showToast(productName, errorMessage) {
    const toast = document.getElementById('cartToast');
    const title = document.getElementById('cartToastTitle');
    const sub = document.getElementById('cartToastSub');
    const icon = document.getElementById('cartToastIcon');
    if (toast && title) {
        if (errorMessage) {
            title.textContent = 'Could not add to cart';
            if (sub) sub.textContent = errorMessage;
            if (icon) { icon.style.background = 'var(--danger)'; icon.style.color = '#fff'; icon.innerHTML = '<i class="fa-solid fa-xmark"></i>'; }
        } else {
            title.textContent = productName ? '"' + productName + '" added to cart!' : 'Item added to cart!';
            if (sub) sub.textContent = 'Shopping cart updated successfully';
            if (icon) { icon.style.background = 'var(--success)'; icon.style.color = '#14210F'; icon.innerHTML = '<i class="fa-solid fa-check"></i>'; }
        }

        toast.style.transform = 'translateY(0)';
        toast.style.opacity = '1';

        clearTimeout(window.cartToastTimer);
        window.cartToastTimer = setTimeout(() => {
            toast.style.transform = 'translateY(110px)';
            toast.style.opacity = '0';
        }, 3000);
    }
}

function openLogoutConfirm(e) {
    const modal = document.getElementById('logoutConfirmModal');
    if (!modal) return true; // fall back to the logout confirmation page
    if (e) e.preventDefault();
    modal.classList.add('active');
    return false;
}

function closeLogoutConfirm() {
    const modal = document.getElementById('logoutConfirmModal');
    if (modal) modal.classList.remove('active');
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeLogoutConfirm(); closeNavDrawer(); }
});

/* ---- Mobile drawer (presentation only) ---- */
function openNavDrawer() {
    document.body.classList.add('nav-open');
    const b = document.getElementById('navBurger'); if (b) b.setAttribute('aria-expanded', 'true');
}
function closeNavDrawer() {
    document.body.classList.remove('nav-open');
    const b = document.getElementById('navBurger'); if (b) b.setAttribute('aria-expanded', 'false');
}
(function () {
    const burger = document.getElementById('navBurger');
    const close = document.getElementById('navClose');
    const scrim = document.getElementById('navScrim');
    if (burger) burger.addEventListener('click', openNavDrawer);
    if (close) close.addEventListener('click', closeNavDrawer);
    if (scrim) scrim.addEventListener('click', closeNavDrawer);
})();

/* ---- Lights Off / Glow Mode (presentation only) ---- */
(function () {
    const btn = document.getElementById('lampToggle');
    if (!btn) return;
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
