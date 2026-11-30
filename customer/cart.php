<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';

if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

// Load the customer's saved cart (persists across logout / re-login)
syncCustomerCart();

$action = $_GET['action'] ?? '';
$id = intval($_GET['id'] ?? 0);

if (function_exists('isAdminLoggedIn') && isAdminLoggedIn() && !empty($action)) {
    header("Location: index.php");
    exit;
}

$cartError = $_SESSION['cart_error'] ?? '';
unset($_SESSION['cart_error']);

/**
 * Checks if one more unit of a product can be added to the cart.
 * Returns an error message, or '' when the item can be added.
 */
function cartAddError($productId) {
    $stmt = getDB()->prepare("SELECT name, stock_quantity FROM products WHERE id = ? AND status = 'active'");
    $stmt->execute([$productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) {
        return 'This product is no longer available.';
    }
    $stock = (int)$product['stock_quantity'];
    $inCart = (int)($_SESSION['cart'][$productId] ?? 0);
    if ($stock <= 0) {
        return '"' . $product['name'] . '" is currently out of stock.';
    }
    if ($inCart + 1 > $stock) {
        return 'Only ' . $stock . ' unit(s) of "' . $product['name'] . '" are available, and you already have ' . $inCart . ' in your cart.';
    }
    return '';
}

if ($action === 'add' && $id > 0) {
    $addError = cartAddError($id);
    if ($addError === '') {
        $_SESSION['cart'][$id] = ($_SESSION['cart'][$id] ?? 0) + 1;
        persistCart();
    }
    $totalCount = array_sum($_SESSION['cart']);

    if (isset($_GET['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => $addError === '',
            'cartCount' => $totalCount,
            'message' => $addError === '' ? 'Item added to cart!' : $addError
        ]);
        exit;
    }

    if ($addError !== '') {
        $_SESSION['cart_error'] = $addError;
    }
    $referer = $_SERVER['HTTP_REFERER'] ?? 'index.php';
    header("Location: $referer");
    exit;
}

if ($action === 'buy_now' && $id > 0) {
    $addError = cartAddError($id);
    if ($addError === '') {
        $_SESSION['cart'][$id] = ($_SESSION['cart'][$id] ?? 0) + 1;
        persistCart();
    } elseif (empty($_SESSION['cart'][$id])) {
        // Nothing of this product in the cart and it can't be added
        $_SESSION['cart_error'] = $addError;
        header("Location: cart.php");
        exit;
    }
    if (function_exists('isCustomerLoggedIn') && !isCustomerLoggedIn()) {
        $_SESSION['redirect_after_login'] = 'checkout.php';
        $_SESSION['login_prompt'] = 'Please log in or sign up to complete your checkout.';
        header("Location: login.php");
    } else {
        header("Location: checkout.php");
    }
    exit;
}

if ($action === 'reduce' && $id > 0) {
    if (isset($_SESSION['cart'][$id])) {
        $_SESSION['cart'][$id]--;
        if ($_SESSION['cart'][$id] <= 0) {
            unset($_SESSION['cart'][$id]);
        }
        persistCart();
    }
    header("Location: cart.php");
    exit;
}

if ($action === 'remove' && $id > 0) {
    unset($_SESSION['cart'][$id]);
    persistCart();
    header("Location: cart.php");
    exit;
}

$cartItems = [];
$subtotal = 0;

if (!empty($_SESSION['cart'])) {
    $db = getDB();
    $productIds = array_keys($_SESSION['cart']);
    $inClause = implode(',', array_fill(0, count($productIds), '?'));
    $stmt = $db->prepare("SELECT * FROM products WHERE id IN ($inClause)");
    $stmt->execute($productIds);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($products as $p) {
        $qty = $_SESSION['cart'][$p['id']];
        $itemSubtotal = $p['price'] * $qty;
        $subtotal += $itemSubtotal;

        $cartItems[] = [
            'id' => $p['id'],
            'name' => $p['name'],
            'price' => $p['price'],
            'stock' => $p['stock_quantity'] ?? 0,
            'quantity' => $qty,
            'subtotal' => $itemSubtotal
        ];
    }
}

if (file_exists('includes/header.php')) {
    include 'includes/header.php';
}
?>
<div class="container">

    <div class="steps" aria-label="Checkout progress">
        <span class="step current"><span class="n">1</span><span class="t">Cart</span></span>
        <span class="step-line"></span>
        <span class="step"><span class="n">2</span><span class="t">Details &amp; payment</span></span>
        <span class="step-line"></span>
        <span class="step"><span class="n">3</span><span class="t">Done</span></span>
    </div>

    <div class="page-head">
        <div>
            <h1>Your cart</h1>
            <p>Review your selected figures, then head to checkout when you're ready.</p>
        </div>
        <a href="home.php" class="btn btn-secondary"><i class="fa-solid fa-arrow-left"></i> Continue shopping</a>
    </div>

    <?php if (!empty($cartError)): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i>
            <span><?= htmlspecialchars($cartError) ?></span>
        </div>
    <?php endif; ?>

    <?php if (empty($cartItems)): ?>
        <div class="card empty-state">
            <div class="es-icon"><i class="fa-solid fa-cart-flatbed"></i></div>
            <h3>Your cart is empty</h3>
            <p>No figures here yet. Pick a series and bring a few friends home.</p>
            <a href="home.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-store"></i> Browse products</a>
        </div>
    <?php else: ?>
        <div class="two-col">

            <!-- Left: items -->
            <div class="card">
                <div class="cart-head" aria-hidden="true">
                    <span>Product</span>
                    <span style="min-width:7.5rem;text-align:center;">Quantity</span>
                    <span style="min-width:6.5rem;text-align:right;">Subtotal</span>
                    <span style="width:38px;"></span>
                </div>

                <?php foreach ($cartItems as $item): ?>
                    <div class="cart-row">
                        <div class="ci-info">
                            <div class="ci-name"><?= htmlspecialchars($item['name']) ?></div>
                            <div class="ci-meta">In stock: <?= $item['stock'] ?></div>
                        </div>

                        <div class="ci-qty">
                            <div class="stepper" role="group" aria-label="Quantity for <?= htmlspecialchars($item['name']) ?>">
                                <a href="cart.php?action=reduce&id=<?= $item['id'] ?>" aria-label="Decrease quantity">&minus;</a>
                                <span class="qty"><?= $item['quantity'] ?></span>
                                <a href="cart.php?action=add&id=<?= $item['id'] ?>" aria-label="Increase quantity">+</a>
                            </div>
                            <div class="ci-meta" style="text-align:center;">₱<?= number_format($item['price'], 2) ?> each</div>
                        </div>

                        <div class="ci-sub">₱<?= number_format($item['subtotal'], 2) ?></div>

                        <div class="ci-rm">
                            <a href="cart.php?action=remove&id=<?= $item['id'] ?>" class="icon-btn" title="Remove item" aria-label="Remove <?= htmlspecialchars($item['name']) ?>">
                                <i class="fa-solid fa-trash-can"></i>
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Right: summary -->
            <aside class="card sticky-col">
                <h3 class="panel-title"><i class="fa-solid fa-receipt"></i> Order summary</h3>

                <div class="sum-total" style="border-top:none; margin-top:0; padding-top:0;">
                    <span>Subtotal</span>
                    <span class="amt">₱<?= number_format($subtotal, 2) ?></span>
                </div>

                <p class="muted" style="font-size: .84rem; margin: .9rem 0 1.4rem;">
                    Tax, your Loyal Customer Discount (if eligible), and shipping are finalized at checkout.
                </p>

                <?php if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()): ?>
                    <button disabled class="btn btn-secondary btn-block btn-lg" title="Checkout disabled in Admin mode">
                        <i class="fa-solid fa-ban"></i> Checkout disabled for admin
                    </button>
                <?php else: ?>
                    <a href="checkout.php" class="btn btn-primary btn-block btn-lg">
                        <i class="fa-solid fa-circle-check"></i> Proceed to checkout
                    </a>
                    <?php if (function_exists('isCustomerLoggedIn') && !isCustomerLoggedIn()): ?>
                        <div class="alert alert-info" style="margin: 1rem 0 0; font-size: .82rem;">
                            <i class="fa-solid fa-circle-info"></i>
                            <span>You'll be asked to log in or sign up at checkout to secure your order.</span>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </aside>

        </div>
    <?php endif; ?>
</div>

<?php 
if (file_exists('includes/footer.php')) {
    include 'includes/footer.php';
}
?>
