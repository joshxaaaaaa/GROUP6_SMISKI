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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'undo_remove') {
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' Shopping is disabled in Admin mode.', 'index.php');
    }
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        abortRequest(403, MSG_SESSION_EXPIRED, 'cart.php');
    }

    $removedCartItem = $_SESSION['cart_undo'] ?? null;
    $undoId = is_array($removedCartItem) ? (int)($removedCartItem['id'] ?? 0) : 0;
    $undoQuantity = is_array($removedCartItem) ? (int)($removedCartItem['quantity'] ?? 0) : 0;
    $undoExpiresAt = is_array($removedCartItem) ? (int)($removedCartItem['expires_at'] ?? 0) : 0;

    if ($undoId < 1 || $undoQuantity < 1 || $undoExpiresAt < time()) {
        unset($_SESSION['cart_undo']);
        $_SESSION['cart_error'] = 'Undo is no longer available.';
    } else {
        [$undoStatus, $undoError] = cartAddCheck($undoId, $undoQuantity);
        if ($undoStatus === 200) {
            $_SESSION['cart'][$undoId] = (int)($_SESSION['cart'][$undoId] ?? 0) + $undoQuantity;
            persistCart();
            unset($_SESSION['cart_undo']);
        } else {
            $_SESSION['cart_error'] = $undoError;
            unset($_SESSION['cart_undo']);
        }
    }

    header("Location: cart.php", true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reorder_order') {
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' Shopping is disabled in Admin mode.', 'index.php');
    }
    if (!isCustomerLoggedIn()) {
        requireCustomerAccess('orders.php');
    }
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        abortRequest(403, MSG_SESSION_EXPIRED, 'orders.php');
    }

    $rawOrderId = $_POST['order_id'] ?? '';
    $orderId = is_string($rawOrderId) && ctype_digit($rawOrderId) ? (int)$rawOrderId : 0;
    if ($orderId < 1) {
        abortRequest(400, MSG_INVALID_OPERATION, 'orders.php');
    }

    $orderStmt = getDB()->prepare('SELECT id FROM orders WHERE id = ? AND customer_id = ?');
    $orderStmt->execute([$orderId, (int)$_SESSION['user_id']]);
    if (!$orderStmt->fetchColumn()) {
        $_SESSION['cart_error'] = 'This order could not be found on your account.';
        header('Location: cart.php', true, 303);
        exit;
    }

    $itemsStmt = getDB()->prepare('SELECT product_id, quantity FROM order_items WHERE order_id = ? ORDER BY id ASC');
    $itemsStmt->execute([$orderId]);
    $reorderItems = [];
    foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $productId = (int)$item['product_id'];
        $quantity = (int)$item['quantity'];
        if ($productId > 0 && $quantity > 0) {
            $reorderItems[$productId] = ($reorderItems[$productId] ?? 0) + $quantity;
        }
    }

    if (!$reorderItems) {
        $_SESSION['cart_error'] = 'This order has no items available to reorder.';
        header('Location: cart.php', true, 303);
        exit;
    }

    foreach ($reorderItems as $productId => $quantity) {
        [$status, $addError] = cartAddCheck($productId, $quantity);
        if ($status !== 200) {
            $_SESSION['cart_error'] = 'The order was not added to your cart. ' . $addError;
            header('Location: cart.php', true, 303);
            exit;
        }
    }

    foreach ($reorderItems as $productId => $quantity) {
        $_SESSION['cart'][$productId] = (int)($_SESSION['cart'][$productId] ?? 0) + $quantity;
    }
    persistCart();
    header('Location: cart.php', true, 303);
    exit;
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
$cartRemovedNotice = $_SESSION['cart_removed_flash'] ?? '';
unset($_SESSION['cart_removed_flash']);
$cartAddedId = (int)($_SESSION['cart_added_flash'] ?? 0);
unset($_SESSION['cart_added_flash']);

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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_saved_products') {
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' Shopping is disabled in Admin mode.', 'saved.php');
    }
    if (!isCustomerLoggedIn()) {
        requireCustomerAccess('saved.php');
    }
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        abortRequest(403, MSG_SESSION_EXPIRED, 'saved.php');
    }

    $addedCount = 0;
    $skippedCount = 0;
    try {
        foreach (getSavedProducts((int)$_SESSION['user_id']) as $savedProduct) {
            $productId = (int)($savedProduct['id'] ?? 0);
            if ($productId < 1) {
                $skippedCount++;
                continue;
            }

            [$status] = cartAddCheck($productId);
            if ($status !== 200) {
                $skippedCount++;
                continue;
            }

            $_SESSION['cart'][$productId] = (int)($_SESSION['cart'][$productId] ?? 0) + 1;
            $addedCount++;
        }
        if ($addedCount > 0) {
            persistCart();
        }

        if ($addedCount === 0) {
            $savedCartMessage = 'None of your saved products are currently available to add.';
            $savedCartType = 'error';
        } else {
            $savedCartMessage = $addedCount . ' saved product' . ($addedCount === 1 ? '' : 's') . ' added to your cart.';
            if ($skippedCount > 0) {
                $savedCartMessage .= ' ' . $skippedCount . ' unavailable product' . ($skippedCount === 1 ? ' was' : 's were') . ' skipped.';
            }
            $savedCartType = 'success';
        }
        $_SESSION['saved_cart_flash'] = ['type' => $savedCartType, 'message' => $savedCartMessage];
    } catch (Exception $e) {
        logAppError('Adding saved products to cart failed', $e);
        $_SESSION['saved_cart_flash'] = [
            'type' => 'error',
            'message' => 'We could not add saved products to your cart. ' . MSG_SERVER_ERROR,
        ];
    }

    header('Location: saved.php', true, 303);
    exit;
}

