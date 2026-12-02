<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

if (!isAdminLoggedIn()) {
    header("Location: login.php");
    exit;
}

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $action = $v->choice('action', ['add', 'edit', 'delete'], ['message' => MSG_INVALID_OPERATION]);
    if ($action === null) {
        abortRequest(400, MSG_INVALID_OPERATION, 'inventory.php');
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
                $stmt = $db->prepare("INSERT INTO products (name, description, category_id, price, stock_quantity, image, status) VALUES (?, ?, ?, ?, ?, ?, 'active')");
                $stmt->execute([$values['name'], $values['description'], $values['category_id'], $values['price'], $values['stock_quantity'], $imagePath]);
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

    if ($action === 'edit' || $action === 'delete') {
        $id = $v->id('id');
        if ($id === null) {
            abortRequest(400, MSG_INVALID_OPERATION, 'inventory.php');
        }
        $find = $db->prepare("SELECT id, name, image FROM products WHERE id = ?");
        $find->execute([$id]);
        $existing = $find->fetch();
        if (!$existing) {
            abortRequest(404, 'This product no longer exists.', 'inventory.php');
        }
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
                    $stmt = $db->prepare("UPDATE products SET name = ?, description = ?, category_id = ?, price = ?, stock_quantity = ?, status = ?, image = ? WHERE id = ?");
                    $stmt->execute([$values['name'], $values['description'], $values['category_id'], $values['price'], $values['stock_quantity'], $values['status'], $imagePath, $id]);
                } else {
                    $stmt = $db->prepare("UPDATE products SET name = ?, description = ?, category_id = ?, price = ?, stock_quantity = ?, status = ? WHERE id = ?");
                    $stmt->execute([$values['name'], $values['description'], $values['category_id'], $values['price'], $values['stock_quantity'], $values['status'], $id]);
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

$categories = $db->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll();

$products = $db->query("
    SELECT p.*, c.name AS category_name
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    ORDER BY p.id DESC
")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<div class="a-head">
    <div>
        <h1>Inventory</h1>
        <p>Manage the product catalog, prices, and stock levels.</p>
    </div>
    <button onclick="openAddModal()" class="btn btn-primary btn-lg">
        <i class="fa-solid fa-plus"></i> Add new product
    </button>
</div>

<?php if ($message): ?>
    <div class="alert alert-success" role="status"><i class="fa-solid fa-circle-check"></i> <span><?= htmlspecialchars($message) ?></span></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span></div>
<?php endif; ?>

<div class="a-card flush">
    <div class="a-table-wrap">
        <table class="a-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Image</th>
                    <th>Product name</th>
                    <th>Category</th>
                    <th class="num">Price</th>
                    <th>Stock</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($products)): ?>
                    <tr><td colspan="8" class="empty-row">No products found in inventory.</td></tr>
                <?php else: ?>
                    <?php foreach ($products as $index => $p): ?>
                        <?php
                            $sq = (int)$p['stock_quantity'];
                            $stockPill = $sq <= 0 ? 'pill-bad' : ($sq <= 10 ? 'pill-warn' : 'pill-ok');
                        ?>
                        <tr>
                            <td class="faint"><?= $p['id'] ?></td>
                            <td>
                                <?php if (!empty($p['image'])): ?>
                                    <img src="../<?= htmlspecialchars($p['image']) ?>" alt="<?= htmlspecialchars($p['name']) ?>" class="thumb">
                                <?php else: ?>
                                    <div class="thumb-ph"><i class="fa-solid fa-image"></i></div>
                                <?php endif; ?>
                            </td>
                            <td class="cell-strong"><?= htmlspecialchars($p['name']) ?></td>
                            <td class="muted"><?= htmlspecialchars($p['category_name'] ?? 'General') ?></td>
                            <td class="num cell-strong">₱<?= number_format($p['price'], 2) ?></td>
                            <td>
                                <span class="status-pill <?= $stockPill ?>">
                                    <?= $p['stock_quantity'] ?> units
                                </span>
                            </td>
                            <td>
                                <span class="status-pill <?= $p['status'] === 'active' ? 'pill-ok' : 'pill-mute' ?>">
                                    <?= ucfirst($p['status']) ?>
                                </span>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <button onclick='openViewModal(<?= jsonAttr($p) ?>)' class="btn btn-secondary btn-sm" title="View product details">
                                        <i class="fa-solid fa-eye"></i> View
                                    </button>
                                    <button onclick='openEditModal(<?= jsonAttr($p) ?>)' class="btn btn-secondary btn-sm" title="Edit product">
                                        <i class="fa-solid fa-pen-to-square"></i> Edit
                                    </button>
                                    <form method="POST" onsubmit="return confirm('Are you sure you want to delete or deactivate this product?')">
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
                <label for="add_category">Category</label>
                <select id="add_category" name="category_id" required class="select<?= invalidClass($addErrors, 'category_id') ?>">
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= (int)($addOld['category_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['name']) ?></option>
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
                <label for="edit_category_id">Category</label>
                <select name="category_id" id="edit_category_id" required class="select<?= invalidClass($editErrors, 'category_id') ?>">
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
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
    document.getElementById('view_status').innerText = p.status;
    document.getElementById('view_description').innerText = p.description || 'No description provided.';
    document.getElementById('viewModal').style.display = 'flex';
}
function closeViewModal() { document.getElementById('viewModal').style.display = 'none'; }
<?php if ($addOld !== null): ?>
document.addEventListener('DOMContentLoaded', openAddModal);
<?php endif; ?>
<?php if ($editOld !== null): ?>
document.addEventListener('DOMContentLoaded', function () {
    openEditModal(<?= json_encode($editOld + ['image' => $existing['image'] ?? null], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>, true);
});
<?php endif; ?>
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
