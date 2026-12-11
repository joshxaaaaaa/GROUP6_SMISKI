<?php

function getProductReviewStats($productId) {
    ensureStoreSchema();
    try {
        $stmt = getDB()->prepare("SELECT COUNT(*) AS review_count, AVG(rating) AS avg_rating FROM product_reviews WHERE product_id = ? AND status = 'approved' AND deleted_at IS NULL");
        $stmt->execute([(int)$productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['count' => (int)$row['review_count'], 'average' => $row['review_count'] ? round((float)$row['avg_rating'], 1) : 0.0];
    } catch (Exception $e) {
        logAppError('Loading review stats failed', $e);
        return ['count' => 0, 'average' => 0.0];
    }
}

function getProductReviewRatingCounts($productId) {
    ensureStoreSchema();
    $counts = array_fill(1, 5, 0);
    try {
        $stmt = getDB()->prepare("SELECT rating, COUNT(*) AS review_count FROM product_reviews WHERE product_id = ? AND status = 'approved' AND deleted_at IS NULL GROUP BY rating");
        $stmt->execute([(int)$productId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rating = (int)$row['rating'];
            if ($rating >= 1 && $rating <= 5) {
                $counts[$rating] = (int)$row['review_count'];
            }
        }
    } catch (Exception $e) {
        logAppError('Loading review rating counts failed', $e);
    }
    return $counts;
}

function getApprovedReviews($productId, $limit = 10, $offset = 0, $rating = null, $sort = 'newest') {
    ensureStoreSchema();
    try {
        $where = "WHERE r.product_id = ? AND r.status = 'approved' AND r.deleted_at IS NULL";
        $params = [(int)$productId];
        if (in_array((int)$rating, [1, 2, 3, 4, 5], true)) {
            $where .= ' AND r.rating = ?';
            $params[] = (int)$rating;
        }
        $limit = max(1, min(100, (int)$limit));
        $offset = max(0, (int)$offset);
        $orderBy = [
            'highest' => 'r.rating DESC, r.created_at DESC, r.id DESC',
            'lowest' => 'r.rating ASC, r.created_at DESC, r.id DESC',
        ][$sort] ?? 'r.created_at DESC, r.id DESC';
        $sql = "SELECT r.id, r.product_id, r.customer_id, r.rating, r.review_title, r.review_text, r.created_at, u.full_name,
                    EXISTS (
                        SELECT 1
                        FROM order_items oi
                        INNER JOIN orders o ON o.id = oi.order_id
                        WHERE o.customer_id = r.customer_id
                          AND o.status = 'delivered'
                          AND oi.product_id = r.product_id
                    ) AS verified_purchase
                FROM product_reviews r
                INNER JOIN users u ON u.id = r.customer_id
                $where
                ORDER BY $orderBy
                LIMIT $limit OFFSET $offset";
        $stmt = getDB()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        logAppError('Loading reviews failed', $e);
        return [];
    }
}

function getReviewPhotosByReviewIds(array $reviewIds) {
    ensureStoreSchema();
    $reviewIds = array_values(array_unique(array_filter(array_map('intval', $reviewIds), function ($id) {
        return $id > 0;
    })));
    if (!$reviewIds) {
        return [];
    }
    try {
        $placeholders = implode(',', array_fill(0, count($reviewIds), '?'));
        $stmt = getDB()->prepare("SELECT id, review_id, image_path, created_at FROM product_review_images WHERE review_id IN ($placeholders) ORDER BY review_id, id");
        $stmt->execute($reviewIds);
        $photos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $photo) {
            $photos[(int)$photo['review_id']][] = $photo;
        }
        return $photos;
    } catch (Exception $e) {
        logAppError('Loading review photos failed', $e);
        return [];
    }
}

function getReviewPhotos($reviewId) {
    $photos = getReviewPhotosByReviewIds([(int)$reviewId]);
    return $photos[(int)$reviewId] ?? [];
}

function renderReviewPhotoGallery(array $photos) {
    if (!$photos) {
        return '';
    }

    $html = '';
    foreach ($photos as $photo) {
        $path = (string)($photo['image_path'] ?? '');
        if (strpos($path, 'assets/uploads/review-photos/') !== 0 || strpos($path, '..') !== false) {
            continue;
        }
        $absolutePath = __DIR__ . '/../' . $path;
        if (!is_file($absolutePath)) {
            continue;
        }
        $url = '../' . $path;
        $escapedUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $html .= '<a class="review-photo-link" href="' . $escapedUrl . '" target="_blank" rel="noopener noreferrer" aria-label="Open customer review photo">';
        $html .= '<img src="' . $escapedUrl . '" alt="Customer review photo" loading="lazy"></a>';
    }
    return $html === '' ? '' : '<div class="review-photo-gallery">' . $html . '</div>';
}

function validateReviewPhotoUploads(&$error) {
    $error = null;
    $files = $_FILES['review_photos'] ?? null;
    if ($files === null) {
        return [];
    }

    if (!is_array($files) || !isset($files['name'], $files['tmp_name'], $files['error'], $files['size'])
        || !is_array($files['name']) || !is_array($files['tmp_name'])
        || !is_array($files['error']) || !is_array($files['size'])
        || !isset($files['type']) || !is_array($files['type'])) {
        $error = 'Please upload a valid image file.';
        return [];
    }
    if (count($files['name']) > REVIEW_PHOTO_MAX_COUNT) {
        $error = 'You can upload a maximum of ' . REVIEW_PHOTO_MAX_COUNT . ' images per review.';
        return [];
    }

    $allowedTypes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $validated = [];
    foreach (array_keys($files['name']) as $index) {
        $uploadError = $files['error'][$index] ?? UPLOAD_ERR_NO_FILE;
        if ($uploadError === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
            || (int)($files['size'][$index] ?? 0) > REVIEW_PHOTO_MAX_BYTES) {
            $error = 'The uploaded image exceeds the maximum allowed file size.';
            return [];
        }
        if ($uploadError !== UPLOAD_ERR_OK) {
            $error = 'Please upload a valid image file.';
            return [];
        }

        $fileName = $files['name'][$index] ?? null;
        $temporaryPath = $files['tmp_name'][$index] ?? null;
        $clientType = $files['type'][$index] ?? null;
        $fileSize = $files['size'][$index] ?? null;
        if (!is_string($fileName) || !is_string($temporaryPath)
            || !is_string($clientType) || !is_int($fileSize)) {
            $error = 'Please upload a valid image file.';
            return [];
        }

        $singleFile = [
            'name' => $fileName,
            'type' => $clientType,
            'tmp_name' => $temporaryPath,
            'error' => $uploadError,
            'size' => $fileSize,
        ];
        $_FILES['review_photo_validation'] = $singleFile;
        $checked = checkImageUpload('review_photo_validation', $allowedTypes, REVIEW_PHOTO_MAX_BYTES);
        unset($_FILES['review_photo_validation']);
        if ($checked['error'] !== null) {
            $error = $checked['error'];
            return [];
        }

        $dimensions = @getimagesize($checked['tmp']);
        if ($dimensions === false || $dimensions[0] > 8000 || $dimensions[1] > 8000
            || $dimensions[0] * $dimensions[1] > 25000000) {
            $error = 'Please upload a valid image file.';
            return [];
        }
        $validated[] = $checked;
    }

    return $validated;
}

function getCustomerReview($customerId, $productId, $orderId = null) {
    ensureStoreSchema();
    if ($orderId !== null) {
        $stmt = getDB()->prepare("SELECT * FROM product_reviews WHERE customer_id = ? AND product_id = ? AND order_id = ?");
        $stmt->execute([(int)$customerId, (int)$productId, (int)$orderId]);
    } else {
        $stmt = getDB()->prepare("SELECT * FROM product_reviews WHERE customer_id = ? AND product_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([(int)$customerId, (int)$productId]);
    }
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function customerCanReviewDeliveredOrderProduct($customerId, $orderId, $productId) {
    ensureStoreSchema();
    $stmt = getDB()->prepare("
        SELECT 1
        FROM orders o
        INNER JOIN order_items oi ON oi.order_id = o.id
        WHERE o.id = ? AND o.customer_id = ? AND o.status = 'delivered' AND oi.product_id = ?
        LIMIT 1
    ");
    $stmt->execute([(int)$orderId, (int)$customerId, (int)$productId]);
    return (bool)$stmt->fetchColumn();
}

function getCustomerReviews($customerId, $limit = 10, $offset = 0) {
    ensureStoreSchema();
    try {
        $limit = max(1, min(100, (int)$limit));
        $offset = max(0, (int)$offset);
        $stmt = getDB()->prepare("SELECT r.*, p.name AS product_name, p.image AS product_image, p.status AS product_status
            FROM product_reviews r
            INNER JOIN products p ON p.id = r.product_id
            WHERE r.customer_id = ?
            ORDER BY r.updated_at DESC, r.id DESC
            LIMIT $limit OFFSET $offset");
        $stmt->execute([(int)$customerId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        logAppError('Loading customer reviews failed', $e);
        return [];
    }
}

function customerReceivedProduct($customerId, $productId) {
    $stmt = getDB()->prepare("SELECT COUNT(*) FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id WHERE o.customer_id = ? AND o.status = 'delivered' AND oi.product_id = ?");
    $stmt->execute([(int)$customerId, (int)$productId]);
    return (int)$stmt->fetchColumn() > 0;
}

function reviewStatusLabel(array $review) {
    if (!empty($review['deleted_at'])) {
        return 'Removed';
    }
    return ucfirst($review['status']);
}

function renderStars($rating, $size = '1rem') {
    $rating = max(0, min(5, (float)$rating));
    $html = '<span class="stars" aria-label="' . htmlspecialchars(number_format($rating, 1), ENT_QUOTES, 'UTF-8') . ' out of 5 stars" style="font-size:' . htmlspecialchars($size, ENT_QUOTES, 'UTF-8') . ';white-space:nowrap;">';
    for ($i = 1; $i <= 5; $i++) {
        if ($rating >= $i) {
            $html .= '<i class="fa-solid fa-star"></i>';
        } elseif ($rating >= $i - 0.5) {
            $html .= '<i class="fa-solid fa-star-half-stroke"></i>';
        } else {
            $html .= '<i class="fa-regular fa-star"></i>';
        }
    }
    return $html . '</span>';
}

const MSG_SAVE_LOGIN = 'Please log in to save products to your list.';
const MSG_SAVE_ADMIN = 'Saved lists are only available for customer accounts.';
const MSG_SAVE_UNAVAILABLE = 'Sorry, this product could not be found or is no longer available.';
