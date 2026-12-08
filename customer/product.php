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
    } elseif ($currentReview) {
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
                $update = $db->prepare("UPDATE product_reviews SET rating = ?, review_title = ?, review_text = ?, status = 'pending', moderated_by = NULL, moderated_at = NULL WHERE id = ? AND customer_id = ? AND product_id = ? AND order_id = ? AND deleted_at IS NULL");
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
$filteredReviewCount = $ratingFilter === null ? $reviewStats['count'] : $reviewRatingCounts[$ratingFilter];
$reviewPageSize = 10;
$reviewTotalPages = max(1, (int)ceil($filteredReviewCount / $reviewPageSize));
$rawReviewPage = $_GET['review_page'] ?? '1';
$reviewPage = is_string($rawReviewPage) && ctype_digit($rawReviewPage) ? max(1, (int)$rawReviewPage) : 1;
$reviewPage = min($reviewPage, $reviewTotalPages);
$approvedReviews = getApprovedReviews($id, $reviewPageSize, ($reviewPage - 1) * $reviewPageSize, $ratingFilter);
$approvedReviewPhotos = getReviewPhotosByReviewIds(array_column($approvedReviews, 'id'));
$myReview = null;
$canReview = false;
$canEditReview = false;
$reviewToken = '';
$myReviewPhotos = [];
if ($isReviewCustomer) {
    try {
        $myReview = $reviewOrderId > 0
            ? getCustomerReview($reviewCustomerId, $id, $reviewOrderId)
            : null;
        $canReview = $reviewOrderId > 0
            && !$myReview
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

require_once __DIR__ . '/includes/header.php';
?>
<?php
    $stockQty = (int)$product['stock_quantity'];
    $stockPresentation = [
        'in_stock' => ['in', 'In stock'],
        'low_stock' => ['low', 'Low stock'],
        'out_of_stock' => ['out', 'Out of stock'],
        'pre_order' => ['in', 'Pre-order'],
        'restocking' => ['out', 'Restocking'],
    ];
    [$stockClass, $stockLabel] = $stockPresentation[$availabilityState];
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
                        <?= !$productAvailable ? ($availabilityState === 'restocking' ? 'Temporarily unavailable while restocking' : ($availabilityState === 'out_of_stock' && $product['status'] === 'active' ? 'Out of stock' : 'No longer available for purchase')) : ($isPreOrder ? ($availableQuantity > 0 ? 'Available for pre-order' : 'Maximum pre-order quantity reached') : ($stockQuantity > 0 ? ($availableQuantity > 0 ? $availableQuantity . ' units available to add' : 'No additional units available') : 'Out of stock')) ?>
                    </p>
                </div>
            </div>

            <?php if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()): ?>
                <button disabled class="btn btn-secondary btn-block btn-lg" title="Purchasing is disabled in Admin mode">
                    <i class="fa-solid fa-eye"></i> Admin store preview (purchasing disabled)
                </button>
            <?php elseif (!$productAvailable): ?>
                <button disabled class="btn btn-secondary btn-block btn-lg"><?= $availabilityState === 'restocking' ? 'Currently restocking' : ($availabilityState === 'out_of_stock' && $product['status'] === 'active' ? 'Currently out of stock' : 'No longer available for purchase') ?></button>
            <?php elseif ($isPreOrder && $availableQuantity === 0): ?>
                <button disabled class="btn btn-secondary btn-block btn-lg">Maximum pre-order quantity reached</button>
            <?php elseif ($availableQuantity > 0): ?>
                    <div id="pdPurchaseControls">
                        <div class="label" style="margin-bottom:.5rem;">Quantity</div>
                        <div class="stepper" style="margin-bottom: 1.1rem;" role="group" aria-label="Quantity">
                            <button type="button" id="pdQtyMinus" onclick="stepQty(-1)" disabled aria-label="Decrease quantity">&minus;</button>
                            <input type="number" class="qty qty-input" id="pdQty" min="1" max="<?= $availableQuantity ?>" step="1" inputmode="numeric" value="1" required aria-label="Quantity" onfocus="this.select()">
                            <button type="button" id="pdQtyPlus" onclick="stepQty(1)" <?= $availableQuantity <= 1 ? 'disabled' : '' ?> aria-label="Increase quantity">+</button>
                        </div>

                        <div class="buy-row">
                            <button type="button" id="addToCartButton" onclick="addToCartQty(<?= (int)$product['id'] ?>, <?= htmlspecialchars(json_encode($product['name']), ENT_QUOTES) ?>)" class="btn btn-secondary">
                                <i class="fa-solid fa-cart-plus"></i> Add to cart
                            </button>
                            <a href="cart.php?action=buy_now&id=<?= (int)$product['id'] ?>&<?= csrfQuery() ?>" id="buyNowLink" class="btn btn-primary">
                                <i class="fa-solid fa-bolt"></i> Buy now
                            </a>
                        </div>
                </div>
                    <p id="pdNoAdditionalStock" class="faint" hidden>No additional units are available. <a href="cart.php">Review your cart</a>.</p>
            <?php elseif ($stockQuantity > 0): ?>
                    <p class="faint">No additional units are available.</p>
                <a href="cart.php" class="btn btn-secondary">Review cart</a>
            <?php else: ?>
                <button disabled class="btn btn-secondary btn-block btn-lg">
                    Currently out of stock
                </button>
            <?php endif; ?>
            <?php if (!isAdminLoggedIn() && $product['status'] === 'active'): ?>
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
                    <?= renderStars($myReview['rating']) ?>
                    <?php if ($myTitle !== ''): ?><h3 class="customer-review-title"><?= htmlspecialchars($myTitle) ?></h3><?php endif; ?>
                    <?php if ($myText !== ''): ?><p class="review-text"><?= nl2br(htmlspecialchars($myText)) ?></p><?php endif; ?>
                    <?= renderReviewPhotoGallery($myReviewPhotos) ?>
                    <?php if ($myTitle === '' && $myText === '' && !$myReviewPhotos): ?>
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
                <form method="POST" enctype="multipart/form-data" action="<?= htmlspecialchars($productUrl) ?>#reviews" class="subcard review-form" id="reviewForm">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $reviewActionValue ?>">
                    <input type="hidden" name="form_token" value="<?= htmlspecialchars($reviewToken) ?>">
                    <input type="hidden" name="order_id" value="<?= (int)$reviewOrderId ?>">
                    <h3><?= $canEditReview ? 'Edit your review' : 'Write a review' ?></h3>
                    <?= alertBox('error', $reviewFormError) ?>
                    <div class="field">
                        <span class="label" id="ratingLabel">Your rating <span class="faint">(required)</span></span>
                        <div class="rating-input" id="ratingGroup" role="radiogroup" aria-labelledby="ratingLabel" data-validate-hidden>
                            <?php for ($star = 5; $star >= 1; $star--): ?>
                                <input type="radio" id="rating<?= $star ?>" name="rating" value="<?= $star ?>" required data-error-target="#ratingGroup" data-msg-required="Please select a valid rating." <?= $selectedRating === (string)$star ? 'checked' : '' ?>>
                                <label for="rating<?= $star ?>" title="<?= $star ?> star<?= $star === 1 ? '' : 's' ?>"><i class="fa-solid fa-star"></i></label>
                            <?php endfor; ?>
                        </div>
                        <?= fieldError($reviewErrors, 'rating') ?>
                    </div>
                    <div class="field">
                        <label for="review_title">Review title <span class="faint">(optional)</span></label>
                        <input id="review_title" name="review_title" type="text" maxlength="<?= REVIEW_TITLE_MAX_LENGTH ?>" value="<?= htmlspecialchars((string)$formReviewTitle) ?>" placeholder="Summarize your experience" class="input<?= invalidClass($reviewErrors, 'review_title') ?>"<?= invalidAttr($reviewErrors, 'review_title') ?>>
                        <?= fieldError($reviewErrors, 'review_title') ?>
                    </div>
                    <div class="field">
                        <label for="review_text">Your review <span class="faint">(optional)</span></label>
                        <textarea id="review_text" name="review_text" rows="4" maxlength="<?= REVIEW_MAX_LENGTH ?>" data-counter placeholder="What did you like or dislike about this product?" class="textarea<?= invalidClass($reviewErrors, 'review_text') ?>"<?= invalidAttr($reviewErrors, 'review_text') ?>><?= htmlspecialchars((string)$formReviewText) ?></textarea>
                        <?= fieldError($reviewErrors, 'review_text') ?>
                    </div>
                    <div class="field">
                        <label for="review_photos">Photos <span class="faint">(optional, up to <?= REVIEW_PHOTO_MAX_COUNT ?>)</span></label>
                        <input id="review_photos" name="review_photos[]" type="file" accept="image/jpeg,image/png,image/webp" multiple>
                        <span class="faint">JPEG, PNG or WebP. Maximum <?= round(REVIEW_PHOTO_MAX_BYTES / 1048576) ?> MB per image.</span>
                        <div class="review-photo-preview" id="reviewPhotoPreview" aria-live="polite"></div>
                        <?= fieldError($reviewErrors, 'review_photos') ?>
                    </div>
                    <?php if ($canEditReview && $myReviewPhotos): ?>
                        <fieldset class="review-existing-photos">
                            <legend>Current photos</legend>
                            <div class="review-photo-manage-grid">
                                <?php foreach ($myReviewPhotos as $photo): ?>
                                    <?php
                                        $photoUrl = '../' . $photo['image_path'];
                                        $photoPathIsSafe = strpos($photo['image_path'], 'assets/uploads/review-photos/') === 0
                                            && strpos($photo['image_path'], '..') === false
                                            && is_file(__DIR__ . '/../' . $photo['image_path']);
                                    ?>
                                    <?php if ($photoPathIsSafe): ?>
                                        <label class="review-photo-manage">
                                            <img src="<?= htmlspecialchars($photoUrl) ?>" alt="Current review photo">
                                            <span><input type="checkbox" name="remove_photo_ids[]" value="<?= (int)$photo['id'] ?>"> Remove</span>
                                        </label>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                    <?php endif; ?>
                    <div class="review-form-actions">
                        <button type="submit" class="btn btn-primary" data-review-submit>
                            <i class="fa-solid fa-paper-plane"></i> <?= $canEditReview ? 'Save changes' : 'Submit review' ?>
                        </button>
                        <?php if ($canEditReview): ?>
                            <a href="reviews.php" class="btn btn-ghost">My Reviews</a>
                        <?php endif; ?>
                    </div>
                </form>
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
                <div class="subcard review-note">
                    <i class="fa-solid fa-circle-info"></i> You can write a review once an order containing this product has been delivered to you.
                </div>
            <?php endif; ?>
        <?php elseif (!isAdminLoggedIn()): ?>
            <div class="subcard review-note">
                <i class="fa-solid fa-right-to-bracket"></i> <a href="login.php">Log in</a> to review products you have received.
            </div>
        <?php endif; ?>

        <nav class="review-filters" aria-label="Filter customer reviews by rating">
            <a href="product.php?id=<?= (int)$id ?>#reviews" class="<?= $ratingFilter === null ? 'active' : '' ?>">All Ratings (<?= (int)$reviewStats['count'] ?>)</a>
            <?php for ($filterStar = 5; $filterStar >= 1; $filterStar--): ?>
                <a href="product.php?id=<?= (int)$id ?>&rating=<?= $filterStar ?>#reviews" class="<?= $ratingFilter === $filterStar ? 'active' : '' ?>"><?= $filterStar ?> Star<?= $filterStar === 1 ? '' : 's' ?> (<?= (int)$reviewRatingCounts[$filterStar] ?>)</a>
            <?php endfor; ?>
        </nav>

        <?php if (empty($approvedReviews)): ?>
            <p class="muted review-empty"><?= $ratingFilter === null ? 'Be the first to share your thoughts about this product.' : 'No reviews found for this rating.' ?></p>
        <?php else: ?>
            <div class="review-list">
                <?php foreach ($approvedReviews as $review): ?>
                    <article class="review-item">
                        <div class="review-top">
                            <div>
                                <strong><?= htmlspecialchars($review['full_name']) ?></strong>
                                <?php if (!empty($review['verified_purchase'])): ?><span class="tag review-verified">Verified purchase</span><?php endif; ?>
                            </div>
                            <span class="faint" style="font-size: .8rem;"><?= htmlspecialchars(date('M j, Y', strtotime($review['created_at']))) ?></span>
                        </div>
                        <?= renderStars($review['rating']) ?>
                        <?php if (trim((string)($review['review_title'] ?? '')) !== ''): ?><h3 class="customer-review-title"><?= htmlspecialchars($review['review_title']) ?></h3><?php endif; ?>
                        <?php if (trim((string)($review['review_text'] ?? '')) !== ''): ?><p class="review-text"><?= nl2br(htmlspecialchars($review['review_text'])) ?></p><?php endif; ?>
                        <?= renderReviewPhotoGallery($approvedReviewPhotos[(int)$review['id']] ?? []) ?>
                        <?php if (trim((string)($review['review_title'] ?? '')) === '' && trim((string)($review['review_text'] ?? '')) === '' && empty($approvedReviewPhotos[(int)$review['id']])): ?>
                            <span class="faint">Rating only</span>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($reviewTotalPages > 1): ?>
                <?php
                    $reviewPageUrl = function ($page) use ($id, $ratingFilter) {
                        $params = ['id' => (int)$id, 'review_page' => (int)$page];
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
    </section>
</div>

<script>
const reviewPhotoInput = document.getElementById('review_photos');
const reviewPhotoPreview = document.getElementById('reviewPhotoPreview');
const reviewPhotoPreviewUrls = [];

if (reviewPhotoInput && reviewPhotoPreview) {
    function renderReviewPhotoSelection() {
        reviewPhotoPreviewUrls.forEach(url => URL.revokeObjectURL(url));
        reviewPhotoPreviewUrls.length = 0;
        reviewPhotoPreview.replaceChildren();

        const remainingExisting = document.querySelectorAll('.review-existing-photos input[name="remove_photo_ids[]"]:checked').length
            ? <?= count($myReviewPhotos) ?> - document.querySelectorAll('.review-existing-photos input[name="remove_photo_ids[]"]:checked').length
            : <?= count($myReviewPhotos) ?>;
        const selectedFiles = Array.from(reviewPhotoInput.files || []);
        const totalCount = remainingExisting + selectedFiles.length;

        selectedFiles.forEach((file, index) => {
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return;
            const url = URL.createObjectURL(file);
            reviewPhotoPreviewUrls.push(url);
            const item = document.createElement('div');
            item.className = 'review-photo-preview-item';
            const image = document.createElement('img');
            image.src = url;
            image.alt = 'Selected review photo preview';
            const removeButton = document.createElement('button');
            removeButton.type = 'button';
            removeButton.className = 'review-photo-preview-remove';
            removeButton.setAttribute('aria-label', 'Remove selected photo');
            removeButton.textContent = 'Remove';
            removeButton.addEventListener('click', function () {
                if (typeof DataTransfer === 'undefined') return;
                const transfer = new DataTransfer();
                Array.from(reviewPhotoInput.files).forEach((selectedFile, selectedIndex) => {
                    if (selectedIndex !== index) transfer.items.add(selectedFile);
                });
                reviewPhotoInput.files = transfer.files;
                renderReviewPhotoSelection();
            });
            item.appendChild(image);
            item.appendChild(removeButton);
            reviewPhotoPreview.appendChild(item);
        });

        if (selectedFiles.length > <?= REVIEW_PHOTO_MAX_COUNT ?> || totalCount > <?= REVIEW_PHOTO_MAX_COUNT ?>) {
            reviewPhotoInput.setCustomValidity('You can upload a maximum of <?= REVIEW_PHOTO_MAX_COUNT ?> images per review.');
        } else if (selectedFiles.some(file => file.size > <?= REVIEW_PHOTO_MAX_BYTES ?>)) {
            reviewPhotoInput.setCustomValidity('The uploaded image exceeds the maximum allowed file size.');
        } else if (selectedFiles.some(file => !['image/jpeg', 'image/png', 'image/webp'].includes(file.type))) {
            reviewPhotoInput.setCustomValidity('Please upload a valid image file.');
        } else {
            reviewPhotoInput.setCustomValidity('');
        }
    }

    reviewPhotoInput.addEventListener('change', renderReviewPhotoSelection);
    document.querySelectorAll('.review-existing-photos input[name="remove_photo_ids[]"]').forEach(function (checkbox) {
        checkbox.addEventListener('change', renderReviewPhotoSelection);
    });
}

const reviewForm = document.getElementById('reviewForm');
if (reviewForm) {
    reviewForm.addEventListener('submit', function () {
        const submitButton = this.querySelector('[data-review-submit]');
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Saving review...';
        }
    });
}
</script>

<script>
let pdMaxQty = <?= $availableQuantity ?>;
const pdProductName = <?= json_encode($product['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
let pdQty = 1;
let pdPurchaseInProgress = false;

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

<?php require_once __DIR__ . '/includes/footer.php'; ?>
