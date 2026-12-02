<?php
require_once __DIR__ . '/../config/db.php';

$rawId = $_GET['id'] ?? '';
if (!is_string($rawId) || !ctype_digit($rawId) || (int)$rawId < 1) {
    setFlash('error', 'Invalid product link. ' . MSG_INVALID_OPERATION);
    header("Location: index.php", true, 303);
    exit;
}
$id = (int)$rawId;
$db = getDB();

$stmt = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.id = ? AND p.status = 'active'");
$stmt->execute([$id]);
$product = $stmt->fetch();

if (!$product) {
    setFlash('error', 'Sorry, this product could not be found or is no longer available.');
    header("Location: index.php", true, 303);
    exit;
}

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

$isReviewCustomer = isCustomerLoggedIn() && !isAdminLoggedIn();
$reviewCustomerId = $isReviewCustomer ? (int)$_SESSION['user_id'] : 0;
$reviewErrors = [];
$reviewOld = [];
$reviewFormError = '';
$productUrl = 'product.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_review') {
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' Reviews can only be written from customer accounts.', $productUrl);
    }
    if (!$isReviewCustomer) {
        abortRequest(401, 'Please log in to write a review.', $productUrl);
    }
    ensureStoreSchema();
    if (getCustomerReview($reviewCustomerId, $id)) {
        abortRequest(409, 'You have already submitted a review for this product.', $productUrl . '#reviews');
    }
    if (!customerReceivedProduct($reviewCustomerId, $id)) {
        abortRequest(403, 'You can review this product once an order containing it has been delivered to you.', $productUrl . '#reviews');
    }

    $v = new Validator($_POST);
    $rating = $v->choice('rating', ['1', '2', '3', '4', '5'], ['requiredMessage' => MSG_RATING, 'message' => MSG_RATING]);
    $reviewText = $v->message('review_text', [
        'required' => true,
        'min' => REVIEW_MIN_LENGTH,
        'max' => REVIEW_MAX_LENGTH,
        'emptyMessage' => MSG_REVIEW_EMPTY,
        'minMessage' => 'Your review must be at least ' . REVIEW_MIN_LENGTH . ' characters long.',
        'maxMessage' => 'Your review exceeds the maximum allowed character limit. (Maximum ' . REVIEW_MAX_LENGTH . ' characters.)',
    ]);
    $reviewErrors = $v->errors();
    $reviewOld = ['rating' => $rating, 'review_text' => $reviewText];

    if ($reviewErrors) {
        $reviewFormError = 'Your review was not submitted. ' . MSG_FORM_ERRORS;
        http_response_code(422);
    } elseif (!consumeFormToken('review_' . $id, $_POST['form_token'] ?? '')) {
        abortRequest(409, MSG_DUPLICATE, $productUrl . '#reviews');
    } else {
        try {
            $insert = $db->prepare("INSERT INTO product_reviews (product_id, customer_id, rating, review_text, status) VALUES (?, ?, ?, ?, 'pending')");
            $insert->execute([$id, $reviewCustomerId, (int)$rating, $reviewText]);
            logActivity($reviewCustomerId, 'REVIEW_SUBMITTED', 'Review submitted for product ID ' . $id . ' (' . (int)$rating . ' stars)');
            setFlash('success', 'Thank you! Your review was submitted and will appear here once it is approved.');
            header("Location: " . $productUrl . "#reviews", true, 303);
            exit;
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                abortRequest(409, 'You have already submitted a review for this product.', $productUrl . '#reviews');
            }
            $reviewFormError = 'Your review was not submitted. ' . safeErrorMessage($e, 'Review insert failed');
            http_response_code(500);
        }
    }
}

$reviewStats = getProductReviewStats($id);
$approvedReviews = getApprovedReviews($id, 20);
$myReview = null;
$canReview = false;
$reviewToken = '';
if ($isReviewCustomer) {
    try {
        $myReview = getCustomerReview($reviewCustomerId, $id);
        $canReview = !$myReview && customerReceivedProduct($reviewCustomerId, $id);
        if ($canReview) {
            $reviewToken = generateFormToken('review_' . $id);
        }
    } catch (Exception $e) {
        logAppError('Loading customer review failed', $e);
    }
}

