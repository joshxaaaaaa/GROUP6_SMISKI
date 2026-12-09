<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

requireAdminAccess();

$db = getDB();
$message = getFlash('success');
$error = getFlash('error');
$addErrors = [];  $addOld = null;
$editErrors = []; $editOld = null;

function validateProductInput(PDO $db, Validator $v, $productId = null) {
    $values = [
        'name'           => $v->text('name', ['required' => true, 'min' => 2, 'max' => 200]),
        'category_id'    => $v->int('category_id', ['min' => 1, 'message' => MSG_INVALID_CHOICE, 'minMessage' => MSG_INVALID_CHOICE]),
        'price'          => $v->money('price', ['min' => 0.01, 'max' => 1000000,
                                'minMessage' => 'Price must be greater than zero.',
                                'negativeMessage' => 'Price cannot be negative.',
                                'maxMessage' => 'Price must not exceed ₱1,000,000.00.']),
        'stock_quantity' => $v->int('stock_quantity', ['min' => 0, 'max' => 100000,
                                'message' => 'Please enter a whole number for the stock quantity.',
                                'minMessage' => 'Stock quantity cannot be negative.',
                                'maxMessage' => 'Stock quantity must not exceed 100,000.']),
        'availability_override' => $v->choice('availability_override', ['pre_order', 'restocking'], [
                                'required' => false,
                                'message' => MSG_INVALID_CHOICE,
                            ]),
        'description'    => $v->message('description', ['required' => false, 'max' => 2000]),
    ];

    if ($values['category_id'] !== null) {
        $cat = $db->prepare("SELECT id FROM categories WHERE id = ?");
        $cat->execute([$values['category_id']]);
        if (!$cat->fetch()) {
            $v->addError('category_id', MSG_INVALID_CHOICE);
        }
    }

    if (!$v->hasError('name') && $values['category_id'] !== null) {
        $dup = $db->prepare("SELECT id FROM products WHERE LOWER(name) = LOWER(?) AND category_id = ? AND id <> ?");
        $dup->execute([$values['name'], $values['category_id'], $productId ?? 0]);
        if ($dup->fetch()) {
            $v->addError('name', 'A product with this name already exists in this category.');
        }
    }

    $image = checkImageUpload('product_image', allowedImageTypes(true));
    if ($image['error'] !== null) {
        $v->addError('product_image', $image['error']);
    }
    return [$values, $v->errors(), $image];
}

