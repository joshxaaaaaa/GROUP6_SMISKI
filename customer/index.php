<?php
require_once __DIR__ . '/../config/db.php';

$db = getDB();

$contactSuccess = $_SESSION['contact_flash_success'] ?? '';
$contactError = $_SESSION['contact_flash_error'] ?? '';
unset($_SESSION['contact_flash_success'], $_SESSION['contact_flash_error']);

$contactFormState = takeFormState('contact');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_contact') {
    if (isAdminLoggedIn()) {
        $_SESSION['contact_flash_error'] = MSG_UNAUTHORIZED . ' The contact form is disabled in Admin mode.';
    } else {
        $isRegisteredCustomer = isCustomerLoggedIn() && !isAdminLoggedIn();
        $accountEmail = $isRegisteredCustomer ? ($_SESSION['user_email'] ?? null) : null;
        [$values, $errors] = validateSupportMessage($_POST, $accountEmail);

        if ($errors) {
            setFormState('contact', $errors, $values);
            $_SESSION['contact_flash_error'] = 'Your message was not sent. ' . MSG_FORM_ERRORS;
        } elseif (isMessageRateLimited($values['email'])) {
            setFormState('contact', [], $values);
            $_SESSION['contact_flash_error'] = MSG_RATE_LIMITED;
        } elseif (!consumeFormToken('contact_form', $_POST['form_token'] ?? '')) {
            $_SESSION['contact_flash_error'] = MSG_DUPLICATE;
        } else {
            try {
                $userId = $isRegisteredCustomer ? (int)$_SESSION['user_id'] : null;
                saveSupportMessage($values, $userId);
                $_SESSION['contact_flash_success'] = 'Your message has been sent successfully.';
            } catch (Exception $e) {
                setFormState('contact', [], $values);
                safeErrorMessage($e, 'Contact form save failed');
                $_SESSION['contact_flash_error'] = "We couldn't send your message right now. Please try again later.";
            }
        }
    }

    header("Location: index.php", true, 303);
    exit;
}

$catStmt = $db->query("SELECT * FROM categories WHERE status = 'active' ORDER BY LOWER(name) ASC");
$categories = $catStmt->fetchAll();

$filterNotice = '';
$rawSearch = $_GET['search'] ?? '';
$search = is_string($rawSearch) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $rawSearch)) : '';
if (!is_string($rawSearch) || !mb_check_encoding($search, 'UTF-8')) {
    $search = '';
    $filterNotice = 'Your search could not be processed. Please try a different keyword.';
} elseif (mb_strlen($search, 'UTF-8') > 100) {
    $search = mb_substr($search, 0, 100, 'UTF-8');
    $filterNotice = 'Search keywords are limited to 100 characters, so your search was shortened.';
}

$validCategoryIds = array_map('intval', array_column($categories, 'id'));
$rawCategory = $_GET['category'] ?? '';
$selectedCategory = 0;
if (is_string($rawCategory) && $rawCategory !== '' && $rawCategory !== '0') {
    if (ctype_digit($rawCategory) && in_array((int)$rawCategory, $validCategoryIds, true)) {
        $selectedCategory = (int)$rawCategory;
    } else {
        $filterNotice = 'The selected category does not exist, so all categories are shown.';
    }
}

$rawPriceSort = $_GET['price_sort'] ?? '';
$priceSort = (is_string($rawPriceSort) && in_array($rawPriceSort, ['', 'low_high', 'high_low'], true)) ? $rawPriceSort : '';
$rawStockStatus = $_GET['stock_status'] ?? '';
$stockStatus = (is_string($rawStockStatus) && in_array($rawStockStatus, ['', 'in_stock', 'out_of_stock'], true)) ? $rawStockStatus : '';
if ($priceSort !== $rawPriceSort || $stockStatus !== $rawStockStatus) {
    $filterNotice = 'Some filter options were invalid and have been reset.';
}

