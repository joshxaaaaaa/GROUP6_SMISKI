<?php
require_once __DIR__ . '/../config/db.php';

$id = intval($_GET['id'] ?? 0);
$db = getDB();

$stmt = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.id = ? AND p.status = 'active'");
$stmt->execute([$id]);
$product = $stmt->fetch();

if (!$product) {
    header("Location: index.php");
    exit;
}

// Check kung Bundle Series para maging box ang shape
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

$imgContainerShape = $isBundle ? 'border-radius: 16px;' : 'border-radius: 50%;';

require_once __DIR__ . '/includes/header.php';
?>
<?php
    // Presentation-only stock label
    $stockQty = (int)$product['stock_quantity'];
    if ($stockQty <= 0)      { $stockClass = 'out'; $stockLabel = 'Sold out'; }
    elseif ($stockQty <= 5)  { $stockClass = 'low'; $stockLabel = 'Low stock'; }
    else                     { $stockClass = 'in';  $stockLabel = 'In stock'; }
?>
<div class="container">

    <a href="index.php" class="crumb"><i class="fa-solid fa-arrow-left"></i> Back to products</a>

    <div class="pd-layout">

        <!-- Framed figurine showcase -->
        <div class="pedestal pd-stage <?= $isBundle ? '' : 'is-round' ?>">
            <?php if (!empty($product['image'])): ?>
                <img src="../<?= htmlspecialchars($product['image']) ?>" alt="<?= htmlspecialchars($product['name']) ?>">
            <?php else: ?>
                <i class="fa-solid fa-box-open ph-icon" style="font-size: 5rem;"></i>
            <?php endif; ?>
        </div>

        <!-- Details -->
        <div class="pd-info">
            <div style="display:flex; gap:.5rem; flex-wrap:wrap; align-items:center;">
                <span class="tag"><?= htmlspecialchars($product['category_name'] ?? 'General') ?></span>
                <span class="badge-stock <?= $stockClass ?>"><?= $stockLabel ?></span>
            </div>

            <h1><?= htmlspecialchars($product['name']) ?></h1>

            <div class="pd-price">₱<?= number_format($product['price'], 2) ?></div>

            <div class="pd-meta">
                <div>
                    <h4>About this figure</h4>
                    <p class="pd-desc"><?= nl2br(htmlspecialchars($product['description'])) ?></p>
                </div>
                <div>
                    <h4>Availability</h4>
                    <p style="font-weight:600;">
                        <?= $product['stock_quantity'] > 0 ? $product['stock_quantity'] . ' units available' : 'Out of Stock' ?>
                    </p>
                </div>
            </div>

            <!-- Actions -->
            <?php if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()): ?>
                <button disabled class="btn btn-secondary btn-block btn-lg" title="Purchasing is disabled in Admin mode">
                    <i class="fa-solid fa-eye"></i> Admin store preview (purchasing disabled)
                </button>
            <?php elseif ($product['stock_quantity'] > 0): ?>
                <div class="label" style="margin-bottom:.5rem;">Quantity</div>
                <div class="stepper" style="margin-bottom: 1.1rem;" role="group" aria-label="Quantity">
                    <button type="button" onclick="stepQty(-1)" aria-label="Decrease quantity">&minus;</button>
                    <span class="qty" id="pdQty" aria-live="polite">1</span>
                    <button type="button" onclick="stepQty(1)" aria-label="Increase quantity">+</button>
                </div>

                <div class="buy-row">
                    <button type="button" onclick="addToCartQty(<?= $product['id'] ?>, '<?= htmlspecialchars(addslashes($product['name'])) ?>')" class="btn btn-secondary">
                        <i class="fa-solid fa-cart-plus"></i> Add to cart
                    </button>
                    <a href="cart.php?action=buy_now&id=<?= $product['id'] ?>" id="buyNowLink" class="btn btn-primary">
                        <i class="fa-solid fa-bolt"></i> Buy now
                    </a>
                </div>
            <?php else: ?>
                <button disabled class="btn btn-secondary btn-block btn-lg">
                    Currently out of stock
                </button>
            <?php endif; ?>
        </div>

    </div>
</div>

<script>
/* Quantity stepper: presentation layer only. It repeats the existing
   cart.php?action=add&id=..&ajax=1 request, so the server still validates stock. */
const pdMaxQty = <?= (int)$product['stock_quantity'] ?>;
let pdQty = 1;

function stepQty(delta) {
    pdQty = Math.max(1, Math.min(pdMaxQty || 1, pdQty + delta));
    const el = document.getElementById('pdQty');
    if (el) el.textContent = pdQty;
}

async function addNTimes(productId, n) {
    let last = null;
    for (let i = 0; i < n; i++) {
        const res = await fetch('cart.php?action=add&id=' + productId + '&ajax=1');
        last = await res.json();
        if (!last.success) break;
    }
    return last;
}

async function addToCartQty(productId, productName) {
    try {
        const data = await addNTimes(productId, pdQty);
        if (data && typeof data.cartCount !== 'undefined') {
            document.querySelectorAll('.cart-badge').forEach(b => b.textContent = data.cartCount);
        }
        if (data && data.success) {
            showToast(pdQty > 1 ? productName + ' ×' + pdQty : productName);
        } else {
            showToast(productName, (data && data.message) || 'Unable to add this item to your cart.');
        }
    } catch (err) {
        console.error('Add to cart error:', err);
        showToast(productName, 'Something went wrong. Please try again.');
    }
}

(function () {
    const buy = document.getElementById('buyNowLink');
    if (!buy) return;
    buy.addEventListener('click', async function (e) {
        if (pdQty <= 1) return; // default link adds one unit and goes to checkout
        e.preventDefault();
        try {
            await addNTimes(<?= (int)$product['id'] ?>, pdQty - 1); // buy_now itself adds the last unit
        } catch (err) { /* fall through to buy_now */ }
        window.location.href = buy.getAttribute('href');
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
