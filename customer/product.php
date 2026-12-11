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
syncCustomerCart();
$isReviewCustomer = isCustomerLoggedIn() && !isAdminLoggedIn();
$reviewCustomerId = $isReviewCustomer ? (int)$_SESSION['user_id'] : 0;

$stmt = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.id = ? AND (
        p.status = 'active'
        OR (? = 1 AND EXISTS (
            SELECT 1 FROM order_items oi
            INNER JOIN orders o ON o.id = oi.order_id
            WHERE oi.product_id = p.id AND o.customer_id = ? AND o.status = 'delivered'
        ))
    )");
$stmt->execute([$id, $isReviewCustomer ? 1 : 0, $reviewCustomerId]);
$product = $stmt->fetch();

if (!$product) {
    setFlash('error', 'Sorry, this product could not be found or is no longer available.');
    header("Location: index.php", true, 303);
    exit;
}

$stockQuantity = (int)$product['stock_quantity'];
$cartQuantity = (int)($_SESSION['cart'][$id] ?? 0);
$availabilityState = smisProductAvailabilityState($product);
$isImageDimmed = in_array($availabilityState, ['out_of_stock', 'restocking'], true);
$isPreOrder = $availabilityState === 'pre_order';
$productAvailable = smisProductIsPurchasable($product);
$availableQuantity = $productAvailable
    ? ($isPreOrder ? max(0, MAX_PRODUCT_ORDER_QUANTITY - $cartQuantity) : max(0, $stockQuantity - $cartQuantity))
    : 0;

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

$reviewErrors = [];
$reviewOld = [];
$reviewFormError = '';
$rawReviewOrderId = $_POST['order_id'] ?? $_GET['order_id'] ?? '';
$reviewOrderId = is_string($rawReviewOrderId) && ctype_digit($rawReviewOrderId) ? (int)$rawReviewOrderId : 0;
$productUrl = 'product.php?id=' . $id . ($reviewOrderId > 0 ? '&order_id=' . $reviewOrderId : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['submit_review', 'update_review', 'delete_review'], true)) {
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' Reviews can only be written from customer accounts.', $productUrl);
    }
    if (!$isReviewCustomer) {
        abortRequest(401, 'Please log in to write a review.', $productUrl);
    }
    ensureStoreSchema();
    if (!isValidCsrfToken($_POST['csrf_token'] ?? '')) {
        abortRequest(403, MSG_SESSION_EXPIRED, $productUrl . '#reviews');
    }

    $currentReview = $reviewOrderId > 0
        ? getCustomerReview($reviewCustomerId, $id, $reviewOrderId)
        : null;
    $currentPhotos = $currentReview ? getReviewPhotos((int)$currentReview['id']) : [];
    $reviewAction = $_POST['action'];
    if ($reviewAction === 'delete_review') {
        if (!$currentReview || !empty($currentReview['deleted_at'])) {
        abortRequest(404, 'This review is no longer available.', $productUrl . '#reviews');
        }
        $formToken = $_POST['form_token'] ?? '';
        if (!is_string($formToken) || !consumeFormToken('review_' . $id, $formToken)) {
        abortRequest(409, MSG_DUPLICATE, $productUrl . '#reviews');
        }

        try {
        $db->beginTransaction();
        $delete = $db->prepare("DELETE FROM product_reviews WHERE id = ? AND customer_id = ? AND product_id = ? AND order_id = ?");
        $delete->execute([(int)$currentReview['id'], $reviewCustomerId, $id, $reviewOrderId]);
        if ($delete->rowCount() !== 1) {
            throw new RuntimeException('The review was not owned by the authenticated customer.');
        }
        $db->commit();
        foreach ($currentPhotos as $photo) {
            deleteStoredUpload($photo['image_path']);
        }
        logActivity($reviewCustomerId, 'REVIEW_DELETED', 'Customer deleted review for product ID ' . $id);
        setFlash('success', 'Your review has been deleted.');
        header("Location: " . $productUrl . "#reviews", true, 303);
        exit;
        } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        logAppError('Deleting customer review failed', $e);
        abortRequest(500, 'Something went wrong while deleting your review. Please try again.', $productUrl . '#reviews');
        }
    }

    if ($reviewAction === 'update_review') {
        if (!$currentReview || !empty($currentReview['deleted_at'])) {
        abortRequest(404, 'This review is no longer available to edit.', $productUrl . '#reviews');
        }
    } elseif ($reviewOrderId < 1) {
        abortRequest(400, 'Please open the review form from a delivered order.', $productUrl . '#reviews');
    } elseif ($currentReview || getCustomerReview($reviewCustomerId, $id) !== null) {
        abortRequest(409, 'You have already reviewed this product.', $productUrl . '#reviews');
    }

    if (!customerCanReviewDeliveredOrderProduct($reviewCustomerId, $reviewOrderId, $id)) {
        abortRequest(403, 'You can only review products from successfully delivered orders.', $productUrl . '#reviews');
    }

    $rawRating = $_POST['rating'] ?? '';
    $rating = is_string($rawRating) && in_array($rawRating, ['1', '2', '3', '4', '5'], true) ? (int)$rawRating : null;
    if ($rating === null) {
        $reviewErrors['rating'] = MSG_RATING;
    }

    $reviewTitle = $_POST['review_title'] ?? '';
    if (!is_string($reviewTitle)) {
        $reviewTitle = '';
        $reviewErrors['review_title'] = 'Please enter a valid review title.';
    } else {
        $reviewTitle = trim($reviewTitle);
        if (mb_strlen($reviewTitle, 'UTF-8') > REVIEW_TITLE_MAX_LENGTH) {
        $reviewErrors['review_title'] = 'Please keep the title to ' . REVIEW_TITLE_MAX_LENGTH . ' characters or fewer.';
        }
    }

    $reviewText = $_POST['review_text'] ?? '';
    if (!is_string($reviewText)) {
        $reviewText = '';
        $reviewErrors['review_text'] = 'Please enter valid review text.';
    } else {
        $reviewText = trim($reviewText);
        if (mb_strlen($reviewText, 'UTF-8') > REVIEW_MAX_LENGTH) {
        $reviewErrors['review_text'] = 'Please keep the review to ' . REVIEW_MAX_LENGTH . ' characters or fewer.';
        }
    }

    $photoError = null;
    $newPhotoUploads = validateReviewPhotoUploads($photoError);
    if ($photoError !== null) {
        $reviewErrors['review_photos'] = $photoError;
    }

    $requestedRemovalIds = $_POST['remove_photo_ids'] ?? [];
    if (!is_array($requestedRemovalIds)) {
        $requestedRemovalIds = [];
        $reviewErrors['review_photos'] = 'Please refresh the page and try again.';
    }
    $requestedRemovalIds = array_values(array_unique(array_filter(array_map(function ($value) {
        return is_string($value) && ctype_digit($value) ? (int)$value : 0;
    }, $requestedRemovalIds), function ($value) {
        return $value > 0;
    })));
    $photosToRemove = array_values(array_filter($currentPhotos, function ($photo) use ($requestedRemovalIds) {
        return in_array((int)$photo['id'], $requestedRemovalIds, true);
    }));
    $remainingPhotoCount = count($currentPhotos) - count($photosToRemove);
    if ($remainingPhotoCount + count($newPhotoUploads) > REVIEW_PHOTO_MAX_COUNT) {
        $reviewErrors['review_photos'] = 'You can upload a maximum of ' . REVIEW_PHOTO_MAX_COUNT . ' images per review.';
    }

    $reviewOld = [
        'rating' => $rating === null ? (is_string($rawRating) ? $rawRating : '') : (string)$rating,
        'review_title' => $reviewTitle,
        'review_text' => $reviewText,
    ];

    if ($reviewErrors) {
        $reviewFormError = 'Please correct the highlighted fields and try again.';
        http_response_code(422);
    } else {
        $formToken = $_POST['form_token'] ?? '';
        if (!is_string($formToken) || !consumeFormToken('review_' . $id, $formToken)) {
        abortRequest(409, MSG_DUPLICATE, $productUrl . '#reviews');
        }

        $newPhotoPaths = [];
        $reviewCommitted = false;
        try {
            foreach ($newPhotoUploads as $checkedUpload) {
                $newPhotoPaths[] = storeCheckedUpload($checkedUpload, 'review-photos', 'review');
            }
            $db->beginTransaction();
            if ($reviewAction === 'update_review') {
                $reviewId = (int)$currentReview['id'];
                $update = $db->prepare("UPDATE product_reviews SET rating = ?, review_title = ?, review_text = ? WHERE id = ? AND customer_id = ? AND product_id = ? AND order_id = ? AND deleted_at IS NULL");
                $update->execute([
                    $rating,
                    $reviewTitle === '' ? null : $reviewTitle,
                    $reviewText === '' ? null : $reviewText,
                    $reviewId,
                    $reviewCustomerId,
                    $id,
                    $reviewOrderId,
                ]);
            } else {
                $insert = $db->prepare("INSERT INTO product_reviews (product_id, customer_id, order_id, rating, review_title, review_text, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')");
                $insert->execute([
                    $id,
                    $reviewCustomerId,
                    $reviewOrderId,
                    $rating,
                    $reviewTitle === '' ? null : $reviewTitle,
                    $reviewText === '' ? null : $reviewText,
                ]);
                $reviewId = (int)$db->lastInsertId();
            }

            if ($photosToRemove) {
                $removeIds = array_map(function ($photo) {
                    return (int)$photo['id'];
                }, $photosToRemove);
                $placeholders = implode(',', array_fill(0, count($removeIds), '?'));
                $remove = $db->prepare("DELETE FROM product_review_images WHERE review_id = ? AND id IN ($placeholders)");
                $remove->execute(array_merge([$reviewId], $removeIds));
            }

            if ($newPhotoPaths) {
                $insertPhoto = $db->prepare("INSERT INTO product_review_images (review_id, image_path) VALUES (?, ?)");
                foreach ($newPhotoPaths as $photoPath) {
                    $insertPhoto->execute([$reviewId, $photoPath]);
                }
            }
            $db->commit();
            $reviewCommitted = true;
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (!$reviewCommitted) {
                foreach ($newPhotoPaths as $photoPath) {
                    deleteStoredUpload($photoPath);
                }
            }
            if ($e instanceof PDOException && $e->getCode() === '23000' && $reviewAction === 'submit_review') {
                $reviewFormError = 'You have already reviewed this product.';
                http_response_code(409);
            } else {
                logAppError('Saving customer review failed', $e);
                $reviewFormError = 'Something went wrong while submitting your review. Please try again.';
                http_response_code(500);
            }
        }

        if ($reviewCommitted) {
            foreach ($photosToRemove as $photo) {
                deleteStoredUpload($photo['image_path']);
            }
            if ($reviewAction === 'update_review') {
                logActivity($reviewCustomerId, 'REVIEW_UPDATED', 'Customer updated review for product ID ' . $id);
                setFlash('success', 'Your review has been updated successfully.');
            } else {
                logActivity($reviewCustomerId, 'REVIEW_SUBMITTED', 'Review submitted for product ID ' . $id . ' (' . $rating . ' stars)');
                setFlash('success', 'Your review has been submitted successfully.');
            }
            header("Location: " . $productUrl . "#reviews", true, 303);
            exit;
        }
    }
}