$sql = "SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.status = 'active'";
$params = [];

if (!empty($search)) {
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $sql .= " AND (p.name LIKE ? OR p.description LIKE ?)";
    $params[] = $like;
    $params[] = $like;
}

if ($selectedCategory > 0) {
    $sql .= " AND p.category_id = ?";
    $params[] = $selectedCategory;
}

if ($stockStatus === 'in_stock') {
    $sql .= " AND p.stock_quantity > 0";
} elseif ($stockStatus === 'out_of_stock') {
    $sql .= " AND p.stock_quantity <= 0";
}

if ($priceSort === 'low_high') {
    $sql .= " ORDER BY p.price ASC";
} elseif ($priceSort === 'high_low') {
    $sql .= " ORDER BY p.price DESC";
} else {
    $sql .= " ORDER BY p.created_at DESC";
}

$stmt = $db->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<?php
    $pillHref = function ($catId) {
        $q = [
            'search'       => $_GET['search'] ?? '',
            'category'     => $catId ?: '',
            'price_sort'   => $_GET['price_sort'] ?? '',
            'stock_status' => $_GET['stock_status'] ?? '',
        ];
        $q = array_filter($q, function ($v) { return $v !== '' && $v !== null; });
        return 'index.php' . ($q ? '?' . http_build_query($q) : '');
    };
    $hasFilters = (!empty($search) || $selectedCategory > 0 || !empty($priceSort) || !empty($stockStatus));