function handleCategoryAction(PDO $db, Validator $v, string $action) {
    $back = function (string $type, string $text, array $state = []) {
        $_SESSION['category_form'] = $state + ['open' => true, 'type' => $type, 'message' => $text];
        redirectTo('inventory.php');
    };

    $category = null;
    if ($action !== 'category_add') {
        $id = $v->id('category_id');
        if ($id === null) {
            abortRequest(400, MSG_INVALID_OPERATION, 'inventory.php');
        }
        $find = $db->prepare("SELECT c.id, c.name, c.status, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count FROM categories c WHERE c.id = ?");
        $find->execute([$id]);
        $category = $find->fetch();
        if (!$category) {
            $back('error', 'This category no longer exists.');
        }
    }

    if ($action === 'category_add' || $action === 'category_rename') {
        $name = $v->text('category_name', ['required' => true, 'min' => 2, 'max' => 100,
            'emptyMessage' => 'Please enter a category name.',
            'minMessage' => 'Category name must be at least 2 characters.',
            'maxMessage' => 'Category name must not exceed 100 characters.']);
        if (!$v->hasError('category_name')) {
            $dup = $db->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER(?) AND id <> ?");
            $dup->execute([$name, $category['id'] ?? 0]);
            if ($dup->fetch()) {
                $v->addError('category_name', 'A category with this name already exists.');
            }
        }
        if ($v->hasError('category_name')) {
            $back('error', ($action === 'category_add' ? 'Category not added. ' : 'Category not renamed. ') . $v->errors()['category_name'],
                ['field' => $action === 'category_add' ? 'new' : (int)$category['id'], 'value' => (string)($_POST['category_name'] ?? '')]);
        }
        try {
            if ($action === 'category_add') {
                $db->prepare("INSERT INTO categories (name, status) VALUES (?, 'active')")->execute([$name]);
                logActivity($_SESSION['user_id'], 'CATEGORY_ADDED', 'Added category: ' . $name);
                $back('success', 'Category "' . $name . '" added. You can now choose it for products.');
            }
            $db->prepare("UPDATE categories SET name = ? WHERE id = ?")->execute([$name, $category['id']]);
            logActivity($_SESSION['user_id'], 'CATEGORY_UPDATED', 'Renamed category ID ' . $category['id'] . ' from "' . $category['name'] . '" to "' . $name . '"');
            $back('success', 'Category renamed to "' . $name . '".');
        } catch (Exception $e) {
            $back('error', 'Category not saved. ' . safeErrorMessage($e, 'Category save failed'));
        }
    }

    if ($action === 'category_status') {
        $newStatus = $v->choice('status', ['active', 'inactive'], ['message' => MSG_INVALID_OPERATION]);
        if ($newStatus === null) {
            abortRequest(400, MSG_INVALID_OPERATION, 'inventory.php');
        }
        try {
            $db->prepare("UPDATE categories SET status = ? WHERE id = ?")->execute([$newStatus, $category['id']]);
            logActivity($_SESSION['user_id'], $newStatus === 'active' ? 'CATEGORY_ACTIVATED' : 'CATEGORY_DEACTIVATED',
                ($newStatus === 'active' ? 'Activated' : 'Deactivated') . ' category ID ' . $category['id'] . ': ' . $category['name']);
            $back('success', $newStatus === 'active'
                ? 'Category "' . $category['name'] . '" is active and listed in the store again.'
                : 'Category "' . $category['name'] . '" is deactivated and no longer listed in the store. Its products keep their own status.');
        } catch (Exception $e) {
            $back('error', 'Category status not changed. ' . safeErrorMessage($e, 'Category status change failed'));
        }
    }

    if ($action === 'category_delete') {
        if ((int)$category['product_count'] > 0) {
            $back('error', 'Category "' . $category['name'] . '" still has ' . (int)$category['product_count'] . ' product(s). Move them to another category first, or deactivate the category instead.');
        }
        try {
            $db->prepare("DELETE FROM categories WHERE id = ?")->execute([$category['id']]);
            logActivity($_SESSION['user_id'], 'CATEGORY_DELETED', 'Deleted category ID ' . $category['id'] . ': ' . $category['name']);
            $back('success', 'Category "' . $category['name'] . '" deleted.');
        } catch (Exception $e) {
            $back('error', 'Category not deleted. ' . safeErrorMessage($e, 'Category delete failed'));
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $action = $v->choice('action', ['add', 'edit', 'delete', 'set_status', 'category_add', 'category_rename', 'category_status', 'category_delete'], ['message' => MSG_INVALID_OPERATION]);
    if ($action === null) {
        abortRequest(400, MSG_INVALID_OPERATION, 'inventory.php');
    }

    if (strpos($action, 'category_') === 0) {
        handleCategoryAction($db, $v, $action);
    }

    if ($action === 'add') {
        [$values, $addErrors, $image] = validateProductInput($db, $v);
        if ($addErrors) {
            $addOld = $values;
            $error = 'Product not added. ' . MSG_FORM_ERRORS;
            http_response_code(422);
        } elseif (!consumeFormToken('product_add', $_POST['form_token'] ?? '')) {
            setFlash('error', MSG_DUPLICATE . ' The product list below already includes it if it was saved.');
            redirectTo('inventory.php');
        } else {
            $imagePath = null;
            try {
                if ($image['present']) {
                    $imagePath = storeCheckedUpload($image, 'products', 'prod');
                }
                $stmt = $db->prepare("INSERT INTO products (name, description, category_id, price, stock_quantity, availability_override, image, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'active')");
                $stmt->execute([$values['name'], $values['description'], $values['category_id'], $values['price'], $values['stock_quantity'], $values['availability_override'], $imagePath]);
                logActivity($_SESSION['user_id'], 'PRODUCT_ADDED', "Added new product: " . $values['name']);
                setFlash('success', 'Product "' . $values['name'] . '" added successfully!');
                redirectTo('inventory.php');
            } catch (Exception $e) {
                deleteStoredUpload($imagePath);
                $addOld = $values;
                $error = 'Product not added. ' . safeErrorMessage($e, 'Product insert failed');
                http_response_code(500);
            }
        }
    }

    if ($action === 'edit' || $action === 'delete' || $action === 'set_status') {
        $id = $v->id('id');
        if ($id === null) {
            abortRequest(400, MSG_INVALID_OPERATION, 'inventory.php');
        }
        $find = $db->prepare("SELECT id, name, image, status FROM products WHERE id = ?");
        $find->execute([$id]);
        $existing = $find->fetch();
        if (!$existing) {
            abortRequest(404, 'This product no longer exists.', 'inventory.php');
        }
    }

    if ($action === 'set_status') {
        $newStatus = $v->choice('status', ['active', 'inactive'], ['message' => MSG_INVALID_OPERATION]);
        if ($newStatus === null) {
            abortRequest(400, MSG_INVALID_OPERATION, 'inventory.php');
        }
        if ($existing['status'] === $newStatus) {
            setFlash('success', '"' . $existing['name'] . '" is already ' . $newStatus . '.');
            redirectTo('inventory.php');
        }
        try {
            $db->prepare("UPDATE products SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
            logActivity($_SESSION['user_id'], $newStatus === 'active' ? 'PRODUCT_ACTIVATED' : 'PRODUCT_DEACTIVATED',
                ($newStatus === 'active' ? 'Activated' : 'Deactivated') . " product ID $id: " . $existing['name']);
            setFlash('success', $newStatus === 'active'
                ? '"' . $existing['name'] . '" is active and shown in the store again.'
                : '"' . $existing['name'] . '" is deactivated and hidden from the store.');
        } catch (Exception $e) {
            setFlash('error', 'Status not changed. ' . safeErrorMessage($e, 'Product status change failed'));
        }
        redirectTo('inventory.php');
    }

    if ($action === 'edit') {
        [$values, $editErrors, $image] = validateProductInput($db, $v, $id);
        $values['status'] = $v->choice('status', ['active', 'inactive']);
        $editErrors = $v->errors();
        if ($editErrors) {
            $editOld = $values + ['id' => $id];
            $error = 'Product not updated. ' . MSG_FORM_ERRORS;
            http_response_code(422);
        } else {
            $imagePath = null;
            try {
                if ($image['present']) {
                    $imagePath = storeCheckedUpload($image, 'products', 'prod');
                    $stmt = $db->prepare("UPDATE products SET name = ?, description = ?, category_id = ?, price = ?, stock_quantity = ?, availability_override = ?, status = ?, image = ? WHERE id = ?");
                    $stmt->execute([$values['name'], $values['description'], $values['category_id'], $values['price'], $values['stock_quantity'], $values['availability_override'], $values['status'], $imagePath, $id]);
                } else {
                    $stmt = $db->prepare("UPDATE products SET name = ?, description = ?, category_id = ?, price = ?, stock_quantity = ?, availability_override = ?, status = ? WHERE id = ?");
                    $stmt->execute([$values['name'], $values['description'], $values['category_id'], $values['price'], $values['stock_quantity'], $values['availability_override'], $values['status'], $id]);
                }
                logActivity($_SESSION['user_id'], 'PRODUCT_UPDATED', "Updated product ID $id: " . $values['name']);
                setFlash('success', 'Product "' . $values['name'] . '" updated successfully!');
                redirectTo('inventory.php');
            } catch (Exception $e) {
                deleteStoredUpload($imagePath);
                $editOld = $values + ['id' => $id];
                $error = 'Product not updated. ' . safeErrorMessage($e, 'Product update failed');
                http_response_code(500);
            }
        }
    }

    if ($action === 'delete') {
        try {
            $checkStmt = $db->prepare("SELECT COUNT(*) FROM order_items WHERE product_id = ?");
            $checkStmt->execute([$id]);
            if ($checkStmt->fetchColumn() > 0) {
                $stmt = $db->prepare("UPDATE products SET status = 'inactive' WHERE id = ?");
                $stmt->execute([$id]);
                logActivity($_SESSION['user_id'], 'PRODUCT_DEACTIVATED', "Deactivated product ID $id (linked to orders)");
                setFlash('success', 'Product marked as inactive because it is linked to existing order records.');
            } else {
                $stmt = $db->prepare("DELETE FROM products WHERE id = ?");
                $stmt->execute([$id]);
                logActivity($_SESSION['user_id'], 'PRODUCT_DELETED', "Deleted product ID $id");
                setFlash('success', 'Product deleted successfully!');
            }
        } catch (Exception $e) {
            setFlash('error', 'Product not deleted. ' . safeErrorMessage($e, 'Product delete failed'));
        }
        redirectTo('inventory.php');
    }
}

$productAddToken = generateFormToken('product_add');

$categories = $db->query("
    SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count
    FROM categories c
    ORDER BY c.name ASC
")->fetchAll();
$categoryForm = $_SESSION['category_form'] ?? null;
unset($_SESSION['category_form']);

$filterQ = isset($_GET['q']) && is_string($_GET['q']) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $_GET['q'])) : '';
if (mb_strlen($filterQ, 'UTF-8') > 100) {
    $filterQ = mb_substr($filterQ, 0, 100, 'UTF-8');
}
$filterCategory = isset($_GET['category']) && is_string($_GET['category']) && ctype_digit($_GET['category']) ? (int)$_GET['category'] : 0;
$filterStatus = isset($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], ['active', 'inactive'], true) ? $_GET['status'] : '';
$filtersActive = $filterQ !== '' || $filterCategory > 0 || $filterStatus !== '';

$productWhere = [];
$productParams = [];
if ($filterQ !== '') {
    $productWhere[] = "(p.name LIKE ? OR p.description LIKE ? OR CAST(p.id AS CHAR) = ?)";
    $like = '%' . addcslashes($filterQ, '%_\\') . '%';
    $productParams[] = $like;
    $productParams[] = $like;
    $productParams[] = $filterQ;
}
if ($filterCategory > 0) {
    $productWhere[] = "p.category_id = ?";
    $productParams[] = $filterCategory;
}
if ($filterStatus !== '') {
    $productWhere[] = "p.status = ?";
    $productParams[] = $filterStatus;
}
$productStmt = $db->prepare("
    SELECT p.*, c.name AS category_name
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    " . ($productWhere ? 'WHERE ' . implode(' AND ', $productWhere) : '') . "
    ORDER BY p.id DESC
");
$productStmt->execute($productParams);
$products = $productStmt->fetchAll();

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/filter-bar.php';
?>
<div class="a-head">
    <div>
        <h1>Inventory</h1>
        <p>Manage the product catalog, prices, and stock levels.</p>
    </div>
    <div class="row-actions">
        <button type="button" onclick="openCategoriesModal()" class="btn btn-secondary btn-lg">
            <i class="fa-solid fa-layer-group"></i> Categories
        </button>
        <button onclick="openAddModal()" class="btn btn-primary btn-lg">
            <i class="fa-solid fa-plus"></i> Add new product
        </button>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success" role="status"><i class="fa-solid fa-circle-check"></i> <span><?= htmlspecialchars($message) ?></span></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span></div>
<?php endif; ?>

<form method="get" action="inventory.php" class="filter-bar" role="search" aria-label="Filter products">
    <?= adminFilterSearch('invSearch', 'q', $filterQ, 'Name, description or ID') ?>
    <?= adminFilterSelect('invCategory', 'category', 'Category', array_column($categories, 'name', 'id'), $filterCategory > 0 ? $filterCategory : '', 'All categories') ?>
    <?= adminFilterSelect('invStatus', 'status', 'Status', ['active' => 'Active', 'inactive' => 'Inactive'], $filterStatus, 'All statuses') ?>
    <?= adminFilterActions('inventory.php', $filtersActive) ?>
</form>

<div class="admin-filter-results" data-admin-filter-results>
<div class="a-card flush">
    <div class="a-card-bar" data-admin-result-count><?= count($products) ?> product<?= count($products) === 1 ? '' : 's' ?> found</div>
    <div class="a-table-wrap">
        <table class="a-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Product</th>
                    <th>Category</th>
                    <th class="num">Price</th>
                    <th>Stock</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($products)): ?>
                    <tr><td colspan="7" class="empty-row"><?= $filtersActive ? 'No products match your filters.' : 'No products found in inventory.' ?></td></tr>
                <?php else: ?>
                    <?php foreach ($products as $index => $p): ?>
                        <?php
                            $sq = (int)$p['stock_quantity'];
                            $stockPill = $sq <= 0 ? 'pill-bad' : ($sq <= 10 ? 'pill-warn' : 'pill-ok');
                        ?>
                        <tr>
                            <td class="faint"><?= $p['id'] ?></td>
                            <td>
                                <div class="prod-cell">
                                    <?php if (!empty($p['image'])): ?>
                                        <img src="../<?= htmlspecialchars($p['image']) ?>" alt="<?= htmlspecialchars($p['name']) ?>" class="thumb">
                                    <?php else: ?>
                                        <div class="thumb-ph"><i class="fa-solid fa-image"></i></div>
                                    <?php endif; ?>
                                    <span class="cell-strong"><?= htmlspecialchars($p['name']) ?></span>
                                </div>
                            </td>
                            <td class="muted"><?= htmlspecialchars($p['category_name'] ?? 'General') ?></td>
                            <td class="num cell-strong">₱<?= number_format($p['price'], 2) ?></td>
                            <td>
                                <span class="status-pill <?= $stockPill ?>">
                                    <?php if ($sq <= 10): ?><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> <?php endif; ?><?= $sq ?> <?= $sq === 1 ? 'unit' : 'units' ?>
                                </span>
                            </td>
                            <td>
                                <span class="status-pill <?= $p['status'] === 'active' ? 'pill-ok' : 'pill-mute' ?>">
                                    <?= ucfirst($p['status']) ?>
                                </span>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <button onclick='openViewModal(<?= jsonAttr($p) ?>)' class="btn btn-secondary btn-sm" data-row-primary title="View product details">
                                        <i class="fa-solid fa-eye"></i> View
                                    </button>
                                    <button onclick='openEditModal(<?= jsonAttr($p) ?>)' class="btn btn-secondary btn-sm" title="Edit product">
                                        <i class="fa-solid fa-pen-to-square"></i> Edit
                                    </button>
                                    <form method="POST">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="set_status">
                                        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <?php if ($p['status'] === 'active'): ?>
                                            <input type="hidden" name="status" value="inactive">
                                            <button type="submit" class="btn btn-secondary btn-sm" title="Hide this product from the store">
                                                <i class="fa-solid fa-eye-slash"></i> Deactivate
                                            </button>
                                        <?php else: ?>
                                            <input type="hidden" name="status" value="active">
                                            <button type="submit" class="btn btn-primary btn-sm" title="Show this product in the store">
                                                <i class="fa-solid fa-circle-check"></i> Activate
                                            </button>
                                        <?php endif; ?>
                                    </form>
                                    <form method="POST" data-confirm="Are you sure you want to delete or deactivate this product?">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $p['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" title="Delete product">
                                            <i class="fa-solid fa-trash"></i> Delete
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
</div>

<div id="addModal" class="modal-overlay" style="display: none;">
    <div class="modal-card">
        <button onclick="closeAddModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Add new product</h3>
        <form id="addProductForm" method="POST" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="form_token" value="<?= htmlspecialchars($productAddToken) ?>">
            <input type="hidden" name="action" value="add">
            <div class="field">
                <label for="add_name">Product name</label>
                <input id="add_name" type="text" name="name" required minlength="2" maxlength="200" value="<?= oldValue($addOld ?? [], 'name') ?>" class="input<?= invalidClass($addErrors, 'name') ?>"<?= invalidAttr($addErrors, 'name') ?>>
                <?= fieldError($addErrors, 'name') ?>
            </div>
            <div class="field">
                <label for="add_category" class="cat-label">Category <button type="button" class="link-btn" onclick="closeAddModal(); openCategoriesModal(); document.getElementById('new_category_name').focus();"><i class="fa-solid fa-plus"></i> New category</button></label>
                <select id="add_category" name="category_id" required class="select<?= invalidClass($addErrors, 'category_id') ?>">
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= (int)($addOld['category_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['name']) ?><?= $c['status'] === 'inactive' ? ' (inactive)' : '' ?></option>
                    <?php endforeach; ?>
                </select>
                <?= fieldError($addErrors, 'category_id') ?>
            </div>
            <div class="field">
                <label for="add_image">Product image</label>
                <input id="add_image" type="file" name="product_image" accept="image/jpeg,image/png,image/gif,image/webp,image/heic,image/heif,image/avif,image/bmp,image/tiff,.heic,.heif" data-max-size="5242880" class="file-input<?= invalidClass($addErrors, 'product_image') ?>">
                <?= fieldError($addErrors, 'product_image') ?>
                <p class="hint">Accepted: JPG, PNG, GIF, WebP. Max recommended: 2MB.</p>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="add_price">Price (₱)</label>
                    <input id="add_price" type="number" step="0.01" min="0.01" max="1000000" name="price" required data-msg-min="Price must be greater than zero." data-msg-max="Price must not exceed ₱1,000,000.00." value="<?= oldValue($addOld ?? [], 'price') ?>" class="input<?= invalidClass($addErrors, 'price') ?>"<?= invalidAttr($addErrors, 'price') ?>>
                    <?= fieldError($addErrors, 'price') ?>
                </div>
                <div class="field">
                    <label for="add_stock">Stock quantity</label>
                    <input id="add_stock" type="number" step="1" min="0" max="100000" name="stock_quantity" required data-msg-min="Stock quantity cannot be negative." data-msg-number="Please enter a whole number for the stock quantity." data-msg-max="Stock quantity must not exceed 100,000." value="<?= oldValue($addOld ?? [], 'stock_quantity', '10') ?>" class="input<?= invalidClass($addErrors, 'stock_quantity') ?>"<?= invalidAttr($addErrors, 'stock_quantity') ?>>
                    <?= fieldError($addErrors, 'stock_quantity') ?>
                </div>
            </div>
            <div class="field">
                <label for="add_availability_override">Availability override</label>
                <select id="add_availability_override" name="availability_override" class="select<?= invalidClass($addErrors, 'availability_override') ?>"<?= invalidAttr($addErrors, 'availability_override') ?>>
                    <option value="" <?= oldValue($addOld ?? [], 'availability_override') === '' ? 'selected' : '' ?>>Automatic (based on stock)</option>
                    <option value="pre_order" <?= oldValue($addOld ?? [], 'availability_override') === 'pre_order' ? 'selected' : '' ?>>Pre-order</option>
                    <option value="restocking" <?= oldValue($addOld ?? [], 'availability_override') === 'restocking' ? 'selected' : '' ?>>Restocking</option>
                </select>
                <?= fieldError($addErrors, 'availability_override') ?>
            </div>
            <div class="field">
                <label for="add_desc">Description</label>
                <textarea id="add_desc" name="description" rows="3" maxlength="2000" data-counter class="textarea<?= invalidClass($addErrors, 'description') ?>"<?= invalidAttr($addErrors, 'description') ?>><?= oldValue($addOld ?? [], 'description') ?></textarea>
                <?= fieldError($addErrors, 'description') ?>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">Add product</button>
        </form>
    </div>
</div>

<div id="editModal" class="modal-overlay" style="display: none;">
    <div class="modal-card">
        <button onclick="closeEditModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Edit product</h3>
        <form id="editProductForm" method="POST" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit_id">
            <div class="field">
                <label for="edit_name">Product name</label>
                <input type="text" name="name" id="edit_name" required minlength="2" maxlength="200" class="input<?= invalidClass($editErrors, 'name') ?>"<?= invalidAttr($editErrors, 'name') ?>>
                <?= fieldError($editErrors, 'name') ?>
            </div>
            <div class="field">
                <label for="edit_category_id" class="cat-label">Category <button type="button" class="link-btn" onclick="closeEditModal(); openCategoriesModal(); document.getElementById('new_category_name').focus();"><i class="fa-solid fa-plus"></i> New category</button></label>
                <select name="category_id" id="edit_category_id" required class="select<?= invalidClass($editErrors, 'category_id') ?>">
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?><?= $c['status'] === 'inactive' ? ' (inactive)' : '' ?></option>
                    <?php endforeach; ?>
                </select>
                <?= fieldError($editErrors, 'category_id') ?>
            </div>
            <div class="field">
                <label>Product image</label>
                <div id="edit_image_preview" style="margin-bottom:.6rem;"></div>
                <input type="file" name="product_image" accept="image/jpeg,image/png,image/gif,image/webp,image/heic,image/heif,image/avif,image/bmp,image/tiff,.heic,.heif" data-max-size="5242880" class="file-input<?= invalidClass($editErrors, 'product_image') ?>">
                <?= fieldError($editErrors, 'product_image') ?>
                <p class="hint">Leave empty to keep the current image. Upload a new one to replace it.</p>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="edit_price">Price (₱)</label>
                    <input type="number" step="0.01" min="0.01" max="1000000" name="price" id="edit_price" required data-msg-min="Price must be greater than zero." data-msg-max="Price must not exceed ₱1,000,000.00." class="input<?= invalidClass($editErrors, 'price') ?>"<?= invalidAttr($editErrors, 'price') ?>>
                    <?= fieldError($editErrors, 'price') ?>
                </div>
                <div class="field">
                    <label for="edit_stock">Stock quantity</label>
                    <input type="number" step="1" min="0" max="100000" name="stock_quantity" id="edit_stock" required data-msg-min="Stock quantity cannot be negative." data-msg-number="Please enter a whole number for the stock quantity." data-msg-max="Stock quantity must not exceed 100,000." class="input<?= invalidClass($editErrors, 'stock_quantity') ?>"<?= invalidAttr($editErrors, 'stock_quantity') ?>>
                    <?= fieldError($editErrors, 'stock_quantity') ?>
                </div>
            </div>
            <div class="field">
                <label for="edit_availability_override">Availability override</label>
                <select name="availability_override" id="edit_availability_override" class="select<?= invalidClass($editErrors, 'availability_override') ?>"<?= invalidAttr($editErrors, 'availability_override') ?>>
                    <option value="">Automatic (based on stock)</option>
                    <option value="pre_order">Pre-order</option>
                    <option value="restocking">Restocking</option>
                </select>
                <?= fieldError($editErrors, 'availability_override') ?>
            </div>
            <div class="field">
                <label for="edit_status">Status</label>
                <select name="status" id="edit_status" required class="select<?= invalidClass($editErrors, 'status') ?>">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
            <div class="field">
                <label for="edit_description">Description</label>
                <textarea name="description" id="edit_description" rows="3" maxlength="2000" data-counter class="textarea<?= invalidClass($editErrors, 'description') ?>"<?= invalidAttr($editErrors, 'description') ?>></textarea>
                <?= fieldError($editErrors, 'description') ?>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">Save changes</button>
        </form>
    </div>
</div>

<div id="categoriesModal" class="modal-overlay" style="display: none;" onclick="if (event.target === this) closeCategoriesModal()">
    <div class="modal-card cat-modal">
        <button type="button" onclick="closeCategoriesModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Categories</h3>
        <p class="muted" style="margin:0 0 1rem;">Inactive categories are hidden from the store's category lists. Their products keep their own status.</p>
        <?php if (!empty($categoryForm['message'])): ?>
            <?php $catOk = ($categoryForm['type'] ?? '') === 'success'; ?>
            <div class="alert <?= $catOk ? 'alert-success' : 'alert-danger' ?>" role="<?= $catOk ? 'status' : 'alert' ?>">
                <i class="fa-solid <?= $catOk ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i> <span><?= htmlspecialchars($categoryForm['message']) ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" class="cat-add">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="category_add">
            <div class="field" style="flex:1; margin:0;">
                <label for="new_category_name">New category</label>
                <?php $newCatError = ($categoryForm['field'] ?? null) === 'new'; ?>
                <input type="text" id="new_category_name" name="category_name" required minlength="2" maxlength="100" placeholder="e.g. Bath Series"
                       value="<?= $newCatError ? htmlspecialchars($categoryForm['value'] ?? '') : '' ?>"
                       class="input<?= $newCatError ? ' is-invalid' : '' ?>"<?= $newCatError ? ' aria-invalid="true"' : '' ?>>
            </div>
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Add category</button>
        </form>

        <div class="a-table-wrap" style="margin-top:1rem;">
            <table class="a-table">
                <thead>
                    <tr><th>Name</th><th>Products</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($categories)): ?>
                        <tr><td colspan="4" class="empty-row">No categories yet. Add the first one above.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($categories as $c): ?>
                        <?php
                            $cid = (int)$c['id'];
                            $renameError = ($categoryForm['field'] ?? null) === $cid;
                            $count = (int)$c['product_count'];
                        ?>
                        <tr>
                            <td>
                                <form method="POST" class="cat-rename">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="category_rename">
                                    <input type="hidden" name="category_id" value="<?= $cid ?>">
                                    <input type="text" name="category_name" required minlength="2" maxlength="100" aria-label="Category name"
                                           value="<?= htmlspecialchars($renameError ? ($categoryForm['value'] ?? '') : $c['name']) ?>"
                                           class="input<?= $renameError ? ' is-invalid' : '' ?>"<?= $renameError ? ' aria-invalid="true"' : '' ?>>
                                    <button type="submit" class="btn btn-secondary btn-sm" title="Save the new name"><i class="fa-solid fa-floppy-disk"></i> Save</button>
                                </form>
                            </td>
                            <td class="muted"><?= $count ?></td>
                            <td>
                                <span class="status-pill <?= $c['status'] === 'active' ? 'pill-ok' : 'pill-mute' ?>"><?= ucfirst($c['status']) ?></span>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <form method="POST">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="category_status">
                                        <input type="hidden" name="category_id" value="<?= $cid ?>">
                                        <?php if ($c['status'] === 'active'): ?>
                                            <input type="hidden" name="status" value="inactive">
                                            <button type="submit" class="btn btn-secondary btn-sm"><i class="fa-solid fa-eye-slash"></i> Deactivate</button>
                                        <?php else: ?>
                                            <input type="hidden" name="status" value="active">
                                            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-circle-check"></i> Activate</button>
                                        <?php endif; ?>
                                    </form>
                                    <?php if ($count === 0): ?>
                                        <form method="POST" data-confirm="<?= htmlspecialchars('Delete the category "' . $c['name'] . '"?', ENT_QUOTES, 'UTF-8') ?>">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="category_delete">
                                            <input type="hidden" name="category_id" value="<?= $cid ?>">
                                            <button type="submit" class="btn btn-danger btn-sm" title="Delete category" aria-label="Delete category <?= htmlspecialchars($c['name']) ?>"><i class="fa-solid fa-trash"></i></button>
                                        </form>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-danger btn-sm" disabled title="Categories with products can't be deleted. Deactivate it instead." aria-label="Delete not available: category has products"><i class="fa-solid fa-trash"></i></button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<style>
.modal-card.cat-modal { max-width: 860px; }
.cat-modal .a-table td { padding-top: .5rem; padding-bottom: .5rem; }
.cat-add { display: flex; gap: .6rem; align-items: flex-end; flex-wrap: wrap; }
.cat-rename { display: flex; gap: .4rem; align-items: center; min-width: 260px; }
.cat-label { display: flex; justify-content: space-between; align-items: center; }
.link-btn { background: none; border: 0; padding: 0; color: var(--glow-deep, #15803d); font: inherit; font-size: .82rem; font-weight: 600; cursor: pointer; }
.link-btn:hover { text-decoration: underline; }
.cat-rename .input { min-width: 0; flex: 1; padding-top: .4rem; padding-bottom: .4rem; }
</style>

<div id="viewModal" class="modal-overlay" style="display: none;">
    <div class="modal-card">
        <button onclick="closeViewModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Product details</h3>
        <div class="kv-list">
            <div id="view_image_container" style="text-align:center;"></div>
            <div><strong>ID:</strong> <span id="view_id"></span></div>
            <div><strong>Name:</strong> <span id="view_name"></span></div>
            <div><strong>Category:</strong> <span id="view_category"></span></div>
            <div><strong>Price:</strong> ₱<span id="view_price"></span></div>
            <div><strong>Stock available:</strong> <span id="view_stock"></span> units</div>
            <div><strong>Availability override:</strong> <span id="view_availability_override"></span></div>
            <div><strong>Status:</strong> <span id="view_status"></span></div>
            <div><strong>Description:</strong> <p id="view_description"></p></div>
        </div>
    </div>
</div>

<script>
function openAddModal() { document.getElementById('addModal').style.display = 'flex'; }
function closeAddModal() { document.getElementById('addModal').style.display = 'none'; }

function openEditModal(p, keepErrors) {
    if (!keepErrors && window.FormValidation) FormValidation.clearErrors(document.getElementById('editProductForm'));
    document.getElementById('edit_id').value = p.id;
    document.getElementById('edit_name').value = p.name;
    document.getElementById('edit_category_id').value = p.category_id;
    document.getElementById('edit_price').value = p.price;
    document.getElementById('edit_stock').value = p.stock_quantity;
    document.getElementById('edit_availability_override').value = p.availability_override || '';
    document.getElementById('edit_status').value = p.status;
    document.getElementById('edit_description').value = p.description || '';

    var preview = document.getElementById('edit_image_preview');
    if (p.image) {
        preview.innerHTML = '<img src="../' + p.image + '" style="max-width: 120px; max-height: 90px; object-fit: cover; border-radius: 8px; border: 1px solid rgba(74, 222, 128, 0.5); box-shadow: 0 0 10px rgba(74,222,128,0.3);">';
    } else {
        preview.innerHTML = '<span style="font-size: 0.8rem; color: #4b5563;">No image currently set</span>';
    }
    document.getElementById('editModal').style.display = 'flex';
}
function closeEditModal() { document.getElementById('editModal').style.display = 'none'; }

function openViewModal(p) {
    var imgContainer = document.getElementById('view_image_container');
    if (p.image) {
        imgContainer.innerHTML = '<img src="../' + p.image + '" style="max-width: 100%; max-height: 220px; object-fit: contain; border-radius: 12px; border: 1px solid rgba(74, 222, 128, 0.5); box-shadow: 0 0 15px rgba(74,222,128,0.4);">';
    } else {
        imgContainer.innerHTML = '<div style="width: 100%; height: 150px; background: rgba(255, 255, 255, 0.6); border-radius: 12px; display: flex; align-items: center; justify-content: center; color: #4b5563; font-size: 2.5rem; border: 1px solid rgba(74, 222, 128, 0.4);"><i class="fa-solid fa-image"></i></div>';
    }
    document.getElementById('view_id').innerText = p.id;
    document.getElementById('view_name').innerText = p.name;
    document.getElementById('view_category').innerText = p.category_name || 'General';
    document.getElementById('view_price').innerText = parseFloat(p.price).toFixed(2);
    document.getElementById('view_stock').innerText = p.stock_quantity;
    document.getElementById('view_availability_override').innerText = p.availability_override === 'pre_order' ? 'Pre-order' : (p.availability_override === 'restocking' ? 'Restocking' : 'Automatic');
    document.getElementById('view_status').innerText = p.status;
    document.getElementById('view_description').innerText = p.description || 'No description provided.';
    document.getElementById('viewModal').style.display = 'flex';
}
function closeViewModal() { document.getElementById('viewModal').style.display = 'none'; }

function openCategoriesModal() { document.getElementById('categoriesModal').style.display = 'flex'; }
function closeCategoriesModal() { document.getElementById('categoriesModal').style.display = 'none'; }
<?php if (!empty($categoryForm['open'])): ?>
document.addEventListener('DOMContentLoaded', function () {
    openCategoriesModal();
    var bad = document.querySelector('#categoriesModal .is-invalid');
    if (bad) { bad.focus(); bad.select(); }
});
<?php endif; ?>
<?php if ($addOld !== null): ?>
document.addEventListener('DOMContentLoaded', openAddModal);
<?php endif; ?>
<?php if ($editOld !== null): ?>
document.addEventListener('DOMContentLoaded', function () {
    openEditModal(<?= json_encode($editOld + ['image' => $existing['image'] ?? null], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>, true);
});
<?php endif; ?>
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
