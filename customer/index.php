<?php
require_once __DIR__ . '/../config/db.php';

$db = getDB();

$contactSuccess = $_SESSION['contact_flash_success'] ?? '';
$contactError = $_SESSION['contact_flash_error'] ?? '';
unset($_SESSION['contact_flash_success'], $_SESSION['contact_flash_error']);

$contactFormState = takeFormState('contact');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_contact') {
    $returnToMessages = ($_POST['return'] ?? '') === 'messages.php';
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
                $newTicketId = saveSupportMessage($values, $userId);
                $_SESSION['contact_flash_success'] = 'Your message has been sent successfully.';
                if ($returnToMessages) {
                    $_SESSION['support_flash_success'] = 'Message sent. Ticket #' . $newTicketId . ' was created.';
                    unset($_SESSION['contact_flash_success']);
                }
            } catch (Exception $e) {
                setFormState('contact', [], $values);
                safeErrorMessage($e, 'Contact form save failed');
                $_SESSION['contact_flash_error'] = "We couldn't send your message right now. Please try again later.";
            }
        }
    }

    if ($returnToMessages) {
        if (!empty($_SESSION['contact_flash_error'])) {
            $_SESSION['support_flash_error'] = $_SESSION['contact_flash_error'];
            unset($_SESSION['contact_flash_error']);
        }
        header("Location: messages.php", true, 303);
        exit;
    }

    header("Location: index.php", true, 303);
    exit;
}

$catStmt = $db->query("SELECT * FROM categories WHERE status = 'active' ORDER BY LOWER(name) ASC");
$categories = $catStmt->fetchAll();
$seriesLabels = [
    '@Work Series' => '@Work',
    'Bath Series' => 'Bath',
    'Bed Series' => 'Bed',
    'Birthday Series' => 'Birthday',
    'Bundle Series' => 'Bundle',
    'Construction Series' => 'Construction',
    'Dressing Series' => 'Dressing',
    'Exercising Series' => 'Exercising',
];
$seriesOptions = [];
foreach ($categories as $category) {
    if (isset($seriesLabels[$category['name']])) {
        $seriesOptions[(int)$category['id']] = $seriesLabels[$category['name']];
    }
}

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

$rawCategory = $_GET['category'] ?? '';
$selectedCategory = 0;
if (is_string($rawCategory) && $rawCategory !== '' && $rawCategory !== '0') {
    if (ctype_digit($rawCategory) && isset($seriesOptions[(int)$rawCategory])) {
        $selectedCategory = (int)$rawCategory;
    } else {
        $filterNotice = 'The selected series is not available, so all series are shown.';
    }
}

$rawSort = $_GET['sort'] ?? $_GET['price_sort'] ?? 'popular';
$sort = (is_string($rawSort) && in_array($rawSort, ['', 'popular', 'latest', 'low_high', 'high_low'], true))
    ? ($rawSort === '' ? 'popular' : $rawSort)
    : 'popular';
if ($sort !== $rawSort && !($rawSort === '' && $sort === 'popular')) {
    $filterNotice = 'The selected sort option was invalid and has been reset.';
}

$sql = "SELECT p.*, c.name AS category_name,
        (SELECT SUM(single.price)
         FROM products single
         INNER JOIN categories single_category ON single.category_id = single_category.id
         WHERE single_category.name = TRIM(REPLACE(p.name, ' Bundle Series', ''))) AS singles_total,
        (SELECT COALESCE(SUM(oi.quantity), 0)
         FROM order_items oi
         INNER JOIN orders o ON o.id = oi.order_id
         WHERE oi.product_id = p.id AND o.status <> 'cancelled') AS popularity
        FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.status = 'active'";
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

if ($sort === 'low_high') {
    $sql .= " ORDER BY p.price ASC, p.created_at DESC";
} elseif ($sort === 'high_low') {
    $sql .= " ORDER BY p.price DESC, p.created_at DESC";
} elseif ($sort === 'latest') {
    $sql .= " ORDER BY p.created_at DESC";
} else {
    $sql .= " ORDER BY popularity DESC, p.created_at DESC";
}