$reviewStats = getProductReviewStats($id);
$reviewRatingCounts = getProductReviewRatingCounts($id);
$rawRatingFilter = $_GET['rating'] ?? '';
$ratingFilter = is_string($rawRatingFilter) && preg_match('/^[1-5]$/', $rawRatingFilter) ? (int)$rawRatingFilter : null;
$rawReviewSort = $_GET['sort'] ?? '';
$reviewSort = is_string($rawReviewSort) && in_array($rawReviewSort, ['highest', 'lowest'], true) ? $rawReviewSort : 'newest';
$filteredReviewCount = $ratingFilter === null ? $reviewStats['count'] : $reviewRatingCounts[$ratingFilter];
$reviewPageSize = 10;
$reviewTotalPages = max(1, (int)ceil($filteredReviewCount / $reviewPageSize));
$rawReviewPage = $_GET['review_page'] ?? '1';
$reviewPage = is_string($rawReviewPage) && ctype_digit($rawReviewPage) ? max(1, (int)$rawReviewPage) : 1;
$reviewPage = min($reviewPage, $reviewTotalPages);
$approvedReviews = getApprovedReviews($id, $reviewPageSize, ($reviewPage - 1) * $reviewPageSize, $ratingFilter, $reviewSort);
$approvedReviewPhotos = getReviewPhotosByReviewIds(array_column($approvedReviews, 'id'));
$myReview = null;
$canReview = false;
$canEditReview = false;
$reviewToken = '';
$myReviewPhotos = [];
if ($isReviewCustomer) {
    try {
        if ($reviewOrderId < 1) {
            $ownReview = getCustomerReview($reviewCustomerId, $id);
            $reviewOrderId = $ownReview ? (int)($ownReview['order_id'] ?? 0) : findReviewableOrderId($reviewCustomerId, $id);
        }
        $myReview = $reviewOrderId > 0
            ? getCustomerReview($reviewCustomerId, $id, $reviewOrderId)
            : null;
        $canReview = $reviewOrderId > 0
            && !$myReview
            && getCustomerReview($reviewCustomerId, $id) === null
            && customerCanReviewDeliveredOrderProduct($reviewCustomerId, $reviewOrderId, $id);
        $canEditReview = $reviewOrderId > 0
            && $myReview
            && empty($myReview['deleted_at'])
            && customerCanReviewDeliveredOrderProduct($reviewCustomerId, $reviewOrderId, $id);
        if ($canReview || $canEditReview) {
            $reviewToken = generateFormToken('review_' . $id);
        }
        if ($myReview) {
            $myReviewPhotos = getReviewPhotos((int)$myReview['id']);
        }
    } catch (Exception $e) {
        logAppError('Loading customer review failed', $e);
    }
}

