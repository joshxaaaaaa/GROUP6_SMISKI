<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';

if (!isAdminLoggedIn()) {
    header("Location: login.php");
    exit;
}

$db = getDB();
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    function handleProductImageUpload(&$error) {
        if (!isset($_FILES['product_image']) || $_FILES['product_image']['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        $fileErr = $_FILES['product_image']['error'];
        if ($fileErr === UPLOAD_ERR_INI_SIZE || $fileErr === UPLOAD_ERR_FORM_SIZE) {
            $error = 'The uploaded image file is too large. Please select an image under 5MB or compress it first.';
            return false;
        }

        if ($fileErr !== UPLOAD_ERR_OK) {
            $error = 'Image upload failed with error code: ' . $fileErr;
            return false;
        }

        $uploadDir = __DIR__ . '/../assets/uploads/products/';
        if (!is_dir($uploadDir)) {
            if (!@mkdir($uploadDir, 0777, true)) {
                $error = 'Failed to create upload directory. Please check permissions for assets/uploads/products/';
                return false;
            }
        }

        $ext = strtolower(pathinfo($_FILES['product_image']['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'avif', 'bmp', 'tiff'];
        if (!in_array($ext, $allowed)) {
            $error = 'Invalid image format (.' . htmlspecialchars($ext) . '). Accepted formats: JPG, PNG, WebP, GIF, HEIC.';
            return false;
        }

        $filename = 'prod_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $targetFile = $uploadDir . $filename;

        if (move_uploaded_file($_FILES['product_image']['tmp_name'], $targetFile)) {
            @chmod($targetFile, 0666);
            return 'assets/uploads/products/' . $filename;
        } else {
            $error = 'Failed to save uploaded image. Please check write permissions for assets/uploads/products/';
            return false;
        }
    }

    if ($action === 'add') {
        $name = sanitize($_POST['name'] ?? '');
        $description = sanitize($_POST['description'] ?? '');
        $categoryId = intval($_POST['category_id'] ?? 0);
        $price = floatval($_POST['price'] ?? 0);
        $stock = intval($_POST['stock_quantity'] ?? 0);

        $imagePath = handleProductImageUpload($error);

        if ($imagePath !== false) {
            if (!empty($name) && $price >= 0) {
                $stmt = $db->prepare("INSERT INTO products (name, description, category_id, price, stock_quantity, image, status) VALUES (?, ?, ?, ?, ?, ?, 'active')");
                $stmt->execute([$name, $description, $categoryId, $price, $stock, $imagePath]);
                logActivity($_SESSION['user_id'], 'PRODUCT_ADDED', "Added new product: $name");
                $message = 'Product added successfully!';
            } else if (empty($error)) {
                $error = 'Please fill in all required product fields.';
            }
        }
    }

    if ($action === 'edit') {
        $id = intval($_POST['id'] ?? 0);
        $name = sanitize($_POST['name'] ?? '');
        $description = sanitize($_POST['description'] ?? '');
        $categoryId = intval($_POST['category_id'] ?? 0);
        $price = floatval($_POST['price'] ?? 0);
        $stock = intval($_POST['stock_quantity'] ?? 0);
        $status = sanitize($_POST['status'] ?? 'active');

        $imagePath = handleProductImageUpload($error);

        if ($imagePath !== false) {
            if ($id > 0 && !empty($name)) {
                if ($imagePath) {
                    $stmt = $db->prepare("UPDATE products SET name = ?, description = ?, category_id = ?, price = ?, stock_quantity = ?, status = ?, image = ? WHERE id = ?");
                    $stmt->execute([$name, $description, $categoryId, $price, $stock, $status, $imagePath, $id]);
                } else {
                    $stmt = $db->prepare("UPDATE products SET name = ?, description = ?, category_id = ?, price = ?, stock_quantity = ?, status = ? WHERE id = ?");
                    $stmt->execute([$name, $description, $categoryId, $price, $stock, $status, $id]);
                }
                logActivity($_SESSION['user_id'], 'PRODUCT_UPDATED', "Updated product ID $id: $name");
                $message = 'Product updated successfully!';
            } else if (empty($error)) {
                $error = 'Invalid product data.';
            }
        }
    }

    if ($action === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0) {
            $checkStmt = $db->prepare("SELECT COUNT(*) FROM order_items WHERE product_id = ?");
            $checkStmt->execute([$id]);
            if ($checkStmt->fetchColumn() > 0) {
                $stmt = $db->prepare("UPDATE products SET status = 'inactive' WHERE id = ?");
                $stmt->execute([$id]);
                logActivity($_SESSION['user_id'], 'PRODUCT_DEACTIVATED', "Deactivated product ID $id (linked to orders)");
                $message = 'Product marked as inactive because it is linked to existing order records.';
            } else {
                $stmt = $db->prepare("DELETE FROM products WHERE id = ?");
                $stmt->execute([$id]);
                logActivity($_SESSION['user_id'], 'PRODUCT_DELETED', "Deleted product ID $id");
                $message = 'Product deleted successfully!';
            }
        }
    }
}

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
                            // Presentation-only stock pill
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
                                    <button onclick='openViewModal(<?= json_encode($p) ?>)' class="btn btn-secondary btn-sm" title="View product details">
                                        <i class="fa-solid fa-eye"></i> View
                                    </button>
                                    <button onclick='openEditModal(<?= json_encode($p) ?>)' class="btn btn-secondary btn-sm" title="Edit product">
                                        <i class="fa-solid fa-pen-to-square"></i> Edit
                                    </button>
                                    <form method="POST" onsubmit="return confirm('Are you sure you want to delete or deactivate this product?')">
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

<!-- Add Product Modal -->
<div id="addModal" class="modal-overlay" style="display: none;">
    <div class="modal-card">
        <button onclick="closeAddModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Add new product</h3>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="add">
            <div class="field">
                <label for="add_name">Product name</label>
                <input type="text" id="add_name" name="name" required class="input">
            </div>
            <div class="field">
                <label for="add_category">Category</label>
                <select id="add_category" name="category_id" class="select">
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="add_image">Product image</label>
                <input type="file" id="add_image" name="product_image" accept="image/*" class="file-input">
                <p class="hint">Accepted: JPG, PNG, GIF, WebP. Max recommended: 2MB.</p>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="add_price">Price (₱)</label>
                    <input type="number" step="0.01" id="add_price" name="price" required class="input">
                </div>
                <div class="field">
                    <label for="add_stock">Stock quantity</label>
                    <input type="number" id="add_stock" name="stock_quantity" required value="10" class="input">
                </div>
            </div>
            <div class="field">
                <label for="add_desc">Description</label>
                <textarea id="add_desc" name="description" rows="3" class="textarea"></textarea>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">Add product</button>
        </form>
    </div>
</div>

<!-- Edit Product Modal -->
<div id="editModal" class="modal-overlay" style="display: none;">
    <div class="modal-card">
        <button onclick="closeEditModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Edit product</h3>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit_id">
            <div class="field">
                <label for="edit_name">Product name</label>
                <input type="text" name="name" id="edit_name" required class="input">
            </div>
            <div class="field">
                <label for="edit_category_id">Category</label>
                <select name="category_id" id="edit_category_id" class="select">
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label>Product image</label>
                <div id="edit_image_preview" style="margin-bottom:.6rem;"></div>
                <input type="file" name="product_image" accept="image/*" class="file-input">
                <p class="hint">Leave empty to keep the current image. Upload a new one to replace it.</p>
            </div>
            <div class="field-row">
                <div class="field">
                    <label for="edit_price">Price (₱)</label>
                    <input type="number" step="0.01" name="price" id="edit_price" required class="input">
                </div>
                <div class="field">
                    <label for="edit_stock">Stock quantity</label>
                    <input type="number" name="stock_quantity" id="edit_stock" required class="input">
                </div>
            </div>
            <div class="field">
                <label for="edit_status">Status</label>
                <select name="status" id="edit_status" class="select">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
            <div class="field">
                <label for="edit_description">Description</label>
                <textarea name="description" id="edit_description" rows="3" class="textarea"></textarea>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">Save changes</button>
        </form>
    </div>
</div>

<!-- View Product Modal -->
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

function openEditModal(p) {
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
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