require_once __DIR__ . '/includes/header.php';
?>
<?php
    $stockQty = (int)$product['stock_quantity'];
    if ($stockQty <= 0)      { $stockClass = 'out'; $stockLabel = 'Sold out'; }
    elseif ($stockQty <= 5)  { $stockClass = 'low'; $stockLabel = 'Low stock'; }
    else                     { $stockClass = 'in';  $stockLabel = 'In stock'; }
?>
<div class="container">

    <a href="index.php" class="crumb"><i class="fa-solid fa-arrow-left"></i> Back to products</a>

    <div class="pd-layout">

        <div class="pedestal pd-stage <?= $isBundle ? '' : 'is-round' ?>">
            <?php if (!empty($product['image'])): ?>
                <img src="../<?= htmlspecialchars($product['image']) ?>" alt="<?= htmlspecialchars($product['name']) ?>">
            <?php else: ?>
                <i class="fa-solid fa-box-open ph-icon" style="font-size: 5rem;"></i>
            <?php endif; ?>
        </div>

        <div class="pd-info">
            <div style="display:flex; gap:.5rem; flex-wrap:wrap; align-items:center;">
                <span class="tag"><?= htmlspecialchars($product['category_name'] ?? 'General') ?></span>
                <span class="badge-stock <?= $stockClass ?>"><?= $stockLabel ?></span>
            </div>

            <h1><?= htmlspecialchars($product['name']) ?></h1>

            <a href="#reviews" class="pd-rating">
                <?= renderStars($reviewStats['average']) ?>
                <span><?= $reviewStats['count'] > 0 ? number_format($reviewStats['average'], 1) . ' (' . $reviewStats['count'] . ' review' . ($reviewStats['count'] === 1 ? '' : 's') . ')' : 'No reviews yet' ?></span>
            </a>

            <div class="pd-price">₱<?= number_format($product['price'], 2) ?></div>

            <div class="pd-meta">
                <div>
                    <h4>About this figure</h4>
                    <p class="pd-desc"><?= nl2br(htmlspecialchars($product['description'] ?? '')) ?></p>
                </div>
                <div>
                    <h4>Availability</h4>
                    <p style="font-weight:600;">
                        <?= $product['stock_quantity'] > 0 ? $product['stock_quantity'] . ' units available' : 'Out of Stock' ?>
                    </p>
                </div>
            </div>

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
                    <button type="button" onclick="addToCartQty(<?= (int)$product['id'] ?>, <?= htmlspecialchars(json_encode($product['name']), ENT_QUOTES) ?>)" class="btn btn-secondary">
                        <i class="fa-solid fa-cart-plus"></i> Add to cart
                    </button>
                    <a href="cart.php?action=buy_now&id=<?= (int)$product['id'] ?>&<?= csrfQuery() ?>" id="buyNowLink" class="btn btn-primary">
                        <i class="fa-solid fa-bolt"></i> Buy now
                    </a>
                </div>
            <?php else: ?>
                <button disabled class="btn btn-secondary btn-block btn-lg">
                    Currently out of stock
                </button>
            <?php endif; ?>
            <?php if (!isAdminLoggedIn()): ?>
                <div class="pd-save"><?= renderSaveButton($product, 'text') ?></div>
            <?php endif; ?>
        </div>

    </div>

    <section class="card reviews-card" id="reviews">
        <div class="reviews-head">
            <h2>Customer Reviews</h2>
            <div class="reviews-summary">
                <?php if ($reviewStats['count'] > 0): ?>
                    <?= renderStars($reviewStats['average'], '1.15rem') ?>
                    <strong><?= number_format($reviewStats['average'], 1) ?> out of 5</strong>
                    <span class="muted">(<?= $reviewStats['count'] ?> review<?= $reviewStats['count'] === 1 ? '' : 's' ?>)</span>
                <?php else: ?>
                    <span class="muted">No reviews yet</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($isReviewCustomer): ?>
            <?php if ($myReview): ?>
                <?php
                    $myStatus = !empty($myReview['deleted_at']) ? 'removed' : $myReview['status'];
                    $myStatusText = [
                        'pending' => 'Your review is awaiting approval and will appear here once it is approved.',
                        'approved' => 'Your review is published.',
                        'rejected' => 'Your review was not approved for publishing.',
                        'hidden' => 'Your review is currently hidden by the store.',
                        'removed' => 'Your review was removed by the store.',
                    ][$myStatus] ?? '';
                ?>
                <div class="subcard review-mine">
                    <div class="review-top">
                        <strong>Your review</strong>
                        <span class="tag"><?= htmlspecialchars(reviewStatusLabel($myReview)) ?></span>
                    </div>
                    <?= renderStars($myReview['rating']) ?>
                    <p class="review-text"><?= nl2br(htmlspecialchars($myReview['review_text'])) ?></p>
                    <div class="faint" style="font-size: .84rem;"><i class="fa-solid fa-circle-info"></i> <?= htmlspecialchars($myStatusText) ?></div>
                </div>
            <?php elseif ($canReview): ?>
                <form method="POST" action="<?= htmlspecialchars($productUrl) ?>#reviews" class="subcard review-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="submit_review">
                    <input type="hidden" name="form_token" value="<?= htmlspecialchars($reviewToken) ?>">
                    <h3>Write a review</h3>
                    <?= alertBox('error', $reviewFormError) ?>
                    <div class="field">
                        <span class="label" id="ratingLabel">Your rating</span>
                        <div class="rating-input" id="ratingGroup" role="radiogroup" aria-labelledby="ratingLabel" data-validate-hidden>
                            <?php for ($star = 5; $star >= 1; $star--): ?>
                                <input type="radio" id="rating<?= $star ?>" name="rating" value="<?= $star ?>" required data-error-target="#ratingGroup" data-msg-required="Please select a valid rating." <?= (string)($reviewOld['rating'] ?? '') === (string)$star ? 'checked' : '' ?>>
                                <label for="rating<?= $star ?>" title="<?= $star ?> star<?= $star === 1 ? '' : 's' ?>"><i class="fa-solid fa-star"></i></label>
                            <?php endfor; ?>
                        </div>
                        <?= fieldError($reviewErrors, 'rating') ?>
                    </div>
                    <div class="field">
                        <label for="review_text">Your review</label>
                        <textarea id="review_text" name="review_text" rows="4" required minlength="<?= REVIEW_MIN_LENGTH ?>" maxlength="<?= REVIEW_MAX_LENGTH ?>" data-counter data-msg-required="Please enter your review before submitting." placeholder="What did you like or dislike about this product?" class="textarea<?= invalidClass($reviewErrors, 'review_text') ?>"<?= invalidAttr($reviewErrors, 'review_text') ?>><?= oldValue($reviewOld, 'review_text') ?></textarea>
                        <?= fieldError($reviewErrors, 'review_text') ?>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <i class="fa-solid fa-paper-plane"></i> Submit review
                    </button>
                </form>
            <?php else: ?>
                <div class="subcard review-note">
                    <i class="fa-solid fa-circle-info"></i> You can write a review once an order containing this product has been delivered to you.
                </div>
            <?php endif; ?>
        <?php elseif (!isAdminLoggedIn()): ?>
            <div class="subcard review-note">
                <i class="fa-solid fa-right-to-bracket"></i> <a href="login.php">Log in</a> to review products you have received.
            </div>
        <?php endif; ?>

        <?php if (empty($approvedReviews)): ?>
            <p class="muted" style="text-align: center; padding: 1.25rem 0 .5rem;">Be the first to share your thoughts about this product.</p>
        <?php else: ?>
            <div class="review-list">
                <?php foreach ($approvedReviews as $review): ?>
                    <article class="review-item">
                        <div class="review-top">
                            <strong><?= htmlspecialchars($review['full_name']) ?></strong>
                            <span class="faint" style="font-size: .8rem;"><?= htmlspecialchars(date('M j, Y', strtotime($review['created_at']))) ?></span>
                        </div>
                        <?= renderStars($review['rating']) ?>
                        <p class="review-text"><?= nl2br(htmlspecialchars($review['review_text'])) ?></p>
                    </article>
                <?php endforeach; ?>
                <?php if ($reviewStats['count'] > count($approvedReviews)): ?>
                    <p class="faint" style="font-size: .85rem; text-align: center;">Showing the <?= count($approvedReviews) ?> most recent of <?= $reviewStats['count'] ?> reviews.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<script>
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
        const res = await fetch('cart.php?action=add&id=' + productId + '&ajax=1&csrf_token=' + encodeURIComponent(window.CSRF_TOKEN), {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            credentials: 'same-origin'
        });
        last = await res.json().catch(() => ({ success: false, message: 'Something went wrong. Please try again later.' }));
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
        if (pdQty <= 1) return;
        e.preventDefault();
        try {
            await addNTimes(<?= (int)$product['id'] ?>, pdQty - 1);
        } catch (err) { }
        window.location.href = buy.getAttribute('href');
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