$relatedProducts = [];
if (!empty($product['category_id'])) {
    try {
        $relatedStmt = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.category_id = ? AND p.id <> ? AND p.status = 'active' ORDER BY p.id DESC LIMIT 4");
        $relatedStmt->execute([(int)$product['category_id'], $id]);
        $relatedProducts = $relatedStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        logAppError('Loading related products failed', $e);
    }
}
$seriesName = trim((string)($product['category_name'] ?? '')) !== '' ? (string)$product['category_name'] : 'General';
$statusChips = [
    'in_stock' => ['In stock', 'fa-circle-check', 'is-ok'],
    'low_stock' => ['Only ' . $stockQuantity . ' left', 'fa-triangle-exclamation', 'is-warn'],
    'out_of_stock' => ['Out of stock', 'fa-circle-xmark', 'is-bad'],
    'pre_order' => ['Pre-order', 'fa-calendar-check', 'is-warn'],
    'restocking' => ['Restocking', 'fa-bell', 'is-warn'],
];
$statusChip = $statusChips[$availabilityState] ?? $statusChips['in_stock'];
$statusTagClasses = [
    'in_stock' => 'is-in-stock',
    'low_stock' => 'is-low-stock',
    'out_of_stock' => 'is-out-of-stock',
    'pre_order' => 'is-pre-order',
    'restocking' => 'is-restocking',
];
$statusTagClass = $statusTagClasses[$availabilityState] ?? $statusTagClasses['in_stock'];
$availableText = $isPreOrder ? $availableQuantity . ' available for pre-order' : $availableQuantity . ' available';
$canBuy = !(function_exists('isAdminLoggedIn') && isAdminLoggedIn()) && $productAvailable && $availableQuantity > 0;

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="container pdp">

    <nav class="pdp-crumbs" aria-label="Breadcrumb">
        <ol>
            <li><a href="index.php">Products</a></li>
            <li><?php if (!empty($product['category_id'])): ?><a href="index.php?category=<?= (int)$product['category_id'] ?>"><?= htmlspecialchars($seriesName) ?></a><?php else: ?><span><?= htmlspecialchars($seriesName) ?></span><?php endif; ?></li>
            <li><span aria-current="page"><?= htmlspecialchars($product['name']) ?></span></li>
        </ol>
    </nav>

    <div class="pd-layout pdp-layout">

        <div class="pdp-tile<?= $isImageDimmed ? ' is-image-dimmed' : '' ?>">
            <div class="pdp-image-well">
                <?php if (!empty($product['image'])): ?>
                    <img src="../<?= htmlspecialchars($product['image']) ?>" alt="<?= htmlspecialchars($product['name']) ?>">
                <?php else: ?>
                    <i class="fa-solid fa-box-open ph-icon" aria-hidden="true"></i>
                <?php endif; ?>
            </div>
            <div class="pdp-image-controls">
                <span class="pc-stock-tag pdp-stock-status <?= htmlspecialchars($statusTagClass, ENT_QUOTES, 'UTF-8') ?>" role="status" aria-label="<?= htmlspecialchars($statusChip[0], ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid <?= htmlspecialchars($statusChip[1], ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i>
                    <span><?= htmlspecialchars($statusChip[0], ENT_QUOTES, 'UTF-8') ?></span>
                </span>
                <?php if (!isAdminLoggedIn() && $product['status'] === 'active'): ?>
                    <?= renderSaveButton($product) ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="pd-info pdp-info">
            <div class="pdp-chips">
                <?php if (!empty($product['category_id'])): ?>
                    <a class="pdp-chip pdp-chip-series" href="index.php?category=<?= (int)$product['category_id'] ?>"><?= htmlspecialchars($seriesName) ?></a>
                <?php else: ?>
                    <span class="pdp-chip pdp-chip-series"><?= htmlspecialchars($seriesName) ?></span>
                <?php endif; ?>
            </div>

            <h1><?= htmlspecialchars($product['name']) ?></h1>

            <a href="#reviews" class="pdp-rating">
                <?= renderReviewStars($reviewStats['average']) ?>
                <?php if ($reviewStats['count'] > 0): ?>
                    <span><?= number_format($reviewStats['average'], 1) ?> &middot; <?= (int)$reviewStats['count'] ?> review<?= $reviewStats['count'] === 1 ? '' : 's' ?></span>
                <?php else: ?>
                    <span>No reviews yet &middot; Be the first to review</span>
                <?php endif; ?>
            </a>

            <div class="pdp-price">₱<?= number_format($product['price'], 2) ?></div>

            <?php if (trim((string)($product['description'] ?? '')) !== ''): ?>
                <p class="pdp-desc"><?= nl2br(htmlspecialchars($product['description'])) ?></p>
            <?php endif; ?>

            <?php if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()): ?>
                <button disabled class="pdp-btn pdp-btn-secondary pdp-btn-block" title="Purchasing is disabled in Admin mode">
                    <i class="fa-solid fa-eye" aria-hidden="true"></i> Admin store preview (purchasing disabled)
                </button>
            <?php elseif (!$productAvailable): ?>
                <button disabled class="pdp-btn pdp-btn-secondary pdp-btn-block"><?= $availabilityState === 'restocking' ? 'Currently restocking' : ($availabilityState === 'out_of_stock' && $product['status'] === 'active' ? 'Currently out of stock' : 'No longer available for purchase') ?></button>
            <?php elseif ($isPreOrder && $availableQuantity === 0): ?>
                <button disabled class="pdp-btn pdp-btn-secondary pdp-btn-block">Maximum pre-order quantity reached</button>
            <?php elseif ($availableQuantity > 0): ?>
                <div id="pdPurchaseControls" class="pdp-buy">
                    <div class="pdp-qty">
                        <span class="pdp-label">Quantity</span>
                        <div class="stepper pdp-stepper" role="group" aria-label="Quantity">
                            <button type="button" id="pdQtyMinus" onclick="stepQty(-1)" disabled aria-label="Decrease quantity"><span aria-hidden="true">&minus;</span></button>
                            <input type="number" class="qty qty-input" id="pdQty" min="1" max="<?= $availableQuantity ?>" step="1" inputmode="numeric" value="1" required aria-label="Quantity" aria-describedby="pdAvailable" onfocus="this.select()">
                            <button type="button" id="pdQtyPlus" onclick="stepQty(1)" <?= $availableQuantity <= 1 ? 'disabled' : '' ?> aria-label="Increase quantity"><span aria-hidden="true">+</span></button>
                        </div>
                        <p class="pdp-available" id="pdAvailable"><?= htmlspecialchars($availableText) ?></p>
                    </div>

                    <div class="pdp-actions">
                        <button type="button" id="addToCartButton" onclick="addToCartQty(<?= (int)$product['id'] ?>, <?= htmlspecialchars(json_encode($product['name']), ENT_QUOTES) ?>)" class="pdp-btn pdp-btn-primary">
                            <i class="fa-solid fa-cart-plus" aria-hidden="true"></i> Add to cart
                        </button>
                        <a href="cart.php?action=buy_now&id=<?= (int)$product['id'] ?>&<?= csrfQuery() ?>" id="buyNowLink" class="pdp-btn pdp-btn-secondary">
                            <i class="fa-solid fa-bolt" aria-hidden="true"></i> Buy now
                        </a>
                    </div>
                </div>
                <p id="pdNoAdditionalStock" class="pdp-note" hidden>No additional units are available. <a href="cart.php">Review your cart</a>.</p>
            <?php elseif ($stockQuantity > 0): ?>
                <p class="pdp-note">No additional units are available.</p>
                <a href="cart.php" class="pdp-btn pdp-btn-secondary">Review cart</a>
            <?php else: ?>
                <button disabled class="pdp-btn pdp-btn-secondary pdp-btn-block">Currently out of stock</button>
            <?php endif; ?>

            <div class="pdp-accordions">
                <details class="pdp-acc">
                    <summary>Dimensions</summary>
                    <div class="pdp-acc-body"><p>Dimensions are not currently listed for this figure.</p></div>
                </details>
                <details class="pdp-acc">
                    <summary>Shipping info</summary>
                    <div class="pdp-acc-body"><p>Shipping fees and delivery estimates are calculated at checkout using your delivery region and order size.</p></div>
                </details>
                <details class="pdp-acc">
                    <summary>Returns</summary>
                    <div class="pdp-acc-body">
                        <p>You can cancel an order from Track Orders while it is still Placed. Once it moves to Processing or later, contact us with your order number.</p>
                        <p>If an item arrives incorrect, missing or damaged, contact us with your order number and details so the team can review it. See the <a href="terms.php">Terms of Service</a> for more.</p>
                    </div>
                </details>
            </div>
        </div>

    </div>

    <section class="rv" id="reviews" aria-labelledby="rvHeading">
        <div class="rv-head">
            <h2 id="rvHeading">Customer Reviews</h2>
            <?php if ($canReview || $canEditReview): ?>
                <a href="#reviewForm" class="rv-btn" aria-haspopup="dialog" aria-controls="reviewModal" aria-expanded="false"><i class="fa-solid fa-pen" aria-hidden="true"></i> <?= $canEditReview ? 'Edit your review' : 'Write a review' ?></a>
            <?php elseif (!$isReviewCustomer && !isAdminLoggedIn()): ?>
                <a href="login.php" class="rv-btn"><i class="fa-solid fa-pen" aria-hidden="true"></i> Write a review</a>
            <?php elseif ($isReviewCustomer && !$myReview): ?>
                <a href="#reviewNote" class="rv-btn is-muted" aria-describedby="reviewNote"><i class="fa-solid fa-pen" aria-hidden="true"></i> Write a review</a>
            <?php endif; ?>
        </div>

        <?php if ($reviewStats['count'] > 0): ?>
            <?php $rvTotal = (int)$reviewStats['count']; ?>
            <div class="rv-summary">
                <div class="rv-score">
                    <span class="rv-avg"><?= number_format($reviewStats['average'], 1) ?></span>
                    <?= renderReviewStars($reviewStats['average'], 'rv-stars-lg') ?>
                    <span class="rv-based">Based on <?= $rvTotal ?> review<?= $rvTotal === 1 ? '' : 's' ?></span>
                </div>
                <ul class="rv-bars" aria-label="Rating breakdown">
                    <?php for ($barStar = 5; $barStar >= 1; $barStar--): ?>
                        <?php $barCount = (int)$reviewRatingCounts[$barStar]; ?>
                        <li class="rv-bar-row">
                            <span class="rv-bar-label" aria-hidden="true"><?= $barStar ?> <i class="fa-solid fa-star"></i></span>
                            <span class="rv-track" aria-hidden="true"><span class="rv-fill" style="width: <?= round($barCount / $rvTotal * 100, 2) ?>%"></span></span>
                            <span class="rv-bar-count" aria-hidden="true"><?= $barCount ?></span>
                            <span class="rv-sr"><?= $barStar ?> star<?= $barStar === 1 ? '' : 's' ?>: <?= $barCount ?> review<?= $barCount === 1 ? '' : 's' ?></span>
                        </li>
                    <?php endfor; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($isReviewCustomer): ?>
            <?php if ($myReview): ?>
                <?php
                    $myStatus = !empty($myReview['deleted_at']) ? 'removed' : $myReview['status'];
                    $myTitle = trim((string)($myReview['review_title'] ?? ''));
                    $myText = trim((string)($myReview['review_text'] ?? ''));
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
                    <?= renderReviewStars($myReview['rating']) ?>
                    <?php if ($myText !== ''): ?><p class="review-text"><?= nl2br(htmlspecialchars($myText)) ?></p><?php endif; ?>
                    <?= renderReviewPhotoGallery($myReviewPhotos) ?>
                    <?php if ($myText === '' && !$myReviewPhotos): ?>
                        <span class="faint">Rating only</span>
                    <?php endif; ?>
                    <div class="faint" style="font-size: .84rem;"><i class="fa-solid fa-circle-info"></i> <?= htmlspecialchars($myStatusText) ?></div>
                </div>
            <?php endif; ?>
            <?php if ($canReview || $canEditReview): ?>
                <?php
                    $reviewActionValue = $canEditReview ? 'update_review' : 'submit_review';
                    $selectedRating = (string)($reviewOld['rating'] ?? ($myReview['rating'] ?? ''));
                    $formReviewTitle = $reviewOld['review_title'] ?? ($myReview['review_title'] ?? '');
                    $formReviewText = $reviewOld['review_text'] ?? ($myReview['review_text'] ?? '');
                ?>
                <?php
                    $rfPhotos = [];
                    if ($canEditReview) {
                        foreach ($myReviewPhotos as $photo) {
                            $photoPathIsSafe = strpos($photo['image_path'], 'assets/uploads/review-photos/') === 0
                                && strpos($photo['image_path'], '..') === false
                                && is_file(__DIR__ . '/../' . $photo['image_path']);
                            if ($photoPathIsSafe) {
                                $rfPhotos[] = ['id' => (int)$photo['id'], 'url' => '../' . $photo['image_path']];
                            }
                        }
                    }
                    $rfOpen = $reviewFormError !== '' || !empty($reviewErrors);
                ?>
                <div class="rf-modal<?= $rfOpen ? ' is-open' : '' ?>" id="reviewModal"<?= $rfOpen ? '' : ' hidden' ?>>
                <form method="POST" enctype="multipart/form-data" action="<?= htmlspecialchars($productUrl) ?>#reviews" class="rf" id="reviewForm" role="dialog" aria-modal="true" aria-labelledby="rfTitle" tabindex="-1" data-photos="<?= htmlspecialchars(json_encode($rfPhotos), ENT_QUOTES, 'UTF-8') ?>" data-max-photos="<?= (int)REVIEW_PHOTO_MAX_COUNT ?>" data-max-bytes="<?= (int)REVIEW_PHOTO_MAX_BYTES ?>">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $reviewActionValue ?>">
                    <input type="hidden" name="form_token" value="<?= htmlspecialchars($reviewToken) ?>">
                    <input type="hidden" name="order_id" value="<?= (int)$reviewOrderId ?>">

                    <div class="rf-head">
                        <h3 id="rfTitle"><?= $canEditReview ? 'Edit your review' : 'Write your review' ?></h3>
                        <button type="button" class="rf-close aqua-close-orb" data-rf-close aria-label="Close review form"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                    </div>

                    <div class="rf-product">
                        <span class="rf-thumb">
                            <?php if (!empty($product['image'])): ?>
                                <img src="../<?= htmlspecialchars($product['image']) ?>" alt="">
                            <?php else: ?>
                                <i class="fa-solid fa-box-open" aria-hidden="true"></i>
                            <?php endif; ?>
                        </span>
                        <span class="rf-product-text">
                            <strong><?= htmlspecialchars($product['name']) ?></strong>
                            <span><?= htmlspecialchars($seriesName) ?></span>
                        </span>
                    </div>

                    <?= alertBox('error', $reviewFormError) ?>

                    <div class="rf-field">
                        <span class="rf-label" id="rfRatingLabel">Rating <span class="rf-note rf-required">(Required)</span></span>
                        <div class="rf-stars" id="rfStars" role="radiogroup" aria-labelledby="rfRatingLabel" aria-describedby="rfRatingText">
                            <?php for ($star = 1; $star <= 5; $star++): ?>
                                <button type="button" class="rf-star" role="radio" aria-checked="<?= $selectedRating === (string)$star ? 'true' : 'false' ?>" aria-label="<?= $star ?> star<?= $star === 1 ? '' : 's' ?>" data-value="<?= $star ?>" tabindex="-1"><i class="fa-regular fa-star" aria-hidden="true"></i></button>
                            <?php endfor; ?>
                            <span class="rf-rating-text" id="rfRatingText" aria-live="polite"></span>
                        </div>
                        <input type="hidden" name="rating" id="rfRatingInput" value="<?= htmlspecialchars($selectedRating) ?>">
                        <div role="alert"><?= fieldError($reviewErrors, 'rating') ?></div>
                    </div>

                    <div class="rf-field">
                        <label class="rf-label" for="review_text">Review <span class="rf-note">(Optional)</span></label>
                        <div class="rf-textarea">
                            <textarea id="review_text" name="review_text" rows="5" maxlength="<?= REVIEW_MAX_LENGTH ?>" placeholder="What did you like or dislike about this product?" aria-describedby="rfCount"<?= invalidAttr($reviewErrors, 'review_text') ?><?= $reviewErrors && !empty($reviewErrors['review_text']) ? ' class="is-invalid"' : '' ?>><?= htmlspecialchars((string)$formReviewText) ?></textarea>
                            <span class="rf-count" id="rfCount" data-max="<?= (int)REVIEW_MAX_LENGTH ?>">0 / <?= (int)REVIEW_MAX_LENGTH ?></span>
                        </div>
                        <div role="alert"><?= fieldError($reviewErrors, 'review_text') ?></div>
                    </div>

                    <div class="rf-field">
                        <span class="rf-label" id="rfPhotosLabel">Photos <span class="rf-note">(Optional, up to <?= (int)REVIEW_PHOTO_MAX_COUNT ?>)</span></span>
                        <div class="rf-slots" id="rfSlots" role="group" aria-labelledby="rfPhotosLabel" aria-describedby="rfPhotoHint"></div>
                        <input type="file" id="rfFile" name="review_photos[]" accept="image/jpeg,image/png,image/webp" multiple hidden>
                        <p class="rf-hint" id="rfPhotoHint">JPEG, PNG or WebP, up to <?= (int)round(REVIEW_PHOTO_MAX_BYTES / 1048576) ?> MB each</p>
                        <div class="rf-error" id="rfPhotoError" role="alert"><?= !empty($reviewErrors['review_photos']) ? '<i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> ' . htmlspecialchars($reviewErrors['review_photos']) : '' ?></div>
                    </div>

                    <div class="rf-actions">
                        <button type="submit" class="pdp-btn pdp-btn-primary" id="rfSubmit" data-review-submit disabled>
                            <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> <?= $canEditReview ? 'Save changes' : 'Submit review' ?>
                        </button>
                        <button type="button" class="pdp-btn pdp-btn-secondary" data-rf-close>Cancel</button>
                    </div>
                </form>
                </div>
                <?php if ($canEditReview): ?>
                    <form method="POST" action="<?= htmlspecialchars($productUrl) ?>#reviews" class="review-delete-form" data-confirm="Delete your review and its photos? This cannot be undone.">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete_review">
                        <input type="hidden" name="form_token" value="<?= htmlspecialchars($reviewToken) ?>">
                        <input type="hidden" name="order_id" value="<?= (int)$reviewOrderId ?>">
                        <button type="submit" class="btn btn-ghost btn-sm"><i class="fa-regular fa-trash-can"></i> Delete review</button>
                    </form>
                <?php endif; ?>
            <?php elseif (!$myReview): ?>
                <div class="subcard review-note" id="reviewNote">
                    <i class="fa-solid fa-circle-info"></i> You can write a review once an order containing this product has been delivered to you.
                </div>
            <?php endif; ?>
        <?php elseif (!isAdminLoggedIn()): ?>
            <div class="subcard review-note">
                <i class="fa-solid fa-right-to-bracket"></i> <a href="login.php">Log in</a> to review products you have received.
            </div>
        <?php endif; ?>


        <?php if ($reviewStats['count'] < 1): ?>
            <div class="rv-empty">
                <picture class="rv-empty-art" aria-hidden="true">
                    <img class="rv-empty-light" src="../assets/catalog/empty-reviews-light.jpeg" alt="">
                    <img class="rv-empty-dark" src="../assets/catalog/empty-reviews-dark.jpeg" alt="">
                </picture>
                <p>Be the first to review</p>
                <p class="rv-empty-copy">Share how this little one looks on your shelf.</p>
            </div>
        <?php else: ?>
            <form method="GET" action="product.php#reviews" class="rv-toolbar" id="rvFilters">
                <input type="hidden" name="id" value="<?= (int)$id ?>">
                <p class="rv-showing" role="status">Showing <?= (int)$filteredReviewCount ?> of <?= (int)$reviewStats['count'] ?> review<?= (int)$reviewStats['count'] === 1 ? '' : 's' ?></p>
                <div class="rv-tray">
                    <div class="rv-select">
                        <label for="rvRating">Rating</label>
                        <select id="rvRating" name="rating" onchange="this.form.submit()">
                            <option value="">All ratings</option>
                            <?php for ($optStar = 5; $optStar >= 1; $optStar--): ?>
                                <option value="<?= $optStar ?>"<?= $ratingFilter === $optStar ? ' selected' : '' ?>><?= $optStar ?> star<?= $optStar === 1 ? '' : 's' ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="rv-select">
                        <label for="rvSort">Sort</label>
                        <select id="rvSort" name="sort" onchange="this.form.submit()">
                            <option value="newest"<?= $reviewSort === 'newest' ? ' selected' : '' ?>>Newest</option>
                            <option value="highest"<?= $reviewSort === 'highest' ? ' selected' : '' ?>>Highest rated</option>
                            <option value="lowest"<?= $reviewSort === 'lowest' ? ' selected' : '' ?>>Lowest rated</option>
                        </select>
                    </div>
                </div>
                <noscript><button type="submit" class="rv-btn">Apply</button></noscript>
            </form>

            <?php if (empty($approvedReviews)): ?>
                <p class="rv-none">No reviews match this rating.</p>
            <?php else: ?>
                <div class="rv-list">
                    <?php foreach ($approvedReviews as $review): ?>
                        <?php
                            $rvText = trim((string)($review['review_text'] ?? ''));
                            $rvPhotos = $approvedReviewPhotos[(int)$review['id']] ?? [];
                        ?>
                        <article class="rv-item">
                            <div class="rv-item-top">
                                <strong class="rv-name"><?= htmlspecialchars($review['full_name']) ?></strong>
                                <time class="rv-date" datetime="<?= htmlspecialchars(date('Y-m-d', strtotime($review['created_at']))) ?>"><?= htmlspecialchars(date('M j, Y', strtotime($review['created_at']))) ?></time>
                            </div>
                            <?= renderReviewStars($review['rating']) ?>
                            <?php if ($rvText !== ''): ?><p class="rv-text"><?= nl2br(htmlspecialchars($rvText)) ?></p><?php endif; ?>
                            <?= renderReviewPhotoGallery($rvPhotos) ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php if ($reviewTotalPages > 1): ?>
                <?php
                    $reviewPageUrl = function ($page) use ($id, $ratingFilter, $reviewSort) {
                        $params = ['id' => (int)$id, 'review_page' => (int)$page];
                        if ($reviewSort !== 'newest') {
                            $params['sort'] = $reviewSort;
                        }
                        if ($ratingFilter !== null) {
                            $params['rating'] = $ratingFilter;
                        }
                        return 'product.php?' . http_build_query($params) . '#reviews';
                    };
                ?>
                <nav class="pager" aria-label="Customer review pages">
                    <?php if ($reviewPage > 1): ?><a class="pager-link" href="<?= htmlspecialchars($reviewPageUrl($reviewPage - 1)) ?>">&laquo; Prev</a><?php else: ?><span class="pager-link is-disabled">&laquo; Prev</span><?php endif; ?>
                    <?php for ($pageNumber = max(1, $reviewPage - 2); $pageNumber <= min($reviewTotalPages, $reviewPage + 2); $pageNumber++): ?>
                        <?php if ($pageNumber === $reviewPage): ?><span class="pager-link is-current" aria-current="page"><?= $pageNumber ?></span><?php else: ?><a class="pager-link" href="<?= htmlspecialchars($reviewPageUrl($pageNumber)) ?>"><?= $pageNumber ?></a><?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($reviewPage < $reviewTotalPages): ?><a class="pager-link" href="<?= htmlspecialchars($reviewPageUrl($reviewPage + 1)) ?>">Next &raquo;</a><?php else: ?><span class="pager-link is-disabled">Next &raquo;</span><?php endif; ?>
                </nav>
            <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php if ($relatedProducts): ?>
        <section class="pdp-related" aria-labelledby="pdpRelatedHeading">
            <div class="pdp-related-heading">
                <h2 id="pdpRelatedHeading">More from <?= htmlspecialchars($seriesName) ?></h2>
                <a class="link-arrow pdp-view-series" href="index.php?category=<?= (int)$product['category_id'] ?>">View series <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a>
            </div>
            <ul class="pdp-grid">
                <?php foreach ($relatedProducts as $related): ?>
                    <?php
                        $relatedDimmed = in_array(smisProductAvailabilityState($related), ['out_of_stock', 'restocking'], true);
                        $relatedAdminView = function_exists('isAdminLoggedIn') && isAdminLoggedIn();
                        $relatedCanBuy = smisProductIsPurchasable($related);
                    ?>
                    <li>
                        <article class="pdp-card<?= $relatedDimmed ? ' is-image-dimmed' : '' ?>" aria-label="<?= htmlspecialchars($related['name'] . ', ₱' . number_format((float)$related['price'], 2), ENT_QUOTES, 'UTF-8') ?>">
                            <a href="product.php?id=<?= (int)$related['id'] ?>" class="pdp-card-media" tabindex="-1" aria-hidden="true">
                                <?php if (!empty($related['image'])): ?>
                                    <img src="../<?= htmlspecialchars($related['image']) ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <i class="fa-solid fa-box-open ph-icon" aria-hidden="true"></i>
                                <?php endif; ?>
                            </a>
                            <?= renderSaveButton($related) ?>
                            <div class="pdp-card-body">
                                <span class="pdp-card-series"><?= htmlspecialchars($seriesName) ?></span>
                                <h3><a href="product.php?id=<?= (int)$related['id'] ?>"><?= htmlspecialchars($related['name']) ?></a></h3>
                                <div class="pdp-card-bottom">
                                    <span class="pdp-card-price">₱<?= number_format((float)$related['price'], 2) ?></span>
                                    <button type="button" class="cart-icon-btn" aria-label="<?= $relatedAdminView ? 'Cart disabled in Admin mode' : 'Add ' . htmlspecialchars($related['name'], ENT_QUOTES, 'UTF-8') . ' to cart' ?>" <?= ($relatedAdminView || !$relatedCanBuy) ? 'disabled aria-disabled="true"' : '' ?><?php if (!$relatedAdminView): ?> onclick='addToCart(<?= (int)$related['id'] ?>, <?= htmlspecialchars(json_encode($related['name']), ENT_QUOTES, 'UTF-8') ?>, this)'<?php endif; ?>>
                                        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
                                    </button>
                                </div>
                            </div>
                        </article>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</div>