if ($action === 'add') {
    [$status, $addError] = cartAddCheck($id);
    if ($status === 200) {
        $_SESSION['cart'][$id] = ($_SESSION['cart'][$id] ?? 0) + 1;
        persistCart();
    }
    $totalCount = array_sum($_SESSION['cart']);

    if ($isAjax) {
        if ($status === 200 && ($_GET['cart_page'] ?? '') === '1') {
            $_SESSION['cart_added_flash'] = $id;
        }
        jsonResponse($status, [
            'success'   => $status === 200,
            'cartCount' => $totalCount,
            'message'   => $status === 200 ? 'Item added to cart!' : $addError,
        ]);
    }

    if ($status !== 200) {
        $_SESSION['cart_error'] = $addError;
    }
    $redirectTarget = safeRedirectTarget('cart.php');
    if ($status === 200 && basename((string)parse_url($redirectTarget, PHP_URL_PATH)) === 'cart.php') {
        $_SESSION['cart_added_flash'] = $id;
    }
    header("Location: " . $redirectTarget, true, 303);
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
        $_SESSION['cart_undo'] = [
            'id' => $id,
            'quantity' => (int)$_SESSION['cart'][$id],
            'expires_at' => time() + 300,
        ];
        $_SESSION['cart_removed_flash'] = 'Item removed from cart';
        unset($_SESSION['cart'][$id]);
        persistCart();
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
        $categoryName = trim((string)($p['category_name'] ?? ''));
        $isBundle = strtolower($categoryName) === 'bundle series' || strpos(strtolower((string)$p['name']), 'bundle series') !== false;
        $seriesKey = $isBundle
            ? trim(str_ireplace(' Bundle Series', '', (string)$p['name']))
            : $categoryName;
        $seriesLabel = $isBundle ? '' : $categoryName;
        $canPurchase = smisProductIsPurchasable($p);
        $cartItems[] = [
            'id' => $p['id'],
            'name' => $p['name'],
            'image' => $p['image'] ?? '',
            'price' => $p['price'],
            'series_key' => $seriesKey,
            'series_label' => $seriesLabel,
            'is_bundle' => $isBundle,
            'figure_count' => $isBundle ? 6 : 1,
            'availability_override' => $availabilityOverride,
            'availability_tag' => renderProductAvailabilityTag($p),
            'availability_state' => smisProductAvailabilityState($p),
            'can_purchase' => $canPurchase,
            'quantity_limit' => $availabilityOverride === 'pre_order' ? MAX_PRODUCT_ORDER_QUANTITY : (int)($p['stock_quantity'] ?? 0),
            'category_name' => $p['category_name'] ?? '',
            'quantity' => $qty,
            'subtotal' => $itemSubtotal,
            'issue' => $issue
        ];
    }
}

$undoRemoval = $_SESSION['cart_undo'] ?? null;
if (
    !is_array($undoRemoval)
    || (int)($undoRemoval['id'] ?? 0) < 1
    || (int)($undoRemoval['quantity'] ?? 0) < 1
    || (int)($undoRemoval['expires_at'] ?? 0) < time()
) {
    unset($_SESSION['cart_undo']);
    $undoRemoval = null;
}

$cartPieceCount = getSmiskiCartPieceCount($cartItems);
$shippingRegionCode = '';
if (isCustomerLoggedIn()) {
    $regionStmt = getDB()->prepare("SELECT region_code FROM users WHERE id = ? AND role = 'customer'");
    $regionStmt->execute([(int)$_SESSION['user_id']]);
    $shippingRegionCode = (string)($regionStmt->fetchColumn() ?: '');
}
$shippingEstimate = getSmiskiShippingCost($cartPieceCount, $shippingRegionCode);
$estimatedTotal = $subtotal + ($shippingEstimate ?? 0);

