<?php
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawAction = $_POST['action'] ?? '';
    $action = is_string($rawAction) ? $rawAction : '';
    $rawId = $_POST['product_id'] ?? '';
    $productId = (is_string($rawId) && ctype_digit($rawId)) ? (int)$rawId : 0;
    $back = savedReturnTarget($_POST['return_to'] ?? null) ?? safeRedirectTarget('saved.php');

    if (!in_array($action, ['save', 'remove'], true) || $productId < 1) {
        abortRequest(400, MSG_INVALID_OPERATION, $back);
    }
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' ' . MSG_SAVE_ADMIN, $back);
    }
    if (!isSavedListCustomer()) {
        if ($action === 'save') {
            try {
                if (findSavableProduct($productId)) {
                    $_SESSION['pending_saved_product'] = $productId;
                }
            } catch (Exception $e) {
                logAppError('Checking product before login failed', $e);
            }
        }
        $_SESSION['redirect_after_login'] = 'saved.php';
        $_SESSION['login_prompt'] = MSG_SAVE_LOGIN;
        if (isAjaxRequest()) {
            jsonResponse(401, ['success' => false, 'loginRequired' => true, 'message' => MSG_SAVE_LOGIN, 'loginUrl' => 'login.php']);
        }
        redirectTo('login.php');
    }

    $userId = (int)$_SESSION['user_id'];
    $changed = false;
    $productName = '';
    try {
        if ($action === 'save') {
            $product = findSavableProduct($productId);
            if (!$product) {
                abortRequest(404, MSG_SAVE_UNAVAILABLE, $back);
            }
            $productName = $product['name'];
            $changed = addSavedProduct($userId, $productId);
            $message = $changed ? '"' . $productName . '" was saved to your list.' : '"' . $productName . '" is already in your saved list.';
        } else {
            $nameStmt = getDB()->prepare("SELECT name FROM products WHERE id = ?");
            $nameStmt->execute([$productId]);
            $productName = (string)$nameStmt->fetchColumn();
            $changed = removeSavedProduct($userId, $productId);
            $message = $changed
                ? ($productName !== '' ? '"' . $productName . '" was removed from your saved list.' : 'The product was removed from your saved list.')
                : 'This product is no longer in your saved list.';
        }
        $count = countSavedProducts($userId);
    } catch (Exception $e) {
        logAppError('Updating saved list failed', $e);
        abortRequest(500, MSG_SERVER_ERROR, $back);
    }

    if (isAjaxRequest()) {
        jsonResponse(200, [
            'success' => true,
            'saved' => $action === 'save',
            'changed' => $changed,
            'productId' => $productId,
            'productName' => $productName,
            'message' => $message,
            'count' => $count,
        ]);
    }
    setFlash('success', $message);
    redirectTo($back);
}

if (isAdminLoggedIn()) {
    setFlash('error', MSG_UNAUTHORIZED . ' ' . MSG_SAVE_ADMIN);
    redirectTo('index.php');
}
if (!isSavedListCustomer()) {
    $_SESSION['redirect_after_login'] = 'saved.php';
    $_SESSION['login_prompt'] = 'Please log in to view your saved list.';
    redirectTo('login.php');
}

$userId = (int)$_SESSION['user_id'];
$pageError = '';

if (isset($_SESSION['pending_saved_product'])) {
    $pendingId = (int)$_SESSION['pending_saved_product'];
    unset($_SESSION['pending_saved_product']);
    try {
        $pending = $pendingId > 0 ? findSavableProduct($pendingId) : null;
        if ($pending) {
            $notice = addSavedProduct($userId, $pendingId)
                ? '"' . $pending['name'] . '" was saved to your list.'
                : '"' . $pending['name'] . '" is already in your saved list.';
            $welcome = getFlash('success');
            setFlash('success', trim($welcome . ' ' . $notice));
        } else {
            setFlash('error', 'The product you tried to save is no longer available.');
        }
    } catch (Exception $e) {
        logAppError('Saving pending product failed', $e);
        setFlash('error', 'We could not save that product. ' . MSG_SERVER_ERROR);
    }
}

$savedProducts = [];
try {
    $savedProducts = getSavedProducts($userId);
} catch (Exception $e) {
    logAppError('Loading saved list failed', $e);
    $pageError = 'We could not load your saved list right now. ' . MSG_SERVER_ERROR;
}
$savedCount = count($savedProducts);

