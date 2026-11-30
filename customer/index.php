<?php
require_once __DIR__ . '/../config/db.php';

$db = getDB();

// Flash messages from the Contact Us form (Post/Redirect/Get)
$contactSuccess = $_SESSION['contact_flash_success'] ?? '';
$contactError = $_SESSION['contact_flash_error'] ?? '';
unset($_SESSION['contact_flash_success'], $_SESSION['contact_flash_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_contact') {
    $name = sanitize($_POST['name'] ?? '');
    $email = sanitize($_POST['email'] ?? '');
    $subject = sanitize($_POST['subject'] ?? '');
    $message = sanitize($_POST['message'] ?? '');

    if (isAdminLoggedIn()) {
        $_SESSION['contact_flash_error'] = 'The contact form is disabled in Admin mode.';
    } elseif (empty($name) || empty($email) || empty($subject) || empty($message)) {
        $_SESSION['contact_flash_error'] = 'Please fill in all fields of the Contact Us form.';
    } elseif (!filter_var(html_entity_decode($email, ENT_QUOTES, 'UTF-8'), FILTER_VALIDATE_EMAIL)) {
        $_SESSION['contact_flash_error'] = 'Please enter a valid email address.';
    } elseif (!consumeFormToken('contact_form', $_POST['form_token'] ?? '')) {
        // Same form submitted again (refresh / double click): don't save a duplicate
        $_SESSION['contact_flash_error'] = 'This message was already submitted.';
    } else {
        $userId = $_SESSION['user_id'] ?? null;
        try {
            try {
                $stmt = $db->prepare("INSERT INTO contact_messages (user_id, name, email, subject, message) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$userId, $name, $email, $subject, $message]);
            } catch (Exception $e) {
                $stmt = $db->prepare("INSERT INTO contact_messages (name, email, subject, message) VALUES (?, ?, ?, ?)");
                $stmt->execute([$name, $email, $subject, $message]);
            }
            $_SESSION['contact_flash_success'] = 'Thank you! Your message has been sent successfully. <a href="messages.php" style="color:#064e3b; font-weight:700; text-decoration:underline; text-shadow: 0 0 6px rgba(74,222,128,0.5);">Click here to track support replies</a>.';
        } catch (Exception $e) {
            $_SESSION['contact_flash_error'] = 'Failed to send your message. Please try again.';
        }
    }

    // Redirect so refreshing the page does not resubmit the form
    header("Location: index.php");
    exit;
}

// Categories sorted strictly A-Z (Case-insensitive using LOWER)
$catStmt = $db->query("SELECT * FROM categories WHERE status = 'active' ORDER BY LOWER(name) ASC");
$categories = $catStmt->fetchAll();

$search = sanitize($_GET['search'] ?? '');
$selectedCategory = intval($_GET['category'] ?? 0);
$priceSort = sanitize($_GET['price_sort'] ?? '');
$stockStatus = sanitize($_GET['stock_status'] ?? '');

$sql = "SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.status = 'active'";
$params = [];

if (!empty($search)) {
    $sql .= " AND (p.name LIKE ? OR p.description LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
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

// Price Sorting (Lowest to Highest / Highest to Lowest)
if ($priceSort === 'low_high') {
    $sql .= " ORDER BY p.price ASC";
} elseif ($priceSort === 'high_low') {
    $sql .= " ORDER BY p.price DESC";
} else {
    $sql .= " ORDER BY p.created_at DESC"; // Default fallback sorting
}

$stmt = $db->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<?php
    // Presentation-only: build pill links that keep the other active filters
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
            <div><?= $contactSuccess ?></div>
        </div>
    <?php endif; ?>

    <?php if ($contactError): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i>
            <div><?= htmlspecialchars($contactError) ?></div>
        </div>
    <?php endif; ?>

    <div class="page-head">
        <div>
            <h1>All figures</h1>
            <p>Showing <?= count($products) ?> item<?= count($products) === 1 ? '' : 's' ?><?= $selectedCategory > 0 ? ' in this series' : '' ?>.</p>
        </div>
    </div>

    <!-- SERIES FILTER PILLS -->
    <nav class="pill-row" aria-label="Filter by series">
        <a href="<?= htmlspecialchars($pillHref(0)) ?>" class="pill <?= $selectedCategory === 0 ? 'active' : '' ?>">All series</a>
        <?php foreach ($categories as $cat): ?>
            <a href="<?= htmlspecialchars($pillHref($cat['id'])) ?>" class="pill <?= $selectedCategory == $cat['id'] ? 'active' : '' ?>"><?= htmlspecialchars($cat['name']) ?></a>
        <?php endforeach; ?>
    </nav>

    <!-- FILTER BAR -->
    <form method="GET" action="index.php" class="card toolbar" style="margin: .5rem 0 1.75rem;">
        <div class="field-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Search product name..." class="input" aria-label="Search products">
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

    <!-- PRODUCTS GRID -->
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

                    // Presentation-only stock label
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

                    <div class="pc-body">
                        <div class="pc-top">
                            <span class="tag"><?= htmlspecialchars($product['category_name'] ?? 'General') ?></span>
                            <?php if ($isBundle): ?><span class="faint" style="font-size:.74rem;font-weight:600;"><i class="fa-solid fa-layer-group"></i> Bundle</span><?php endif; ?>
                        </div>

                        <h4><a href="product.php?id=<?= $product['id'] ?>"><?= htmlspecialchars($product['name']) ?></a></h4>

                        <p class="pc-desc"><?= htmlspecialchars($product['description']) ?></p>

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
