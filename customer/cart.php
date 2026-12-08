<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

syncCustomerCart();

function parseCartQuantity($rawQuantity) {
    if (!is_string($rawQuantity) || trim($rawQuantity) === '') {
        return [null, 'Please enter a valid quantity.'];
    }

    $rawQuantity = trim($rawQuantity);
    if (!preg_match('/^-?\d+$/D', $rawQuantity)) {
        return [null, is_numeric($rawQuantity) ? 'Please enter a whole number.' : 'Please enter a valid quantity.'];
    }

    $quantity = (int)$rawQuantity;
    if ($quantity < 1) {
        return [null, 'Quantity must be at least 1.'];
    }

    return [$quantity, ''];
}

function cartStockMessage($available) {
    return 'Only ' . max(0, (int)$available) . ' item(s) are available.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_quantity') {
    if (isAdminLoggedIn()) {
        jsonResponse(403, ['success' => false, 'message' => MSG_UNAUTHORIZED . ' Shopping is disabled in Admin mode.']);
    }
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        jsonResponse(403, ['success' => false, 'message' => MSG_SESSION_EXPIRED]);
    }

    $rawAddId = $_POST['id'] ?? '';
    $addId = is_string($rawAddId) && ctype_digit($rawAddId) ? (int)$rawAddId : 0;
    if ($addId < 1) {
        jsonResponse(400, ['success' => false, 'message' => MSG_INVALID_OPERATION]);
    }

    [$quantity, $quantityError] = parseCartQuantity($_POST['quantity'] ?? '');
    if ($quantityError !== '') {
        jsonResponse(400, ['success' => false, 'message' => $quantityError]);
    }

    [$status, $addError, $available] = cartAddCheck($addId, $quantity);
    if ($status === 200) {
        $_SESSION['cart'][$addId] = (int)($_SESSION['cart'][$addId] ?? 0) + $quantity;
        persistCart();
    }

    jsonResponse($status, [
        'success' => $status === 200,
        'cartCount' => array_sum($_SESSION['cart']),
        'available' => $status === 200 && $available !== null ? max(0, $available - $quantity) : $available,
        'message' => $status === 200 ? 'Item added to cart!' : $addError,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_quantity') {
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' Shopping is disabled in Admin mode.', 'index.php');
    }
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        abortRequest(403, MSG_SESSION_EXPIRED, 'cart.php');
    }

    $rawUpdateId = $_POST['id'] ?? '';
    $updateId = is_string($rawUpdateId) && ctype_digit($rawUpdateId) ? (int)$rawUpdateId : 0;
    if ($updateId < 1) {
        abortRequest(400, MSG_INVALID_OPERATION, 'cart.php');
    }
    if (!isset($_SESSION['cart'][$updateId])) {
        $_SESSION['cart_error'] = 'This item is no longer in your cart.';
        header("Location: cart.php", true, 303);
        exit;
    }

    [$quantity, $quantityError] = parseCartQuantity($_POST['quantity'] ?? '');
    if ($quantityError !== '') {
        $_SESSION['cart_error'] = $quantityError;
        header("Location: cart.php", true, 303);
        exit;
    }

    $stmt = getDB()->prepare("SELECT name, stock_quantity, status, availability_override FROM products WHERE id = ?");
    $stmt->execute([$updateId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product || !smisProductIsPurchasable($product)) {
        $_SESSION['cart_error'] = ($product ? smisProductAvailabilityMessage($product) : 'This product is no longer available.') . ' Please remove it from your cart.';
    } elseif (($product['availability_override'] ?? null) === 'pre_order' && $quantity > MAX_PRODUCT_ORDER_QUANTITY) {
        $_SESSION['cart_error'] = 'A maximum of ' . number_format(MAX_PRODUCT_ORDER_QUANTITY) . ' units may be ordered per product.';
    } elseif (($product['availability_override'] ?? null) !== 'pre_order' && $quantity > (int)$product['stock_quantity']) {
        $_SESSION['cart_error'] = cartStockMessage($product['stock_quantity']);
    } else {
        $_SESSION['cart'][$updateId] = $quantity;
        persistCart();
    }

    header("Location: cart.php", true, 303);
    exit;
}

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