require_once __DIR__ . '/includes/header.php';
?>
<div class="container">

    <div class="page-head" style="margin-bottom: 1rem;">
        <div>
            <span class="hero-kicker"><i class="fa-solid fa-heart" aria-hidden="true"></i> My account</span>
            <h1>Saved Lists</h1>
            <p>Figures you saved for later. Prices and availability always show the latest details.</p>
        </div>
    </div>
    <?php require __DIR__ . '/includes/account_nav.php'; ?>

    <?php if ($pageError !== ''): ?>
        <div style="margin-top: 1.25rem;"><?= alertBox('error', $pageError) ?></div>
    <?php else: ?>
        <div class="saved-page" id="savedPage" data-count="<?= $savedCount ?>">
            <div class="saved-toolbar"<?= $savedCount === 0 ? ' hidden' : '' ?>>
                <p class="saved-count" id="savedCount" aria-live="polite"><?= $savedCount ?> saved product<?= $savedCount === 1 ? '' : 's' ?></p>
                <a href="index.php" class="btn btn-secondary btn-sm"><i class="fa-solid fa-store" aria-hidden="true"></i> Browse products</a>
            </div>

            <div class="card empty-state saved-empty" id="savedEmpty"<?= $savedCount > 0 ? ' hidden' : '' ?>>
                <div class="es-icon"><i class="fa-regular fa-heart" aria-hidden="true"></i></div>
                <h3>Your saved list is empty</h3>
                <p>Tap the heart on any figure to keep it here for later. You can come back to it anytime you're logged in.</p>
                <a href="index.php" class="btn btn-primary"><i class="fa-solid fa-store" aria-hidden="true"></i> Browse products</a>
            </div>

            <?php if ($savedCount > 0): ?>
                <ul class="product-grid saved-grid" id="savedGrid" aria-label="Saved products">
                    <?php foreach ($savedProducts as $item): ?>
                        <?php
                            [$stockClass, $stockLabel] = savedAvailability($item);
                            $isActive = $item['status'] === 'active';
                            $inStock = $isActive && (int)$item['stock_quantity'] > 0;
                            $detailUrl = 'product.php?id=' . (int)$item['id'];
                            $savedOn = !empty($item['saved_at']) ? date('M j, Y', strtotime($item['saved_at'])) : '';
                        ?>
                        <li class="product-card saved-item<?= $inStock ? '' : ' is-soldout' ?><?= $isActive ? '' : ' is-unavailable' ?>" data-product-id="<?= (int)$item['id'] ?>">
                            <?php if ($isActive): ?>
                                <a href="<?= $detailUrl ?>" class="pedestal" tabindex="-1" aria-hidden="true">
                            <?php else: ?>
                                <div class="pedestal">
                            <?php endif; ?>
                                <?php if (!empty($item['image'])): ?>
                                    <img src="../<?= htmlspecialchars($item['image']) ?>" alt="" class="product-img" loading="lazy">
                                <?php else: ?>
                                    <i class="fa-solid fa-box-open ph-icon" aria-hidden="true"></i>
                                <?php endif; ?>
                            <?= $isActive ? '</a>' : '</div>' ?>

                            <div class="pc-body">
                                <div class="pc-top">
                                    <span class="tag"><?= htmlspecialchars($item['category_name'] ?? 'General') ?></span>
                                    <span class="badge-stock <?= $stockClass ?>"><?= htmlspecialchars($stockLabel) ?></span>
                                </div>

                                <h4>
                                    <?php if ($isActive): ?>
                                        <a href="<?= $detailUrl ?>"><?= htmlspecialchars($item['name']) ?></a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($item['name']) ?>
                                    <?php endif; ?>
                                </h4>
                                <?php if ($savedOn !== ''): ?>
                                    <p class="saved-date">Saved <?= htmlspecialchars($savedOn) ?></p>
                                <?php endif; ?>

                                <div class="pc-bottom">
                                    <div class="pc-price-row">
                                        <span class="price">₱<?= number_format((float)$item['price'], 2) ?></span>
                                    </div>
                                    <?php if ($isActive): ?>
                                        <div class="pc-actions">
                                            <a href="<?= $detailUrl ?>" class="btn btn-secondary">Details</a>
                                            <?php if ($inStock): ?>
                                                <button type="button" class="btn btn-primary" onclick="addToCart(<?= (int)$item['id'] ?>, <?= htmlspecialchars(json_encode($item['name']), ENT_QUOTES) ?>)">
                                                    <i class="fa-solid fa-cart-plus" aria-hidden="true"></i> Add
                                                </button>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-secondary" disabled>Sold out</button>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <form method="POST" action="saved.php" class="save-form saved-remove-form" data-product-id="<?= (int)$item['id'] ?>" data-product-name="<?= htmlspecialchars($item['name']) ?>">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="product_id" value="<?= (int)$item['id'] ?>">
                                        <input type="hidden" name="return_to" value="saved.php">
                                        <button type="submit" class="btn btn-ghost btn-sm btn-block saved-remove" aria-label="Remove <?= htmlspecialchars($item['name']) ?> from saved list">
                                            <i class="fa-solid fa-heart-crack" aria-hidden="true"></i> Remove
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