?>
<div class="container">

    <?php if ($contactSuccess): ?>
        <div class="alert alert-success" role="status">
            <i class="fa-solid fa-circle-check"></i>
            <div>
                <?= htmlspecialchars($contactSuccess) ?>
                <?php if (isCustomerLoggedIn() && !isAdminLoggedIn()): ?>
                    <a href="messages.php">View your replies in My Messages.</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($contactError): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i>
            <div><?= htmlspecialchars($contactError) ?></div>
        </div>
    <?php endif; ?>

    <?= alertBox('info', $filterNotice) ?>

    <div class="page-head">
        <div>
            <h1>All figures</h1>
            <p>Showing <?= count($products) ?> item<?= count($products) === 1 ? '' : 's' ?><?= $selectedCategory > 0 ? ' in this series' : '' ?>.</p>
        </div>
    </div>

    <nav class="pill-row" aria-label="Filter by series">
        <a href="<?= htmlspecialchars($pillHref(0)) ?>" class="pill <?= $selectedCategory === 0 ? 'active' : '' ?>">All series</a>
        <?php foreach ($categories as $cat): ?>
            <a href="<?= htmlspecialchars($pillHref($cat['id'])) ?>" class="pill <?= $selectedCategory == $cat['id'] ? 'active' : '' ?>"><?= htmlspecialchars($cat['name']) ?></a>
        <?php endforeach; ?>
    </nav>

    <form method="GET" action="index.php" class="card toolbar" style="margin: .5rem 0 1.75rem;">
        <div class="field-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" name="search" maxlength="100" value="<?= htmlspecialchars($search) ?>" placeholder="Search product name..." class="input" aria-label="Search products">
        </div>

        <select name="category" class="select" aria-label="Series">
            <option value="">All Categories (A-Z)</option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?= $cat['id'] ?>" <?= $selectedCategory == $cat['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($cat['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <select name="price_sort" class="select" aria-label="Sort by price">
            <option value="">Sort by Price</option>
            <option value="low_high" <?= $priceSort === 'low_high' ? 'selected' : '' ?>>Price: Lowest to Highest</option>
            <option value="high_low" <?= $priceSort === 'high_low' ? 'selected' : '' ?>>Price: Highest to Lowest</option>
        </select>

        <select name="stock_status" class="select" aria-label="Stock status">
            <option value="">All Stock Status</option>
            <option value="in_stock" <?= $stockStatus === 'in_stock' ? 'selected' : '' ?>>In Stock Only</option>
            <option value="out_of_stock" <?= $stockStatus === 'out_of_stock' ? 'selected' : '' ?>>Out of Stock</option>
        </select>

        <button type="submit" class="btn btn-dark"><i class="fa-solid fa-filter"></i> Apply</button>
        <?php if ($hasFilters): ?>
            <a href="index.php" class="btn btn-ghost"><i class="fa-solid fa-rotate-left"></i> Reset</a>
        <?php endif; ?>
    </form>

    <?php if (empty($products)): ?>
        <div class="card empty-state">
            <div class="es-icon"><i class="fa-solid fa-box-open"></i></div>
            <h3>No products found</h3>
            <p>Try changing your search terms or filter options.</p>
            <a href="index.php" class="btn btn-primary">Clear filters</a>
        </div>
    <?php else: ?>
        <div class="product-grid">
            <?php foreach ($products as $product): ?>
                <?php
                    $isBundle = (
                        isset($product['category_name']) && (
                            stripos($product['category_name'], 'Bundle') !== false ||
                            stripos($product['category_name'], 'Set') !== false
                        )
                    ) || (
                        isset($product['name']) && (
                            stripos($product['name'], 'Bundle') !== false ||
                            stripos($product['name'], 'Set') !== false
                        )
                    );

                    $stockQty = (int)$product['stock_quantity'];
                    if ($stockQty <= 0)      { $stockClass = 'out'; $stockLabel = 'Sold out'; }
                    elseif ($stockQty <= 5)  { $stockClass = 'low'; $stockLabel = 'Low stock · ' . $stockQty . ' left'; }
                    else                     { $stockClass = 'in';  $stockLabel = 'In stock'; }
                ?>
                <article class="product-card <?= $stockQty <= 0 ? 'is-soldout' : '' ?>">
                    <a href="product.php?id=<?= $product['id'] ?>" class="pedestal" aria-label="<?= htmlspecialchars($product['name']) ?>">
                        <?php if (!empty($product['image'])): ?>
                            <img src="../<?= htmlspecialchars($product['image']) ?>" alt="<?= htmlspecialchars($product['name']) ?>" class="product-img">
                        <?php else: ?>
                            <i class="fa-solid fa-box-open ph-icon"></i>
                        <?php endif; ?>
                    </a>
                    <?= renderSaveButton($product) ?>

                    <div class="pc-body">
                        <div class="pc-top">
                            <span class="tag"><?= htmlspecialchars($product['category_name'] ?? 'General') ?></span>
                            <?php if ($isBundle): ?><span class="faint" style="font-size:.74rem;font-weight:600;"><i class="fa-solid fa-layer-group"></i> Bundle</span><?php endif; ?>
                        </div>

                        <h4><a href="product.php?id=<?= $product['id'] ?>"><?= htmlspecialchars($product['name']) ?></a></h4>

                        <p class="pc-desc"><?= htmlspecialchars($product['description'] ?? '') ?></p>

                        <div class="pc-bottom">
                            <div class="pc-price-row">
                                <span class="price">₱<?= number_format($product['price'], 2) ?></span>
                                <span class="badge-stock <?= $stockClass ?>"><?= $stockLabel ?></span>
                            </div>

                            <div class="pc-actions">
                                <a href="product.php?id=<?= $product['id'] ?>" class="btn btn-secondary">Details</a>
                                <?php if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()): ?>
                                    <button disabled class="btn btn-secondary" title="Cart disabled in Admin mode">
                                        <i class="fa-solid fa-ban"></i> Cart
                                    </button>
                                <?php elseif ($stockQty <= 0): ?>
                                    <button type="button" disabled class="btn btn-secondary" title="This figure is sold out">Sold out</button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-primary" onclick="addToCart(<?= $product['id'] ?>, '<?= htmlspecialchars(addslashes($product['name'])) ?>')">
                                        <i class="fa-solid fa-cart-plus"></i> Add
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