function cartAddCheck($productId, $quantity = 1) {
    $stmt = getDB()->prepare("SELECT name, stock_quantity, status, availability_override FROM products WHERE id = ?");
    $stmt->execute([$productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product || ($product['status'] ?? '') !== 'active') {
        return [404, 'Sorry, this product could not be found or is no longer available.', 0];
    }
    if (!smisProductIsPurchasable($product)) {
        return [409, smisProductAvailabilityMessage($product), 0];
    }
    $inCart = (int)($_SESSION['cart'][$productId] ?? 0);
    if (($product['availability_override'] ?? null) === 'pre_order') {
        $available = max(0, MAX_PRODUCT_ORDER_QUANTITY - $inCart);
        if ($quantity > $available) {
            return [409, 'A maximum of ' . number_format(MAX_PRODUCT_ORDER_QUANTITY) . ' units may be ordered per product.', $available];
        }
        return [200, '', $available];
    }

    $stock = (int)$product['stock_quantity'];
    $available = max(0, $stock - $inCart);
    if ($quantity > $available) {
        return [409, cartStockMessage($available), $available];
    }
    return [200, '', $available];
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
    $stmt = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id IN ($inClause)");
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
        if (!smisProductIsPurchasable($p)) {
            $issue = smisProductAvailabilityMessage($p) . ' Please remove it from your cart.';
        } elseif (($p['availability_override'] ?? null) === 'pre_order' && $qty > MAX_PRODUCT_ORDER_QUANTITY) {
            $issue = 'A maximum of ' . number_format(MAX_PRODUCT_ORDER_QUANTITY) . ' units may be ordered per product.';
        } elseif (($p['availability_override'] ?? null) !== 'pre_order' && $qty > (int)$p['stock_quantity']) {
            $issue = msgInsufficientStock($p['stock_quantity']) . ' Please reduce the quantity.';
        }
        if ($issue !== '') {
            $cartHasIssues = true;
        }

        $availabilityOverride = $p['availability_override'] ?? null;
        $canPurchase = smisProductIsPurchasable($p);
        $availabilityLabel = ($p['status'] ?? '') !== 'active'
            ? 'No longer available'
            : ($availabilityOverride === 'pre_order'
                ? 'Pre-order'
                : ($availabilityOverride === 'restocking'
                    ? 'Restocking'
                    : ((int)$p['stock_quantity'] > 0 ? 'In stock: ' . (int)$p['stock_quantity'] : 'Out of stock')));
        $cartItems[] = [
            'id' => $p['id'],
            'name' => $p['name'],
            'price' => $p['price'],
            'availability_override' => $availabilityOverride,
            'availability_label' => $availabilityLabel,
            'can_purchase' => $canPurchase,
            'quantity_limit' => $availabilityOverride === 'pre_order' ? MAX_PRODUCT_ORDER_QUANTITY : (int)($p['stock_quantity'] ?? 0),
            'category_name' => $p['category_name'] ?? '',
            'quantity' => $qty,
            'subtotal' => $itemSubtotal,
            'issue' => $issue
        ];
    }
}

$cartPieceCount = getSmiskiCartPieceCount($cartItems);
$shippingRegionCode = '';
if (isCustomerLoggedIn()) {
    $regionStmt = getDB()->prepare("SELECT region_code FROM users WHERE id = ? AND role = 'customer'");
    $regionStmt->execute([(int)$_SESSION['user_id']]);
    $shippingRegionCode = (string)($regionStmt->fetchColumn() ?: '');
}
$shippingEstimate = getSmiskiShippingCost($cartPieceCount, $shippingRegionCode);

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
                            <div class="ci-meta"><?= htmlspecialchars($item['availability_label']) ?></div>
                            <?php if (!empty($item['issue'])): ?>
                                <div class="field-error"><i class="fa-solid fa-circle-exclamation"></i> <span><?= htmlspecialchars($item['issue']) ?></span></div>
                            <?php endif; ?>
                        </div>

                        <div class="ci-qty">
                            <div class="stepper" role="group" aria-label="Quantity for <?= htmlspecialchars($item['name']) ?>">
                                <?php if ((int)$item['quantity'] <= 1): ?>
                                    <button type="button" disabled aria-label="Decrease quantity">&minus;</button>
                                <?php else: ?>
                                    <a href="cart.php?action=reduce&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" aria-label="Decrease quantity">&minus;</a>
                                <?php endif; ?>
                                <form method="POST" action="cart.php" class="cart-qty-form">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_quantity">
                                    <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                    <input type="number" class="qty qty-input" name="quantity" value="<?= (int)$item['quantity'] ?>" min="1" max="<?= (int)$item['quantity_limit'] ?>" step="1" required inputmode="numeric" aria-label="Quantity for <?= htmlspecialchars($item['name']) ?>" onchange="this.form.requestSubmit()" onkeydown="if(event.key==='Enter'){event.preventDefault();this.form.requestSubmit();}" onfocus="this.select()" <?= !$item['can_purchase'] ? 'disabled' : '' ?>>
                                </form>
                                <?php if (!$item['can_purchase'] || (int)$item['quantity'] >= (int)$item['quantity_limit']): ?>
                                    <button type="button" disabled aria-label="Increase quantity">+</button>
                                <?php else: ?>
                                    <a href="cart.php?action=add&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" aria-label="Increase quantity">+</a>
                                <?php endif; ?>
                            </div>
                            <div class="ci-meta" style="text-align:center;">₱<?= number_format($item['price'], 2) ?> each</div>
                        </div>

                        <div class="ci-sub">₱<?= number_format($item['subtotal'], 2) ?></div>

                        <div class="ci-rm">
                            <a href="cart.php?action=remove&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" data-confirm="Remove this item from your cart?" class="icon-btn" title="Remove item" aria-label="Remove <?= htmlspecialchars($item['name']) ?>">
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

                <div class="sum-line">
                    <span>Shipping estimate (<?= $cartPieceCount ?> pc<?= $cartPieceCount === 1 ? '' : 's' ?>)</span>
                    <b><?= $shippingEstimate === null ? 'Set region at checkout' : '₱' . number_format($shippingEstimate, 2) ?></b>
                </div>

                <p class="muted" style="font-size: .84rem; margin: .9rem 0 1.4rem;">
                    The estimate uses your saved delivery region. Shipping and any eligible discount are finalized at checkout.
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