<?php if ($canBuy): ?>
<div class="pdp-bar" id="pdpBar" hidden>
    <div class="pdp-bar-price"><span>Price</span><strong>₱<?= number_format($product['price'], 2) ?></strong></div>
    <button type="button" class="pdp-btn pdp-btn-primary" data-pdp-bar-add onclick="addToCartQty(<?= (int)$product['id'] ?>, <?= htmlspecialchars(json_encode($product['name']), ENT_QUOTES) ?>)">
        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i> Add to cart
    </button>
</div>
<?php endif; ?>

<script>
(function () {
    const form = document.getElementById('reviewForm');
    if (!form) return;

    const ratingLabels = ['Poor', 'Fair', 'Okay', 'Good', 'Great'];
    const stars = Array.from(form.querySelectorAll('.rf-star'));
    const ratingInput = document.getElementById('rfRatingInput');
    const ratingText = document.getElementById('rfRatingText');
    const submitButton = document.getElementById('rfSubmit');
    let rating = parseInt(ratingInput.value, 10) || 0;

    function paintStars(upTo) {
        stars.forEach(function (star, index) {
            const filled = index < upTo;
            star.classList.toggle('is-filled', filled);
            const icon = star.firstElementChild;
            icon.classList.toggle('fa-solid', filled);
            icon.classList.toggle('fa-regular', !filled);
        });
    }

    function setRating(value, focus) {
        rating = value;
        ratingInput.value = value ? String(value) : '';
        stars.forEach(function (star, index) {
            const checked = index + 1 === value;
            star.setAttribute('aria-checked', checked ? 'true' : 'false');
            star.tabIndex = checked || (!value && index === 0) ? 0 : -1;
        });
        paintStars(value);
        ratingText.textContent = value ? ratingLabels[value - 1] : '';
        submitButton.disabled = !value;
        if (focus && value) stars[value - 1].focus();
    }

    stars.forEach(function (star, index) {
        star.addEventListener('click', function () { setRating(index + 1, false); });
        star.addEventListener('mouseenter', function () { paintStars(index + 1); });
        star.addEventListener('mouseleave', function () { paintStars(rating); });
        star.addEventListener('keydown', function (event) {
            let next = null;
            if (event.key === 'ArrowRight' || event.key === 'ArrowUp') next = Math.min(5, (rating || index) + 1);
            else if (event.key === 'ArrowLeft' || event.key === 'ArrowDown') next = Math.max(1, (rating || index + 2) - 1);
            else if (event.key === ' ' || event.key === 'Enter') next = index + 1;
            if (next === null) return;
            event.preventDefault();
            setRating(next, true);
        });
    });
    setRating(rating, false);

    const textarea = document.getElementById('review_text');
    const count = document.getElementById('rfCount');
    function updateCount() {
        count.textContent = textarea.value.length + ' / ' + count.dataset.max;
    }
    textarea.addEventListener('input', updateCount);
    updateCount();

    const slotsBox = document.getElementById('rfSlots');
    const fileInput = document.getElementById('rfFile');
    const photoError = document.getElementById('rfPhotoError');
    const maxPhotos = parseInt(form.dataset.maxPhotos, 10) || 3;
    const maxBytes = parseInt(form.dataset.maxBytes, 10) || 5242880;
    const allowed = ['image/jpeg', 'image/png', 'image/webp'];
    let existing = [];
    try { existing = JSON.parse(form.dataset.photos || '[]'); } catch (e) { existing = []; }
    const removedIds = [];
    let newFiles = [];
    let previews = [];

    function showPhotoError(message) {
        photoError.textContent = '';
        if (message) {
            const icon = document.createElement('i');
            icon.className = 'fa-solid fa-circle-exclamation';
            icon.setAttribute('aria-hidden', 'true');
            photoError.appendChild(icon);
            photoError.appendChild(document.createTextNode(' ' + message));
        }
    }

    function syncFiles() {
        if (typeof DataTransfer === 'undefined') return;
        const transfer = new DataTransfer();
        newFiles.forEach(function (file) { transfer.items.add(file); });
        fileInput.files = transfer.files;
    }

    function syncRemoved() {
        form.querySelectorAll('input[data-removed-photo]').forEach(function (node) { node.remove(); });
        removedIds.forEach(function (id) {
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'remove_photo_ids[]';
            hidden.value = String(id);
            hidden.setAttribute('data-removed-photo', '1');
            form.appendChild(hidden);
        });
    }

    function filledSlot(src, label, onRemove) {
        const slot = document.createElement('div');
        slot.className = 'rf-slot is-filled';
        slot.setAttribute('role', 'listitem');
        const img = document.createElement('img');
        img.src = src;
        img.alt = label;
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'rf-slot-remove';
        remove.setAttribute('aria-label', 'Remove ' + label);
        remove.innerHTML = '<span aria-hidden="true"><i class="fa-solid fa-xmark"></i></span>';
        remove.addEventListener('click', onRemove);
        slot.appendChild(img);
        slot.appendChild(remove);
        return slot;
    }

    function renderSlots() {
        previews.forEach(function (url) { URL.revokeObjectURL(url); });
        previews = [];
        slotsBox.replaceChildren();
        slotsBox.setAttribute('role', 'list');
        let used = 0;
        existing.forEach(function (photo, index) {
            if (removedIds.indexOf(photo.id) !== -1) return;
            used++;
            slotsBox.appendChild(filledSlot(photo.url, 'current photo ' + used, function () {
                removedIds.push(photo.id);
                showPhotoError('');
                syncRemoved();
                renderSlots();
            }));
        });
        newFiles.forEach(function (file, index) {
            used++;
            const url = URL.createObjectURL(file);
            previews.push(url);
            slotsBox.appendChild(filledSlot(url, 'photo ' + file.name, function () {
                newFiles.splice(index, 1);
                showPhotoError('');
                syncFiles();
                renderSlots();
            }));
        });
        for (let i = used; i < maxPhotos; i++) {
            if (i === used) {
                const add = document.createElement('button');
                add.type = 'button';
                add.className = 'rf-slot rf-slot-add';
                add.setAttribute('role', 'listitem');
                add.innerHTML = '<span aria-hidden="true">+</span><span>Add photo</span>';
                add.setAttribute('aria-label', 'Add photo');
                add.addEventListener('click', function () { fileInput.click(); });
                slotsBox.appendChild(add);
            } else {
                const empty = document.createElement('div');
                empty.className = 'rf-slot rf-slot-empty';
                empty.setAttribute('role', 'listitem');
                empty.setAttribute('aria-hidden', 'true');
                slotsBox.appendChild(empty);
            }
        }
    }

    fileInput.addEventListener('change', function () {
        const picked = Array.from(fileInput.files || []);
        const kept = newFiles.slice();
        let message = '';
        const used = existing.filter(function (photo) { return removedIds.indexOf(photo.id) === -1; }).length + kept.length;
        let room = maxPhotos - used;
        picked.forEach(function (file) {
            if (kept.indexOf(file) !== -1) return;
            if (allowed.indexOf(file.type) === -1) {
                message = '\u201c' + file.name + '\u201d is not a JPEG, PNG or WebP image.';
            } else if (file.size > maxBytes) {
                message = '\u201c' + file.name + '\u201d is larger than ' + Math.round(maxBytes / 1048576) + ' MB.';
            } else if (room < 1) {
                message = 'You can add up to ' + maxPhotos + ' photos.';
            } else {
                kept.push(file);
                room--;
            }
        });
        newFiles = kept;
        syncFiles();
        showPhotoError(message);
        renderSlots();
    });

    syncRemoved();
    renderSlots();

    function fileSignature(file) {
        return [file.name, file.size, file.lastModified, file.type].join('|');
    }

    const initialRating = ratingInput.value;
    const initialReviewText = textarea.value;
    const initialFiles = Array.from(fileInput.files || []).map(fileSignature);
    const initialRemovedIds = removedIds.slice();

    function hasUnsavedChanges() {
        const currentFiles = newFiles.map(fileSignature);
        return ratingInput.value !== initialRating
            || textarea.value !== initialReviewText
            || currentFiles.join('\n') !== initialFiles.join('\n')
            || removedIds.join(',') !== initialRemovedIds.join(',');
    }

    function discardChanges() {
        textarea.value = initialReviewText;
        setRating(parseInt(initialRating, 10) || 0, false);
        newFiles = [];
        removedIds.splice(0, removedIds.length);
        fileInput.value = '';
        syncFiles();
        syncRemoved();
        showPhotoError('');
        renderSlots();
        updateCount();
    }

    const modal = document.getElementById('reviewModal');
    let opener = document.querySelector('a[href="#reviewForm"]');
    let modalIsOpen = !modal.hidden;
    let previousBodyOverflow = '';
    let previousHtmlOverflow = '';
    let closeTimer = null;
    if (modalIsOpen) {
        previousBodyOverflow = document.body.style.overflow;
        previousHtmlOverflow = document.documentElement.style.overflow;
        document.body.style.overflow = 'hidden';
        document.documentElement.style.overflow = 'hidden';
    }

    function focusIntoForm() {
        const target = stars.find(function (star) { return star.tabIndex === 0; }) || stars[0];
        target.focus({ preventScroll: true });
    }

    function openForm(trigger) {
        if (closeTimer !== null) {
            window.clearTimeout(closeTimer);
            closeTimer = null;
        }
        if (!modalIsOpen) {
            previousBodyOverflow = document.body.style.overflow;
            previousHtmlOverflow = document.documentElement.style.overflow;
            document.body.style.overflow = 'hidden';
            document.documentElement.style.overflow = 'hidden';
            modalIsOpen = true;
        }
        if (trigger) opener = trigger;
        modal.hidden = false;
        modal.inert = false;
        if (opener) opener.setAttribute('aria-expanded', 'true');
        modal.getBoundingClientRect();
        modal.classList.add('is-open');
        focusIntoForm();
    }

    function closeForm() {
        if (!modalIsOpen) return;
        if (hasUnsavedChanges() && !window.confirm('Discard changes?')) return;
        if (hasUnsavedChanges()) discardChanges();

        modalIsOpen = false;
        modal.classList.remove('is-open');
        modal.inert = true;
        document.body.style.overflow = previousBodyOverflow;
        document.documentElement.style.overflow = previousHtmlOverflow;
        if (opener) opener.setAttribute('aria-expanded', 'false');
        if (closeTimer !== null) window.clearTimeout(closeTimer);
        const delay = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 200;
        closeTimer = window.setTimeout(function () {
            if (!modalIsOpen) modal.hidden = true;
            closeTimer = null;
        }, delay);
        if (opener && opener.isConnected) opener.focus({ preventScroll: true });
    }

    document.querySelectorAll('a[href="#reviewForm"]').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            openForm(link);
        });
    });
    form.querySelectorAll('[data-rf-close]').forEach(function (button) {
        button.addEventListener('click', closeForm);
    });
    modal.addEventListener('click', function (event) {
        if (event.target === modal) closeForm();
    });
    modal.addEventListener('keydown', function (event) {
        if (!modalIsOpen) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeForm();
            return;
        }
        if (event.key !== 'Tab') return;

        const focusable = Array.from(form.querySelectorAll(
            'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter(function (element) {
            return element.tabIndex >= 0 && !element.hidden && element.getClientRects().length > 0;
        });
        if (!focusable.length) {
            event.preventDefault();
            form.focus();
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && (document.activeElement === first || !form.contains(document.activeElement))) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && (document.activeElement === last || !form.contains(document.activeElement))) {
            event.preventDefault();
            first.focus();
        }
    });
    if (modalIsOpen || window.location.hash === '#reviewForm') openForm(opener);

    form.addEventListener('submit', function () {
        submitButton.disabled = true;
        submitButton.textContent = 'Saving review...';
    });
})();
</script>

