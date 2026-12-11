<?php
require_once __DIR__ . '/../config/db.php';

function savedProductDisplayDetails(array $product) {
    $name = (string)($product['name'] ?? '');
    $categoryName = trim((string)($product['category_name'] ?? ''));
    $isBundle = strtolower($categoryName) === 'bundle series'
        || preg_match('/\s+Bundle Series$/i', $name) === 1;
    $seriesName = $isBundle
        ? preg_replace('/\s+Bundle Series$/i', '', $name)
        : ($categoryName !== '' ? $categoryName : 'General');

    return [
        'series_name' => $seriesName,
        'is_bundle' => $isBundle,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawAction = $_POST['action'] ?? '';
    $action = is_string($rawAction) ? $rawAction : '';
    $rawId = $_POST['product_id'] ?? '';
    $productId = (is_string($rawId) && ctype_digit($rawId)) ? (int)$rawId : 0;
    $back = savedReturnTarget($_POST['return_to'] ?? null) ?? safeRedirectTarget('saved.php');

    if ($action === 'undo_remove') {
        if (isAdminLoggedIn()) {
            abortRequest(403, MSG_UNAUTHORIZED . ' ' . MSG_SAVE_ADMIN, $back);
        }
        if (!isSavedListCustomer()) {
            $_SESSION['redirect_after_login'] = 'saved.php';
            $_SESSION['login_prompt'] = MSG_SAVE_LOGIN;
            redirectTo('login.php');
        }
        if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
            abortRequest(403, MSG_SESSION_EXPIRED, $back);
        }

        $undo = $_SESSION['saved_undo'] ?? null;
        unset($_SESSION['saved_undo']);
        $undoUserId = is_array($undo) ? (int)($undo['user_id'] ?? 0) : 0;
        $undoRowId = is_array($undo) ? (int)($undo['row_id'] ?? 0) : 0;
        $undoProductId = is_array($undo) ? (int)($undo['product_id'] ?? 0) : 0;
        $undoCreatedAt = is_array($undo) ? (string)($undo['created_at'] ?? '') : '';
        $undoExpiresAt = is_array($undo) ? (int)($undo['expires_at'] ?? 0) : 0;

        if (
            $undoUserId !== (int)$_SESSION['user_id']
            || $undoRowId < 1
            || $undoProductId < 1
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $undoCreatedAt)
            || $undoExpiresAt < time()
        ) {
            setFlash('error', 'Undo is no longer available.');
        } else {
            try {
                ensureSavedProductsTable();
                $existingStmt = getDB()->prepare("SELECT id FROM saved_products WHERE user_id = ? AND product_id = ?");
                $existingStmt->execute([$undoUserId, $undoProductId]);
                $existingId = $existingStmt->fetchColumn();
                if ($existingId !== false) {
                    $restore = getDB()->prepare("UPDATE saved_products SET id = ?, created_at = ? WHERE user_id = ? AND product_id = ?");
                    $restore->execute([$undoRowId, $undoCreatedAt, $undoUserId, $undoProductId]);
                } else {
                    $restore = getDB()->prepare("INSERT INTO saved_products (id, user_id, product_id, created_at) VALUES (?, ?, ?, ?)");
                    $restore->execute([$undoRowId, $undoUserId, $undoProductId, $undoCreatedAt]);
                }
                setFlash('success', 'Product restored to your saved list.');
            } catch (Exception $e) {
                logAppError('Restoring saved product failed', $e);
                setFlash('error', 'We could not restore that product. ' . MSG_SERVER_ERROR);
            }
        }

        redirectTo($back);
    }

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
    $undoMessage = '';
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
            $savedRecordStmt = getDB()->prepare("SELECT id, created_at FROM saved_products WHERE user_id = ? AND product_id = ?");
            $savedRecordStmt->execute([$userId, $productId]);
            $savedRecord = $savedRecordStmt->fetch(PDO::FETCH_ASSOC);
            $nameStmt = getDB()->prepare("SELECT name FROM products WHERE id = ?");
            $nameStmt->execute([$productId]);
            $productName = (string)$nameStmt->fetchColumn();
            $changed = removeSavedProduct($userId, $productId);
            if ($changed && $savedRecord) {
                $_SESSION['saved_undo'] = [
                    'user_id' => $userId,
                    'row_id' => (int)$savedRecord['id'],
                    'product_id' => $productId,
                    'created_at' => (string)$savedRecord['created_at'],
                    'expires_at' => time() + 300,
                ];
                $_SESSION['saved_removed_flash'] = 'Removed from saved list';
            } else {
                unset($_SESSION['saved_undo']);
                unset($_SESSION['saved_removed_flash']);
            }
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
        if ($action === 'remove' && $changed) {
            $undoMessage = (string)($_SESSION['saved_removed_flash'] ?? '');
            unset($_SESSION['saved_removed_flash']);
        }
        jsonResponse(200, [
            'success' => true,
            'saved' => $action === 'save',
            'changed' => $changed,
            'productId' => $productId,
            'productName' => $productName,
            'message' => $message,
            'count' => $count,
            'undoMessage' => $undoMessage,
        ]);
    }
    if ($action === 'remove' && $changed) {
        redirectTo($back);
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
$savedCartFlash = $_SESSION['saved_cart_flash'] ?? null;
unset($_SESSION['saved_cart_flash']);
if (!is_array($savedCartFlash) || !in_array($savedCartFlash['type'] ?? '', ['success', 'error'], true) || !is_string($savedCartFlash['message'] ?? null)) {
    $savedCartFlash = null;
}
$pageError = '';
$savedRemovedNotice = $_SESSION['saved_removed_flash'] ?? '';
unset($_SESSION['saved_removed_flash']);
$savedUndo = $_SESSION['saved_undo'] ?? null;
if (
    $savedRemovedNotice !== 'Removed from saved list'
    || !is_array($savedUndo)
    || (int)($savedUndo['user_id'] ?? 0) !== $userId
    || (int)($savedUndo['row_id'] ?? 0) < 1
    || (int)($savedUndo['product_id'] ?? 0) < 1
    || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)($savedUndo['created_at'] ?? ''))
    || (int)($savedUndo['expires_at'] ?? 0) < time()
) {
    unset($_SESSION['saved_undo']);
    $savedUndo = null;
    $savedRemovedNotice = '';
}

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
$savedSeriesOptions = [];
foreach ($savedProducts as $savedProduct) {
    $savedDetails = savedProductDisplayDetails($savedProduct);
    $savedSeriesOptions[$savedDetails['series_name']] = true;
}
$savedSeriesOptions = array_keys($savedSeriesOptions);
natcasesort($savedSeriesOptions);
$savedSeriesOptions = array_values($savedSeriesOptions);

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="container saved-page-shell account-activity-shell">
    <div class="page-head saved-page-head">
        <div>
            <h1>Saved List</h1>
            <p>Prices and stock are always up to date.</p>
        </div>
        <?php if ($savedCount > 0): ?>
            <a href="index.php" id="savedBrowsePill" class="btn btn-secondary saved-browse-pill">Browse products</a>
        <?php endif; ?>
    </div>
    <?php if ($savedCartFlash !== null): ?>
        <?= alertBox($savedCartFlash['type'], $savedCartFlash['message']) ?>
    <?php endif; ?>
    <?php if ($pageError !== ''): ?>
        <div class="saved-page-error"><?= alertBox('error', $pageError) ?></div>
    <?php else: ?>
        <div class="saved-page" id="savedPage" data-count="<?= $savedCount ?>">
            <?php if ($savedRemovedNotice === 'Removed from saved list' && $savedUndo !== null): ?>
                <?php
                    $undoPillMessage = 'Removed from saved list';
                    $undoPillEndpoint = 'saved.php';
                    $undoPillReturnTo = 'saved.php';
                    require __DIR__ . '/includes/undo-pill.php';
                ?>
            <?php endif; ?>

            <div class="saved-toolbar"<?= $savedCount === 0 ? ' hidden' : '' ?>>
                <p class="saved-count" id="savedCount" aria-live="polite"><?= $savedCount ?> saved product<?= $savedCount === 1 ? '' : 's' ?></p>
                <div class="saved-toolbar-controls">
                    <div class="saved-control">
                        <label class="filter-label" for="savedSeriesFilter">Series</label>
                        <select id="savedSeriesFilter" name="series">
                            <option value="all">All series</option>
                            <?php foreach ($savedSeriesOptions as $seriesOption): ?>
                                <option value="<?= htmlspecialchars($seriesOption, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($seriesOption) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="saved-control">
                        <label class="filter-label" for="savedSort">Sort</label>
                        <select id="savedSort" name="sort">
                            <option value="newest">Newest</option>
                            <option value="price_asc">Price: low to high</option>
                            <option value="price_desc">Price: high to low</option>
                        </select>
                    </div>
                </div>
                <form method="POST" action="cart.php" class="saved-add-all-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_saved_products">
                    <button type="submit" class="btn btn-primary account-aqua-cta">
                        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
                        Add all available to cart
                    </button>
                </form>
            </div>

            <div class="saved-filter-empty" id="savedFilterEmpty" hidden role="status">
                <p>No saved products match these filters.</p>
                <button type="button" class="btn btn-secondary btn-sm" id="savedClearFilters">Clear filters</button>
            </div>

            <div class="card empty-state saved-empty account-empty-state" id="savedEmpty"<?= $savedCount > 0 ? ' hidden' : '' ?>>
                <div class="account-empty-mascot" aria-hidden="true">
                    <img class="account-empty-light" src="../assets/account-activity/empty-saved-list-light.webp" alt="" width="768" height="768">
                    <img class="account-empty-dark" src="../assets/account-activity/empty-saved-list-dark.webp" alt="" width="768" height="768">
                </div>
                <h3>Your saved list is empty</h3>
                <p>Save a figure to keep it here for later.</p>
                <a href="index.php" class="btn btn-primary"><i class="fa-solid fa-store" aria-hidden="true"></i> Browse products</a>
            </div>

            <?php if ($savedCount > 0): ?>
                <ul class="product-grid saved-grid" id="savedGrid" aria-label="Saved products">
                    <?php foreach ($savedProducts as $item): ?>
                        <?php
                            $isActive = $item['status'] === 'active';
                            $savedDetails = savedProductDisplayDetails($item);
                            $product = $item;
                            $productCardOptions = [
                                'saved' => true,
                                'active' => $isActive,
                                'series_name' => $savedDetails['series_name'],
                                'saved_at' => $item['saved_at'] ?? '',
                                'saved_id' => $item['saved_id'] ?? 0,
                            ];
                        ?>
                        <?php include __DIR__ . '/includes/product-card.php'; ?>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