$stmt = $db->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<div class="container catalog-page">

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

    <header class="catalog-heading">
        <h1>All SMISKI figures</h1>
        <p id="productCount" role="status">Showing <?= count($products) ?> product<?= count($products) === 1 ? '' : 's' ?>.</p>
    </header>

    <form method="GET" action="index.php" class="catalog-filters" id="productFilters">
        <div class="filter-field filter-search">
            <span class="filter-label filter-label-spacer" aria-hidden="true"></span>
            <div class="field-search">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="productSearch" name="search" maxlength="100" value="<?= htmlspecialchars($search) ?>" placeholder="Search figures" aria-label="Search figures" class="input">
            </div>
        </div>

        <div class="filter-field">
            <label class="filter-label" for="productSeries">Series</label>
            <select name="category" id="productSeries" class="select">
                <option value="">All series</option>
                <?php foreach ($seriesOptions as $categoryId => $seriesLabel): ?>
                    <option value="<?= $categoryId ?>" <?= $selectedCategory === $categoryId ? 'selected' : '' ?>>
                        <?= htmlspecialchars($seriesLabel) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="filter-field">
            <label class="filter-label" for="productSort">Sort by</label>
            <select name="sort" id="productSort" class="select">
                <option value="popular" <?= $sort === 'popular' ? 'selected' : '' ?>>Popular</option>
                <option value="latest" <?= $sort === 'latest' ? 'selected' : '' ?>>Latest arrival</option>
                <option value="low_high" <?= $sort === 'low_high' ? 'selected' : '' ?>>Price: Low to high</option>
                <option value="high_low" <?= $sort === 'high_low' ? 'selected' : '' ?>>Price: High to low</option>
            </select>
        </div>
    </form>

    <p id="filterError" class="filter-error" role="alert" hidden></p>

    <div id="productResults" class="product-results" aria-busy="false">
        <?php if (empty($products)): ?>
            <div class="card empty-state">
                <div class="es-icon"><i class="fa-solid fa-box-open"></i></div>
                <h3>No products found</h3>
                <p>Try changing your search terms or series.</p>
                <a href="index.php" class="btn btn-primary clear-filters">Clear filters</a>
            </div>
        <?php else: ?>
            <div class="product-grid">
            <?php foreach ($products as $product): ?>
                <?php
                    $isBundle = strtolower(trim((string)($product['category_name'] ?? ''))) === 'bundle series'
                        || preg_match('/\s+Bundle Series$/i', (string)($product['name'] ?? '')) === 1;

                    $availabilityState = smisProductAvailabilityState($product);
                    $canPurchase = smisProductIsPurchasable($product);
                    $isImageDimmed = in_array($availabilityState, ['out_of_stock', 'restocking'], true);
                    $seriesName = $isBundle
                        ? preg_replace('/\s+Bundle Series$/i', '', (string)$product['name'])
                        : (string)($product['category_name'] ?? 'General');
                    $cardTitle = smisProductCardTitle($product, $seriesName, $isBundle);
                    $bundleFigureCount = 6;
                    $bundleEachPrice = (float)$product['price'] / $bundleFigureCount;
                    $bundleSavings = $isBundle ? (float)($product['singles_total'] ?? 0) - (float)$product['price'] : 0;
                ?>
                <article class="product-card<?= $isImageDimmed ? ' is-image-dimmed' : '' ?><?= $isBundle ? ' is-bundle' : '' ?>">
                    <div class="pedestal">
                        <?php if (!empty($product['image'])): ?>
                            <img src="../<?= htmlspecialchars($product['image']) ?>" alt="" class="product-img" loading="lazy">
                        <?php else: ?>
                            <i class="fa-solid fa-box-open ph-icon" aria-hidden="true"></i>
                        <?php endif; ?>
                        <?= renderProductAvailabilityTag($product) ?>
                    </div>
                    <?= renderSaveButton($product) ?>

                    <div class="pc-body">
                        <div class="pc-copy">
                            <span class="pc-eyebrow"><?= htmlspecialchars($seriesName) ?><?= $isBundle ? ' · 6 figures' : '' ?></span>
                            <h4><a href="product.php?id=<?= (int)$product['id'] ?>" aria-label="<?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($cardTitle) ?></a></h4>
                        </div>

                        <div class="pc-bottom">
                            <div class="pc-price-row">
                                <div class="pc-pricing">
                                    <span class="price">₱<?= number_format((float)$product['price'], 2) ?></span>
                                    <?php if ($isBundle): ?>
                                        <span class="pc-price-secondary">
                                            <span class="pc-per-figure">₱<?= number_format($bundleEachPrice, 2) ?> each</span>
                                            <?php if ($bundleSavings > 0): ?><span class="pc-savings">Save ₱<?= number_format($bundleSavings, 2) ?></span><?php endif; ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="pc-price-secondary pc-price-placeholder" aria-hidden="true">&nbsp;</span>
                                    <?php endif; ?>
                                </div>
                                <?php if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()): ?>
                                    <button type="button" class="cart-icon-btn" disabled aria-disabled="true" aria-label="Cart disabled in Admin mode">
                                        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="cart-icon-btn" aria-label="Add <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?> to cart" <?= !$canPurchase ? 'disabled aria-disabled="true"' : '' ?> onclick='addToCart(<?= (int)$product['id'] ?>, <?= htmlspecialchars(json_encode($product['name']), ENT_QUOTES, 'UTF-8') ?>, this)'>
                                        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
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

</div>

<script src="../assets/js/product-filters.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/product-filters.js') ?>"></script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