<script>
let pdMaxQty = <?= $availableQuantity ?>;
const pdProductName = <?= json_encode($product['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
let pdQty = 1;
let pdPurchaseInProgress = false;

function updatePdpBarVisibility() {
    const stickyBar = document.getElementById('pdpBar');
    const mainAddButton = document.getElementById('addToCartButton');
    if (!stickyBar || !mainAddButton) return;
    const isMobile = window.matchMedia('(max-width: 820px)').matches;
    stickyBar.hidden = !isMobile || pdMaxQty === 0 || mainAddButton.getBoundingClientRect().bottom >= 0;
}

if (document.getElementById('pdpBar')) {
    let pdpBarScrollPending = false;
    window.addEventListener('scroll', function () {
        if (pdpBarScrollPending) return;
        pdpBarScrollPending = true;
        window.requestAnimationFrame(function () {
            updatePdpBarVisibility();
            pdpBarScrollPending = false;
        });
    }, { passive: true });
    window.addEventListener('resize', updatePdpBarVisibility);
    updatePdpBarVisibility();
}

function selectedProductQuantity() {
    const input = document.getElementById('pdQty');
    const rawQuantity = input.value.trim();
    const quantity = input.valueAsNumber;
    let error = '';
    if (rawQuantity === '' || !Number.isFinite(quantity)) {
        error = 'Please enter a valid quantity.';
    } else if (!Number.isInteger(quantity)) {
        error = 'Please enter a whole number.';
    } else if (quantity < 1) {
        error = 'Quantity must be at least 1.';
    } else if (quantity > pdMaxQty) {
        error = 'Only ' + pdMaxQty + ' item(s) are available.';
    }

    if (error !== '') {
        input.setCustomValidity(error);
        input.reportValidity();
        return null;
    }

    input.setCustomValidity('');
    pdQty = quantity;
    return quantity;
}

function updateQuantityButtons() {
    const input = document.getElementById('pdQty');
    const minus = document.getElementById('pdQtyMinus');
    const plus = document.getElementById('pdQtyPlus');
    if (!input || !minus || !plus) return;
    if (pdPurchaseInProgress) {
        minus.disabled = true;
        plus.disabled = true;
        return;
    }
    const quantity = input.valueAsNumber;
    const isValidQuantity = Number.isInteger(quantity) && quantity >= 1 && quantity <= pdMaxQty;
    minus.disabled = isValidQuantity && quantity <= 1;
    plus.disabled = isValidQuantity && quantity >= pdMaxQty;
}

function updateAvailableQuantity(available) {
    if (!Number.isInteger(available) || available < 0) return;
    pdMaxQty = available;

    const input = document.getElementById('pdQty');
    const controls = document.getElementById('pdPurchaseControls');
    const noAdditionalStock = document.getElementById('pdNoAdditionalStock');
    if (!input || !controls || !noAdditionalStock) return;

    const availableLabel = document.getElementById('pdAvailable');
    if (availableLabel) {
        availableLabel.textContent = pdMaxQty + (<?= $isPreOrder ? 'true' : 'false' ?> ? ' available for pre-order' : ' available');
    }
    updatePdpBarVisibility();

    if (pdMaxQty === 0) {
        controls.hidden = true;
        noAdditionalStock.hidden = false;
        input.disabled = true;
        return;
    }

    input.max = String(pdMaxQty);
    if (!Number.isInteger(input.valueAsNumber) || input.valueAsNumber < 1 || input.valueAsNumber > pdMaxQty) {
        pdQty = Math.min(Math.max(1, pdQty), pdMaxQty);
        input.value = String(pdQty);
    } else {
        pdQty = input.valueAsNumber;
    }
    updateQuantityButtons();
}

function stepQty(delta) {
    const el = document.getElementById('pdQty');
    if (!el) return;
    const typedQuantity = el.valueAsNumber;
    const currentQuantity = Number.isInteger(typedQuantity) && typedQuantity >= 1 && typedQuantity <= pdMaxQty ? typedQuantity : pdQty;
    pdQty = Math.max(1, Math.min(pdMaxQty || 1, currentQuantity + delta));
    el.value = String(pdQty);
    el.setCustomValidity('');
    updateQuantityButtons();
}

const pdQtyInput = document.getElementById('pdQty');
if (pdQtyInput) {
    pdQtyInput.addEventListener('input', function () {
        this.setCustomValidity('');
        const quantity = this.valueAsNumber;
        if (Number.isInteger(quantity) && quantity >= 1 && quantity <= pdMaxQty) {
            pdQty = quantity;
        }
        updateQuantityButtons();
    });
}

async function addQuantityToCart(productId, quantity) {
    const body = new URLSearchParams({
        action: 'add_quantity',
        id: String(productId),
        quantity: String(quantity),
        csrf_token: window.CSRF_TOKEN
    });
    const response = await fetch('cart.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        credentials: 'same-origin',
        body
    });
    const data = await response.json().catch(() => ({ success: false, message: 'Something went wrong. Please try again later.' }));
    return response.ok && data.success ? data : {
        success: false,
        available: data.available,
        message: data.message || 'Unable to add this quantity to your cart.'
    };
}

function setPurchaseBusy(isBusy) {
    pdPurchaseInProgress = isBusy;
    const addButton = document.getElementById('addToCartButton');
    const buyButton = document.getElementById('buyNowLink');
    const input = document.getElementById('pdQty');
    if (addButton) addButton.disabled = isBusy;
    document.querySelectorAll('[data-pdp-bar-add]').forEach(button => { button.disabled = isBusy; });
    if (input) input.disabled = isBusy || pdMaxQty < 1;
    if (buyButton) {
        if (isBusy) {
            buyButton.setAttribute('aria-disabled', 'true');
        } else {
            buyButton.removeAttribute('aria-disabled');
        }
    }
    updateQuantityButtons();
}

function updateCartBadge(cartCount) {
    document.querySelectorAll('.cart-badge').forEach(badge => {
        badge.textContent = cartCount;
    });
}

async function addToCartQty(productId, productName) {
    if (pdPurchaseInProgress) return;
    const quantity = selectedProductQuantity();
    if (quantity === null) return;

    setPurchaseBusy(true);
    try {
        const data = await addQuantityToCart(productId, quantity);
        if (data.success) {
            updateCartBadge(data.cartCount);
            updateAvailableQuantity(data.available);
            showToast(quantity > 1 ? productName + ' ×' + quantity : productName);
        } else {
            updateAvailableQuantity(data.available);
            showToast(productName, data.message);
        }
    } catch (err) {
        console.error('Add to cart error:', err);
        showToast(productName, 'Something went wrong. Please try again.');
    } finally {
        setPurchaseBusy(false);
    }
}

(function () {
    const buy = document.getElementById('buyNowLink');
    if (!buy) return;
    buy.addEventListener('click', async function (e) {
        e.preventDefault();
        if (pdPurchaseInProgress) return;
        const quantity = selectedProductQuantity();
        if (quantity === null) return;

        setPurchaseBusy(true);
        try {
            const data = await addQuantityToCart(<?= (int)$product['id'] ?>, quantity);
            if (!data.success) {
                updateAvailableQuantity(data.available);
                showToast(pdProductName, data.message);
                return;
            }
            updateCartBadge(data.cartCount);
            window.location.href = 'checkout.php';
        } catch (err) {
            console.error('Buy now quantity update error:', err);
            showToast(pdProductName, 'Something went wrong. Please try again.');
        } finally {
            setPurchaseBusy(false);
        }
    });
})();

updateQuantityButtons();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