$relatedProducts = [];
$relatedProductLimit = 4;
$excludedProductIds = array_map('intval', array_column($cartItems, 'id'));
$seriesFigureCounts = [];
$bundledSeries = [];
foreach ($cartItems as $cartItem) {
    $seriesKey = trim((string)$cartItem['series_key']);
    if ($seriesKey === '') {
        continue;
    }
    $seriesFigureCounts[$seriesKey] = ($seriesFigureCounts[$seriesKey] ?? 0) + ((int)$cartItem['quantity'] * (int)$cartItem['figure_count']);
    if ($cartItem['is_bundle']) {
        $bundledSeries[$seriesKey] = true;
    }
}
if ($seriesFigureCounts) {
    arsort($seriesFigureCounts, SORT_NUMERIC);
    $prioritySeries = array_values(array_filter(
        array_keys($seriesFigureCounts),
        function ($seriesKey) use ($bundledSeries) {
            return !isset($bundledSeries[$seriesKey]);
        }
    ));
    if ($prioritySeries) {
        $seriesPlaceholders = implode(',', array_fill(0, count($prioritySeries), '?'));
        $excludedProductSql = $excludedProductIds
            ? ' AND p.id NOT IN (' . implode(',', array_fill(0, count($excludedProductIds), '?')) . ')'
            : '';
        $seriesOrder = [];
        foreach ($prioritySeries as $rank => $seriesKey) {
            $seriesOrder[] = 'WHEN ? THEN ' . (int)$rank;
        }
        $relatedSql = "
            SELECT p.id, p.name, p.image, p.price
            FROM products p
            INNER JOIN categories c ON c.id = p.category_id
            WHERE p.status = 'active'
              AND p.stock_quantity > 0
              AND p.availability_override IS NULL
              AND c.name IN ($seriesPlaceholders)
              $excludedProductSql
            ORDER BY CASE c.name " . implode(' ', $seriesOrder) . ' ELSE ' . count($prioritySeries) . ' END, p.id DESC
            LIMIT ' . $relatedProductLimit;
        $relatedParams = array_merge($prioritySeries, $excludedProductIds, $prioritySeries);
        $relatedStmt = getDB()->prepare($relatedSql);
        $relatedStmt->execute($relatedParams);
        $relatedProducts = $relatedStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (count($relatedProducts) < $relatedProductLimit) {
    $excludedRecommendationIds = $excludedProductIds;
    foreach ($relatedProducts as $relatedProduct) {
        $excludedRecommendationIds[] = (int)$relatedProduct['id'];
    }

    $fallbackExcludeSql = $excludedRecommendationIds
        ? ' AND p.id NOT IN (' . implode(',', array_fill(0, count($excludedRecommendationIds), '?')) . ')'
        : '';
    $fallbackLimit = $relatedProductLimit - count($relatedProducts);
    $fallbackSql = "
        SELECT p.id, p.name, p.image, p.price
        FROM products p
        WHERE p.status = 'active'
          AND p.stock_quantity > 0
          AND p.availability_override IS NULL
          $fallbackExcludeSql
        ORDER BY p.id DESC
        LIMIT " . (int)$fallbackLimit;
    $fallbackStmt = getDB()->prepare($fallbackSql);
    $fallbackStmt->execute($excludedRecommendationIds);
    $relatedProducts = array_merge($relatedProducts, $fallbackStmt->fetchAll(PDO::FETCH_ASSOC));
}

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="container cart-page<?= !empty($cartItems) ? ' has-items' : '' ?>">
    <header class="cart-page-header">
        <div class="cart-header-top">
            <div class="steps cart-steps" aria-label="Checkout progress">
                <span class="step current" aria-current="step"><span class="n">1</span><span class="t">Cart</span></span>
                <span class="step-line" aria-hidden="true"></span>
                <span class="step"><span class="n">2</span><span class="t">Details &amp; payment</span></span>
                <span class="step-line" aria-hidden="true"></span>
                <span class="step"><span class="n">3</span><span class="t">Done</span></span>
            </div>
            <a href="index.php" class="cart-continue aqua-back-button"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Continue shopping</a>
        </div>
        <div class="cart-title-row">
            <div>
                <h1>Your cart</h1>
                <?php if (!empty($cartItems)): ?>
                    <p class="cart-count">
                        <?= count($cartItems) ?> <?= count($cartItems) === 1 ? 'item' : 'items' ?>
                        (<?= $cartPieceCount ?> <?= $cartPieceCount === 1 ? 'figure' : 'figures' ?>)
                    </p>
                <?php else: ?>
                    <p class="cart-count">Review your selected figures, then head to checkout when you're ready.</p>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <?php if (!empty($cartError)): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i>
            <span><?= htmlspecialchars($cartError) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($cartRemovedNotice === 'Item removed from cart' && $undoRemoval !== null): ?>
        <?php
            $undoPillMessage = 'Item removed from cart';
            $undoPillEndpoint = 'cart.php';
            $undoPillReturnTo = 'cart.php';
            require __DIR__ . '/includes/undo-pill.php';
        ?>
    <?php endif; ?>

    <?php if (empty($cartItems)): ?>
        <div class="card empty-state">
            <img class="cart-empty-mascot cart-empty-mascot-light" src="../assets/cart/empty-cart-mascot-light.jpeg" alt="Smiski sitting beside an empty shopping bag" width="1024" height="1024">
            <img class="cart-empty-mascot cart-empty-mascot-dark" src="../assets/cart/empty-cart-mascot-dark.jpeg" alt="Smiski sitting beside an empty shopping bag" width="1024" height="1024">
            <h3>Your cart is empty</h3>
            <p>No figures here yet. Pick a series and bring a few friends home.</p>
            <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-store"></i> Browse products</a>
        </div>
    <?php else: ?>
        <div class="cart-layout">
            <section class="cart-items" aria-label="Cart items">
                <?php foreach ($cartItems as $item): ?>
                    <div class="cart-row<?= in_array($item['availability_state'], ['out_of_stock', 'restocking'], true) ? ' is-image-dimmed' : '' ?><?= $cartAddedId === (int)$item['id'] ? ' is-added' : '' ?>">
                        <div class="ci-info">
                            <?php if (!empty($item['image'])): ?>
                                <img class="ci-thumb" src="../<?= htmlspecialchars($item['image']) ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <span class="ci-thumb ci-thumb-placeholder" aria-hidden="true"><i class="fa-solid fa-box-open"></i></span>
                            <?php endif; ?>
                            <div class="ci-copy">
                                <h2 class="ci-name"><?= htmlspecialchars($item['name']) ?></h2>
                                <div class="cart-item-meta">
                                    <span><?= $item['figure_count'] > 1 ? (int)$item['figure_count'] . ' figures' : htmlspecialchars($item['series_label'] !== '' ? $item['series_label'] : 'SMISKI figure') ?></span>
                                    <span class="cart-unit-price">₱<?= number_format($item['price'], 2) ?> each</span>
                                </div>
                                <?php if (!empty($item['availability_tag'])): ?>
                                    <div class="ci-meta ci-stock-status"><?= $item['availability_tag'] ?></div>
                                <?php endif; ?>
                                <?php if (!empty($item['issue'])): ?>
                                    <div class="field-error"><i class="fa-solid fa-circle-exclamation"></i> <span><?= htmlspecialchars($item['issue']) ?></span></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="ci-qty">
                            <div class="stepper" id="cart-qty-stepper-<?= (int)$item['id'] ?>" role="group" aria-label="Quantity for <?= htmlspecialchars($item['name']) ?>">
                                <?php if ((int)$item['quantity'] <= 1): ?>
                                    <button type="button" disabled aria-label="Decrease quantity"><span aria-hidden="true">&minus;</span></button>
                                <?php else: ?>
                                    <a href="cart.php?action=reduce&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" aria-label="Decrease quantity">&minus;</a>
                                <?php endif; ?>
                                <form method="POST" action="cart.php" class="cart-qty-form">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_quantity">
                                    <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                    <input type="number" class="qty qty-input" name="quantity" value="<?= (int)$item['quantity'] ?>" min="1" max="<?= (int)$item['quantity_limit'] ?>" step="1" required inputmode="numeric" aria-label="Quantity for <?= htmlspecialchars($item['name']) ?>" data-error-target="#cart-qty-stepper-<?= (int)$item['id'] ?>" onchange="this.form.requestSubmit()" onkeydown="if(event.key==='Enter'){event.preventDefault();this.form.requestSubmit();}" onfocus="this.select()" <?= !$item['can_purchase'] ? 'disabled' : '' ?>>
                                </form>
                                <?php if (!$item['can_purchase'] || (int)$item['quantity'] >= (int)$item['quantity_limit']): ?>
                                    <button type="button" disabled aria-label="Increase quantity"><span aria-hidden="true">+</span></button>
                                <?php else: ?>
                                    <a href="cart.php?action=add&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" aria-label="Increase quantity">+</a>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="ci-sub"><span class="cart-total-label">Line total</span>₱<?= number_format($item['subtotal'], 2) ?></div>

                        <div class="ci-rm">
                            <a href="cart.php?action=remove&id=<?= (int)$item['id'] ?>&<?= csrfQuery() ?>" class="icon-btn" title="Remove item" aria-label="Remove <?= htmlspecialchars($item['name']) ?>">
                                <i class="fa-solid fa-trash-can"></i>
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </section>

            <aside class="cart-summary" aria-labelledby="cartSummaryTitle">
                <h2 id="cartSummaryTitle"><i class="fa-solid fa-receipt" aria-hidden="true"></i> Order summary</h2>
                <div class="cart-summary-line">
                    <span>Subtotal</span>
                    <strong>₱<?= number_format($subtotal, 2) ?></strong>
                </div>
                <div class="cart-summary-line">
                    <span>Shipping estimate</span>
                    <strong><?= $shippingEstimate === null ? 'Set region at checkout' : '₱' . number_format($shippingEstimate, 2) ?></strong>
                </div>
                <p class="cart-shipping-note">
                    Final shipping is calculated at checkout.
                </p>
                <div class="cart-estimated-total">
                    <span>Estimated total</span>
                    <strong>₱<?= number_format($estimatedTotal, 2) ?></strong>
                </div>

                <?php if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()): ?>
                    <button disabled class="btn btn-secondary btn-block btn-lg cart-checkout-button" title="Checkout disabled in Admin mode">
                        <i class="fa-solid fa-ban"></i> Checkout disabled for admin
                    </button>
                <?php elseif ($cartHasIssues): ?>
                    <button disabled class="btn btn-secondary btn-block btn-lg cart-checkout-button" title="Some items need your attention">
                        <i class="fa-solid fa-triangle-exclamation"></i> Update Your Cart to Continue
                    </button>
                    <div class="field-error" style="justify-content: center; margin-top: .75rem;"><i class="fa-solid fa-circle-exclamation"></i> <span>Some items exceed available stock or are no longer available. Please adjust them before checking out.</span></div>
                <?php else: ?>
                    <a href="checkout.php" class="btn btn-primary btn-block btn-lg cart-checkout-button">
                        Proceed to checkout <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                    </a>
                    <p class="cart-checkout-trust"><span>100% Authentic</span><span aria-hidden="true">·</span><span>Safe Packaging</span></p>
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

    <?php if (!empty($relatedProducts)): ?>
        <section class="cart-recommendations" aria-labelledby="cartRecommendationsTitle">
            <div class="cart-recommendations-heading">
                <div>
                    <h2 id="cartRecommendationsTitle">Complete your set</h2>
                    <p>Find a few more friends for your shelf.</p>
                </div>
            </div>
            <div class="cart-recommendations-grid">
                <?php foreach ($relatedProducts as $product): ?>
                    <article class="cart-recommendation">
                        <div class="cart-recommendation-image" aria-hidden="true">
                            <?php if (!empty($product['image'])): ?>
                                <img src="../<?= htmlspecialchars($product['image']) ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <i class="fa-solid fa-box-open" aria-hidden="true"></i>
                            <?php endif; ?>
                        </div>
                        <div class="cart-recommendation-info">
                            <h3><?= htmlspecialchars($product['name']) ?></h3>
                            <strong class="cart-recommendation-price">₱<?= number_format((float)$product['price'], 2) ?></strong>
                        </div>
                        <a href="cart.php?action=add&id=<?= (int)$product['id'] ?>&<?= csrfQuery() ?>" class="cart-recommendation-add" data-cart-page-add="true" data-product-id="<?= (int)$product['id'] ?>" data-product-name="<?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>" aria-label="Add <?= htmlspecialchars($product['name']) ?> to cart">
                            <i class="fa-solid fa-plus" aria-hidden="true"></i>
                        </a>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div>

<script>
document.querySelectorAll('.cart-page .ci-rm a').forEach(function (link) {
    link.addEventListener('click', function (event) {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        var row = link.closest('.cart-row');
        if (!row) return;
        event.preventDefault();
        row.classList.add('is-removing');
        window.setTimeout(function () { window.location.assign(link.href); }, 240);
    });
});

document.querySelectorAll('.cart-page .cart-recommendation-add[data-cart-page-add="true"]').forEach(function (button) {
    button.addEventListener('click', function (event) {
        if (typeof window.addToCart !== 'function') return;
        event.preventDefault();
        window.addToCart(button.dataset.productId, button.dataset.productName, button);
    });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
