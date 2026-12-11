<?php
require_once __DIR__ . '/../config/db.php';

if (isAdminLoggedIn()) {
    setFlash('error', MSG_UNAUTHORIZED . ' Customer reviews are available from customer accounts.');
    header("Location: ../admin/index.php", true, 303);
    exit;
}
if (!isCustomerLoggedIn()) {
    $_SESSION['redirect_after_login'] = 'reviews.php';
    $_SESSION['login_prompt'] = 'Please log in to view your reviews.';
    header("Location: login.php", true, 303);
    exit;
}

enforceActiveCustomerAccount();
ensureStoreSchema();

$db = getDB();
$customerId = (int)$_SESSION['user_id'];
$pageSize = 10;
$countStmt = $db->prepare("SELECT COUNT(*) FROM product_reviews WHERE customer_id = ?");
$countStmt->execute([$customerId]);
$reviewCount = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($reviewCount / $pageSize));
$rawPage = $_GET['page'] ?? '1';
$currentPage = is_string($rawPage) && ctype_digit($rawPage) ? max(1, (int)$rawPage) : 1;
$currentPage = min($currentPage, $totalPages);
$reviews = getCustomerReviews($customerId, $pageSize, ($currentPage - 1) * $pageSize);
$reviewPhotos = getReviewPhotosByReviewIds(array_column($reviews, 'id'));

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="container account-activity-shell reviews-page">
    <div class="page-head">
        <div>
            <h1>My reviews</h1>
            <p>View and manage the reviews you have submitted.</p>
        </div>
    </div>

    <?php if (!$reviews): ?>
        <section class="card empty-state account-empty-state">
            <div class="account-empty-mascot" aria-hidden="true">
                <img class="account-empty-light" src="../assets/account-activity/empty-reviews-light.webp" alt="" width="768" height="768">
                <img class="account-empty-dark" src="../assets/account-activity/empty-reviews-dark.webp" alt="" width="768" height="768">
            </div>
            <h3>No reviews yet</h3>
            <p>After an order is delivered, you can rate the products from your order history.</p>
            <a href="orders.php?status=delivered" class="btn btn-primary account-aqua-cta">View delivered orders</a>
        </section>
    <?php else: ?>
        <div class="customer-review-list">
            <?php foreach ($reviews as $review): ?>
                <?php
                    $isRemoved = !empty($review['deleted_at']);
                    $canEdit = !$isRemoved;
                    $photos = $reviewPhotos[(int)$review['id']] ?? [];
                    $title = trim((string)($review['review_title'] ?? ''));
                    $text = trim((string)($review['review_text'] ?? ''));
                ?>
                <article class="card customer-review-card">
                    <div class="review-top">
                        <div class="customer-review-identity">
                            <span class="customer-review-thumb-well" aria-hidden="true">
                                <?php if (!empty($review['product_image'])): ?>
                                    <img src="../<?= htmlspecialchars($review['product_image'], ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <i class="fa-solid fa-box-open"></i>
                                <?php endif; ?>
                            </span>
                            <span class="customer-review-product-copy">
                            <a class="customer-review-product" href="product.php?id=<?= (int)$review['product_id'] ?><?= !empty($review['order_id']) ? '&order_id=' . (int)$review['order_id'] : '' ?>#reviews"><?= htmlspecialchars($review['product_name']) ?></a>
                            <div class="faint" style="font-size:.82rem;">Submitted <?= htmlspecialchars(date('M j, Y', strtotime($review['created_at']))) ?></div>
                            </span>
                        </div>
                        <span class="tag"><?= htmlspecialchars(reviewStatusLabel($review)) ?></span>
                    </div>
                    <div class="customer-review-rating"><?= renderStars($review['rating']) ?></div>
                    <?php if ($title !== ''): ?>
                        <h3 class="customer-review-title"><?= htmlspecialchars($title) ?></h3>
                    <?php endif; ?>
                    <?php if ($text !== ''): ?>
                        <p class="review-text"><?= nl2br(htmlspecialchars($text)) ?></p>
                    <?php endif; ?>
                    <?= renderReviewPhotoGallery($photos) ?>
                    <div class="customer-review-actions">
                        <?php if ($canEdit): ?>
                            <a href="product.php?id=<?= (int)$review['product_id'] ?><?= !empty($review['order_id']) ? '&order_id=' . (int)$review['order_id'] : '' ?>#reviews" class="btn btn-secondary btn-sm">Edit Review</a>
                        <?php elseif ($isRemoved): ?>
                            <span class="faint">This review was removed by the store.</span>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <?= renderPagination($currentPage, $totalPages, [], 'reviews.php') ?>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
