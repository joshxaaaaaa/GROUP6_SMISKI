<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

syncCustomerCart();

$allowedActions = ['add', 'buy_now', 'reduce', 'remove'];
$rawAction = $_GET['action'] ?? '';
$action = is_string($rawAction) ? $rawAction : '';
$rawId = $_GET['id'] ?? '';
$id = (is_string($rawId) && ctype_digit($rawId)) ? (int)$rawId : 0;
$isAjax = isAjaxRequest();

if ($action !== '') {
    if (!in_array($action, $allowedActions, true) || $id < 1) {
        abortRequest(400, MSG_INVALID_OPERATION, 'cart.php');
    }
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' Shopping is disabled in Admin mode.', 'index.php');
    }
    requireCsrfFromQuery('cart.php');
}

foreach ($_SESSION['cart'] as $cartKey => $cartQty) {
    if (!is_int($cartKey) && !ctype_digit((string)$cartKey) || (int)$cartQty < 1) {
        unset($_SESSION['cart'][$cartKey]);
    } else {
        $_SESSION['cart'][$cartKey] = (int)$cartQty;
    }
}

$cartError = $_SESSION['cart_error'] ?? '';
unset($_SESSION['cart_error']);

function cartAddCheck($productId) {
    $stmt = getDB()->prepare("SELECT name, stock_quantity FROM products WHERE id = ? AND status = 'active'");
    $stmt->execute([$productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) {
        return [404, 'Sorry, this product could not be found or is no longer available.'];
    }
    $stock = (int)$product['stock_quantity'];
    $inCart = (int)($_SESSION['cart'][$productId] ?? 0);
    if ($stock <= 0) {
        return [409, '"' . $product['name'] . '" is currently out of stock.'];
    }
    if ($inCart + 1 > $stock) {
        return [409, msgInsufficientStock($stock) . ' You already have ' . $inCart . ' in your cart.'];
    }
    return [200, ''];
}

if ($action === 'add') {
    [$status, $addError] = cartAddCheck($id);
    if ($status === 200) {
        $_SESSION['cart'][$id] = ($_SESSION['cart'][$id] ?? 0) + 1;
        persistCart();
    }
    $totalCount = array_sum($_SESSION['cart']);

    if ($isAjax) {
        jsonResponse($status, [
            'success'   => $status === 200,
            'cartCount' => $totalCount,
            'message'   => $status === 200 ? 'Item added to cart!' : $addError,
        ]);
    }

    if ($status !== 200) {
        $_SESSION['cart_error'] = $addError;
    }
    header("Location: " . safeRedirectTarget('cart.php'), true, 303);
    exit;
}

if ($action === 'buy_now') {
    [$status, $addError] = cartAddCheck($id);
    if ($status === 200) {
        $_SESSION['cart'][$id] = ($_SESSION['cart'][$id] ?? 0) + 1;
        persistCart();
    } elseif (empty($_SESSION['cart'][$id])) {
        $_SESSION['cart_error'] = $addError;
        header("Location: cart.php", true, 303);
        exit;
    }
    if (function_exists('isCustomerLoggedIn') && !isCustomerLoggedIn()) {
        $_SESSION['redirect_after_login'] = 'checkout.php';
        $_SESSION['login_prompt'] = 'Please log in or sign up to complete your checkout.';
        header("Location: login.php", true, 303);
    } else {
        header("Location: checkout.php", true, 303);
    }
    exit;
}

if ($action === 'reduce') {
    if (isset($_SESSION['cart'][$id])) {
        $_SESSION['cart'][$id]--;
        if ($_SESSION['cart'][$id] <= 0) {
            unset($_SESSION['cart'][$id]);
        }
        persistCart();
    } else {
        $_SESSION['cart_error'] = 'This item is no longer in your cart.';
    }
    header("Location: cart.php", true, 303);
    exit;
}

if ($action === 'remove') {
    if (isset($_SESSION['cart'][$id])) {
        unset($_SESSION['cart'][$id]);
        persistCart();
        setFlash('success', 'Item removed from your cart.');
    } else {
        $_SESSION['cart_error'] = 'This item is no longer in your cart.';
    }
    header("Location: cart.php", true, 303);
    exit;
}

$cartItems = [];
$subtotal = 0;
$cartHasIssues = false;

if (!empty($_SESSION['cart'])) {
    $db = getDB();
    $productIds = array_keys($_SESSION['cart']);
    $inClause = implode(',', array_fill(0, count($productIds), '?'));
    $stmt = $db->prepare("SELECT * FROM products WHERE id IN ($inClause)");
    $stmt->execute($productIds);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $foundIds = array_map('intval', array_column($products, 'id'));
    foreach ($productIds as $cartProductId) {
        if (!in_array((int)$cartProductId, $foundIds, true)) {
            unset($_SESSION['cart'][$cartProductId]);
            persistCart();
        }
    }

    foreach ($products as $p) {
        $qty = $_SESSION['cart'][$p['id']];
        $itemSubtotal = $p['price'] * $qty;
        $subtotal += $itemSubtotal;

        $issue = '';
        if (($p['status'] ?? 'active') !== 'active') {
            $issue = 'This product is no longer available. Please remove it from your cart.';
        } elseif ($qty > (int)$p['stock_quantity']) {
            $issue = msgInsufficientStock($p['stock_quantity']) . ' Please reduce the quantity.';
        }
        if ($issue !== '') {
            $cartHasIssues = true;
        }

        $cartItems[] = [
            'id' => $p['id'],
            'name' => $p['name'],
            'price' => $p['price'],
            'stock' => $p['stock_quantity'] ?? 0,
            'quantity' => $qty,
            'subtotal' => $itemSubtotal,
            'issue' => $issue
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
        <a href="index.php" class="btn btn-secondary"><i class="fa-solid fa-arrow-left"></i> Continue shopping</a>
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
            <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-store"></i> Browse products</a>
        </div>
    <?php else: ?>
        <div class="two-col">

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
                            <?php if (!empty($item['issue'])): ?>
                                <div class="field-error"><i class="fa-solid fa-circle-exclamation"></i> <span><?= htmlspecialchars($item['issue']) ?></span></div>
                            <?php endif; ?>
                        </div>

                        <div class="ci-qty">
                            <div class="stepper" role="group" aria-label="Quantity for <?= htmlspecialchars($item['name']) ?>">
                                <a href="cart.php?action=reduce&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" aria-label="Decrease quantity">&minus;</a>
                                <span class="qty"><?= $item['quantity'] ?></span>
                                <a href="cart.php?action=add&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" aria-label="Increase quantity">+</a>
                            </div>
                            <div class="ci-meta" style="text-align:center;">₱<?= number_format($item['price'], 2) ?> each</div>
                        </div>

                        <div class="ci-sub">₱<?= number_format($item['subtotal'], 2) ?></div>

                        <div class="ci-rm">
                            <a href="cart.php?action=remove&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" onclick="return confirm('Remove this item from your cart?')" class="icon-btn" title="Remove item" aria-label="Remove <?= htmlspecialchars($item['name']) ?>">
                                <i class="fa-solid fa-trash-can"></i>
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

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
                <?php elseif ($cartHasIssues): ?>
                    <button disabled class="btn btn-secondary btn-block btn-lg" title="Some items need your attention">
                        <i class="fa-solid fa-triangle-exclamation"></i> Update Your Cart to Continue
                    </button>
                    <div class="field-error" style="justify-content: center; margin-top: .75rem;"><i class="fa-solid fa-circle-exclamation"></i> <span>Some items exceed available stock or are no longer available. Please adjust them before checking out.</span></div>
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
