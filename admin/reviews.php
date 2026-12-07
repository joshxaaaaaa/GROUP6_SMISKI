<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../config/db.php';

requireAdminAccess();

$db = getDB();
ensureStoreSchema();

$message = getFlash('success');
$error = getFlash('error');

$reviewStatusFilters = ['pending', 'approved', 'rejected', 'hidden', 'removed'];

function reviewsReturnUrl($raw) {
    if (is_string($raw) && $raw !== '' && strlen($raw) <= 500 && preg_match('/^[A-Za-z0-9_\-=&%.+\[\]]*$/', $raw)) {
        return 'reviews.php?' . $raw;
    }
    return 'reviews.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $action = $v->choice('action', ['approve', 'reject', 'hide', 'remove', 'restore'], ['message' => MSG_INVALID_OPERATION]);
    $id = $v->id('id');
    $back = reviewsReturnUrl($_POST['return_to'] ?? '');
    if ($action === null || $id === null) {
        abortRequest(400, MSG_INVALID_OPERATION, $back);
    }

    $statusFor = ['approve' => 'approved', 'reject' => 'rejected', 'hide' => 'hidden'];
    try {
        $db->beginTransaction();
        $find = $db->prepare("SELECT r.*, p.name AS product_name, u.full_name AS customer_name FROM product_reviews r INNER JOIN products p ON p.id = r.product_id INNER JOIN users u ON u.id = r.customer_id WHERE r.id = ? FOR UPDATE");
        $find->execute([$id]);
        $review = $find->fetch(PDO::FETCH_ASSOC);

        if (!$review) {
            $db->rollBack();
            abortRequest(404, 'This review no longer exists.', $back);
        }

        $adminId = (int)$_SESSION['user_id'];
        $label = 'review #' . $id . ' by ' . $review['customer_name'] . ' for "' . $review['product_name'] . '"';

        if (isset($statusFor[$action])) {
            $newStatus = $statusFor[$action];
            if (!empty($review['deleted_at'])) {
                $db->rollBack();
                abortRequest(409, 'This review has been removed. Restore it before changing its status.', $back);
            }
            if ($review['status'] === $newStatus) {
                $db->rollBack();
                setFlash('success', 'No changes made. The review is already ' . ucfirst($newStatus) . '.');
                redirectTo($back);
            }
            $db->prepare("UPDATE product_reviews SET status = ?, moderated_by = ?, moderated_at = NOW() WHERE id = ?")->execute([$newStatus, $adminId, $id]);
            $db->commit();
            logActivity($adminId, 'REVIEW_MODERATED', 'Changed ' . $label . ' from ' . $review['status'] . ' to ' . $newStatus);
            $note = $newStatus === 'approved' ? ' It is now visible on the product page.' : ' It is no longer visible on the product page.';
            setFlash('success', 'Review ' . ($newStatus === 'hidden' ? 'hidden' : $newStatus) . ' successfully.' . $note);
        } elseif ($action === 'remove') {
            if (!empty($review['deleted_at'])) {
                $db->rollBack();
                abortRequest(409, 'This review has already been removed.', $back);
            }
            $db->prepare("UPDATE product_reviews SET deleted_at = NOW(), moderated_by = ?, moderated_at = NOW() WHERE id = ?")->execute([$adminId, $id]);
            $db->commit();
            logActivity($adminId, 'REVIEW_REMOVED', 'Removed ' . $label);
            setFlash('success', 'Review removed. It is kept in the records and can be restored from the "Removed" filter.');
        } else {
            if (empty($review['deleted_at'])) {
                $db->rollBack();
                abortRequest(409, 'This review is not removed, so it cannot be restored.', $back);
            }
            $db->prepare("UPDATE product_reviews SET deleted_at = NULL, moderated_by = ?, moderated_at = NOW() WHERE id = ?")->execute([$adminId, $id]);
            $db->commit();
            logActivity($adminId, 'REVIEW_RESTORED', 'Restored ' . $label . ' with status ' . $review['status']);
            setFlash('success', 'Review restored with its previous status (' . ucfirst($review['status']) . ').');
        }
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        setFlash('error', 'The review was not updated. ' . safeErrorMessage($e, 'Review moderation failed'));
    }
    redirectTo($back);
}

$filterNotice = '';
$filters = ['q' => '', 'product' => '', 'rating' => '', 'status' => '', 'from' => '', 'to' => ''];

$rawQ = $_GET['q'] ?? '';
if (is_string($rawQ)) {
    $filters['q'] = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $rawQ));
    if (!mb_check_encoding($filters['q'], 'UTF-8')) {
        $filters['q'] = '';
        $filterNotice = 'The search keyword could not be processed. Please try a different keyword.';
    } elseif (mb_strlen($filters['q'], 'UTF-8') > 100) {
        $filters['q'] = mb_substr($filters['q'], 0, 100, 'UTF-8');
        $filterNotice = 'Search keywords are limited to 100 characters, so your search was shortened.';
    }
}

$products = $db->query("SELECT id, name FROM products ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$productIds = array_map('intval', array_column($products, 'id'));

$rawProduct = $_GET['product'] ?? '';
if (is_string($rawProduct) && $rawProduct !== '') {
    if (ctype_digit($rawProduct) && in_array((int)$rawProduct, $productIds, true)) {
        $filters['product'] = $rawProduct;
    } else {
        $filterNotice = 'The selected product does not exist, so reviews for all products are shown.';
    }
}
$rawRating = $_GET['rating'] ?? '';
if (is_string($rawRating) && $rawRating !== '') {
    if (in_array($rawRating, ['1', '2', '3', '4', '5'], true)) {
        $filters['rating'] = $rawRating;
    } else {
        $filterNotice = MSG_RATING . ' The rating filter has been reset.';
    }
}
$rawStatus = $_GET['status'] ?? '';
if (is_string($rawStatus) && $rawStatus !== '') {
    if (in_array($rawStatus, $reviewStatusFilters, true)) {
        $filters['status'] = $rawStatus;
    } else {
        $filterNotice = 'The selected status is not valid, so all statuses are shown.';
    }
}
foreach (['from', 'to'] as $dateKey) {
    $date = validDateOrNull($_GET[$dateKey] ?? '');
    if ($date === false) {
        $filterNotice = 'Please enter valid dates for the date filter.';
    } elseif ($date !== null) {
        $filters[$dateKey] = $date;
    }
}
if ($filters['from'] !== '' && $filters['to'] !== '' && $filters['from'] > $filters['to']) {
    $filterNotice = 'The "From" date must be on or before the "To" date, so the date filter has been reset.';
    $filters['from'] = $filters['to'] = '';
}

$where = [];
$params = [];
if ($filters['status'] === 'removed') {
    $where[] = 'r.deleted_at IS NOT NULL';
} else {
    $where[] = 'r.deleted_at IS NULL';
    if ($filters['status'] !== '') {
        $where[] = 'r.status = ?';
        $params[] = $filters['status'];
    }
}
if ($filters['q'] !== '') {
    $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
    $where[] = '(u.full_name LIKE ? OR u.email LIKE ? OR p.name LIKE ? OR r.review_title LIKE ? OR r.review_text LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($filters['product'] !== '') {
    $where[] = 'r.product_id = ?';
    $params[] = (int)$filters['product'];
}
if ($filters['rating'] !== '') {
    $where[] = 'r.rating = ?';
    $params[] = (int)$filters['rating'];
}
if ($filters['from'] !== '') {
    $where[] = 'DATE(r.created_at) >= ?';
    $params[] = $filters['from'];
}
if ($filters['to'] !== '') {
    $where[] = 'DATE(r.created_at) <= ?';
    $params[] = $filters['to'];
}
$whereSql = 'WHERE ' . implode(' AND ', $where);
$fromSql = "FROM product_reviews r INNER JOIN users u ON u.id = r.customer_id INNER JOIN products p ON p.id = r.product_id";

$countStmt = $db->prepare("SELECT COUNT(*) $fromSql $whereSql");
$countStmt->execute($params);
$totalReviews = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalReviews / ADMIN_PAGE_SIZE));
$rawPage = $_GET['page'] ?? '1';
$currentPage = (is_string($rawPage) && ctype_digit($rawPage) && (int)$rawPage >= 1) ? (int)$rawPage : 1;
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * ADMIN_PAGE_SIZE;

$listStmt = $db->prepare("SELECT r.*, u.full_name AS customer_name, u.email AS customer_email, p.name AS product_name $fromSql $whereSql ORDER BY r.created_at DESC, r.id DESC LIMIT " . ADMIN_PAGE_SIZE . " OFFSET " . (int)$offset);
$listStmt->execute($params);
$reviews = $listStmt->fetchAll(PDO::FETCH_ASSOC);
$reviewPhotos = getReviewPhotosByReviewIds(array_column($reviews, 'id'));

$statusCounts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'hidden' => 0, 'removed' => 0];
foreach ($db->query("SELECT CASE WHEN deleted_at IS NOT NULL THEN 'removed' ELSE status END AS s, COUNT(*) AS c FROM product_reviews GROUP BY CASE WHEN deleted_at IS NOT NULL THEN 'removed' ELSE status END")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if (isset($statusCounts[$row['s']])) {
        $statusCounts[$row['s']] = (int)$row['c'];
    }
}
$anyReviews = array_sum($statusCounts) > 0;
$activeFilters = array_filter($filters, fn($value) => $value !== '');
$returnQuery = http_build_query(array_merge($activeFilters, $currentPage > 1 ? ['page' => $currentPage] : []));

$statusPills = [
    'pending' => 'pill-warn',
    'approved' => 'pill-ok',
    'rejected' => 'pill-bad',
    'hidden' => 'pill-mute',
    'removed' => 'pill-bad',
];

require_once __DIR__ . '/includes/header.php';
?>
<div class="a-head">
    <div>
        <h1>Product reviews</h1>
        <p>Moderate customer reviews before they appear on product pages.</p>
    </div>
</div>

<?= alertBox('success', $message) ?>
<?= alertBox('error', $error) ?>
<?= alertBox('info', $filterNotice) ?>

<div class="mini-stats">
    <?php foreach ($statusCounts as $statusKey => $count): ?>
        <a href="reviews.php?status=<?= urlencode($statusKey) ?>" class="mini-stat<?= $filters['status'] === $statusKey ? ' is-active' : '' ?>">
            <span class="status-pill <?= $statusPills[$statusKey] ?>"><?= ucfirst($statusKey) ?></span>
            <strong><?= $count ?></strong>
        </a>
    <?php endforeach; ?>
</div>

<div class="a-card">
    <form method="GET" action="reviews.php" data-validate data-no-lock class="filter-grid">
        <div class="field span-2">
            <label for="filter_q">Search</label>
            <input type="text" id="filter_q" name="q" maxlength="100" value="<?= htmlspecialchars($filters['q']) ?>" placeholder="Customer, email, product or review text" class="input">
        </div>
        <div class="field">
            <label for="filter_product">Product</label>
            <select id="filter_product" name="product" class="select">
                <option value="">All products</option>
                <?php foreach ($products as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $filters['product'] === (string)$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter_rating">Rating</label>
            <select id="filter_rating" name="rating" class="select">
                <option value="">All ratings</option>
                <?php for ($r = 5; $r >= 1; $r--): ?>
                    <option value="<?= $r ?>" <?= $filters['rating'] === (string)$r ? 'selected' : '' ?>><?= $r ?> star<?= $r === 1 ? '' : 's' ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter_status">Status</label>
            <select id="filter_status" name="status" class="select">
                <option value="">All (except removed)</option>
                <?php foreach ($reviewStatusFilters as $statusKey): ?>
                    <option value="<?= $statusKey ?>" <?= $filters['status'] === $statusKey ? 'selected' : '' ?>><?= ucfirst($statusKey) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="filter_from">From</label>
            <input type="date" id="filter_from" name="from" value="<?= htmlspecialchars($filters['from']) ?>" class="input">
        </div>
        <div class="field">
            <label for="filter_to">To</label>
            <input type="date" id="filter_to" name="to" value="<?= htmlspecialchars($filters['to']) ?>" class="input">
        </div>
        <div class="field filter-actions">
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
            <a href="reviews.php" class="btn btn-ghost" title="Clear filters"><i class="fa-solid fa-rotate-left"></i> Reset</a>
        </div>
    </form>
</div>

<div class="a-card flush">
    <div class="a-card-bar">
        <?= $totalReviews ?> review<?= $totalReviews === 1 ? '' : 's' ?> found<?= $totalPages > 1 ? ' · Page ' . $currentPage . ' of ' . $totalPages : '' ?>
    </div>
    <div class="a-table-wrap">
        <table class="a-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Customer</th>
                    <th>Product</th>
                    <th>Rating</th>
                    <th>Review</th>
                    <th>Submitted</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($reviews)): ?>
                    <tr><td colspan="8" class="empty-row">
                        <?= $anyReviews ? 'No reviews match your filters.' : 'No reviews have been submitted yet. Reviews appear here when customers rate products they have received.' ?>
                    </td></tr>
                <?php else: ?>
                    <?php foreach ($reviews as $r): ?>
                        <?php
                            $displayStatus = !empty($r['deleted_at']) ? 'removed' : $r['status'];
                            $reviewTitle = trim((string)($r['review_title'] ?? ''));
                            $reviewText = trim((string)($r['review_text'] ?? ''));
                            $excerptSource = $reviewTitle !== '' ? $reviewTitle . ($reviewText !== '' ? ': ' . $reviewText : '') : $reviewText;
                            $excerpt = mb_strlen($excerptSource, 'UTF-8') > 90 ? mb_substr($excerptSource, 0, 90, 'UTF-8') . '…' : $excerptSource;
                            $photoUrls = [];
                            foreach ($reviewPhotos[(int)$r['id']] ?? [] as $photo) {
                                $photoPath = (string)($photo['image_path'] ?? '');
                                if (strpos($photoPath, 'assets/uploads/review-photos/') === 0
                                    && strpos($photoPath, '..') === false
                                    && is_file(__DIR__ . '/../' . $photoPath)) {
                                    $photoUrls[] = '../' . $photoPath;
                                }
                            }
                            $details = [
                                'id' => (int)$r['id'],
                                'customer' => $r['customer_name'],
                                'email' => $r['customer_email'],
                                'product' => $r['product_name'],
                                'rating' => (int)$r['rating'],
                                'title' => $reviewTitle,
                                'text' => $reviewText,
                                'photos' => $photoUrls,
                                'status' => ucfirst($displayStatus),
                                'submitted' => date('M j, Y g:i A', strtotime($r['created_at'])),
                                'moderated' => $r['moderated_at'] ? date('M j, Y g:i A', strtotime($r['moderated_at'])) : 'Not yet moderated',
                            ];
                        ?>
                        <tr>
                            <td class="faint"><?= (int)$r['id'] ?></td>
                            <td>
                                <div class="cell-strong"><?= htmlspecialchars($r['customer_name']) ?></div>
                                <div class="faint" style="font-size: .78rem;"><?= htmlspecialchars($r['customer_email']) ?></div>
                            </td>
                            <td class="cell-strong"><?= htmlspecialchars($r['product_name']) ?></td>
                            <td><?= renderStars($r['rating'], '.85rem') ?></td>
                            <td class="clamp" style="max-width: 280px;"><?= $excerpt !== '' ? htmlspecialchars($excerpt) : ($photoUrls ? '<span class="faint">Photos only</span>' : '<span class="faint">Rating only</span>') ?><?= $photoUrls ? '<div class="faint" style="font-size:.76rem;">' . count($photoUrls) . ' photo' . (count($photoUrls) === 1 ? '' : 's') . '</div>' : '' ?></td>
                            <td class="faint" style="white-space: nowrap;"><?= htmlspecialchars(date('M j, Y', strtotime($r['created_at']))) ?></td>
                            <td><span class="status-pill <?= $statusPills[$displayStatus] ?? 'pill-mute' ?>"><?= ucfirst($displayStatus) ?></span></td>
                            <td>
                                <div class="row-actions">
                                    <button type="button" class="btn btn-secondary btn-sm" onclick='openReviewModal(<?= jsonAttr($details) ?>)'><i class="fa-solid fa-eye"></i> View</button>
                                    <?php if ($displayStatus === 'removed'): ?>
                                        <form method="POST" onsubmit="return confirm('Restore this review with its previous status?')">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="restore">
                                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                            <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnQuery) ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm"><i class="fa-solid fa-rotate-left"></i> Restore</button>
                                        </form>
                                    <?php else: ?>
                                        <?php if ($r['status'] !== 'approved'): ?>
                                            <form method="POST">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="approve">
                                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                                <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnQuery) ?>">
                                                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i> Approve</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($r['status'] !== 'rejected'): ?>
                                            <form method="POST" onsubmit="return confirm('Reject this review? It will not be shown on the product page.')">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="reject">
                                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                                <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnQuery) ?>">
                                                <button type="submit" class="btn btn-warning btn-sm"><i class="fa-solid fa-ban"></i> Reject</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($r['status'] !== 'hidden'): ?>
                                            <form method="POST" onsubmit="return confirm('Hide this review from the product page?')">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="hide">
                                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                                <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnQuery) ?>">
                                                <button type="submit" class="btn btn-secondary btn-sm"><i class="fa-solid fa-eye-slash"></i> Hide</button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="POST" onsubmit="return confirm('Remove this review? It will be kept in the records and can be restored later.')">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="remove">
                                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                            <input type="hidden" name="return_to" value="<?= htmlspecialchars($returnQuery) ?>">
                                            <button type="submit" class="btn btn-danger btn-sm"><i class="fa-solid fa-trash"></i> Remove</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= renderPagination($currentPage, $totalPages, $activeFilters, 'reviews.php') ?>
</div>

<div id="reviewModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="reviewModalTitle" onclick="if (event.target === this) closeReviewModal()" style="display: none;">
    <div class="modal-card" style="max-width: 560px;">
        <button type="button" onclick="closeReviewModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3 id="reviewModalTitle">Review details</h3>
        <div class="kv-list">
            <div><strong>Review ID:</strong> <span id="rv_id"></span></div>
            <div><strong>Customer:</strong> <span id="rv_customer"></span> (<span id="rv_email" class="faint"></span>)</div>
            <div><strong>Product:</strong> <span id="rv_product"></span></div>
            <div><strong>Rating:</strong> <span id="rv_rating" class="stars"></span></div>
            <div><strong>Status:</strong> <span id="rv_status"></span></div>
            <div><strong>Submitted:</strong> <span id="rv_submitted"></span></div>
            <div><strong>Last moderated:</strong> <span id="rv_moderated"></span></div>
            <div id="rv_title_row"><strong>Title:</strong> <span id="rv_title"></span></div>
            <div id="rv_text_row"><strong>Review:</strong> <p id="rv_text" class="quote-box"></p></div>
            <div id="rv_photos_row"><strong>Photos:</strong> <div id="rv_photos" class="review-photo-gallery"></div></div>
            <div id="rv_content_empty" hidden>Rating only</div>
        </div>
    </div>
</div>

<script>
function openReviewModal(r) {
    document.getElementById('rv_id').innerText = '#' + r.id;
    document.getElementById('rv_customer').innerText = r.customer;
    document.getElementById('rv_email').innerText = r.email;
    document.getElementById('rv_product').innerText = r.product;
    document.getElementById('rv_rating').innerText = '★'.repeat(r.rating) + '☆'.repeat(5 - r.rating) + ' (' + r.rating + '/5)';
    document.getElementById('rv_status').innerText = r.status;
    document.getElementById('rv_submitted').innerText = r.submitted;
    document.getElementById('rv_moderated').innerText = r.moderated;
    document.getElementById('rv_title').innerText = r.title || '';
    document.getElementById('rv_title_row').hidden = !r.title;
    document.getElementById('rv_text').innerText = r.text;
    document.getElementById('rv_text_row').hidden = !r.text;
    const photoContainer = document.getElementById('rv_photos');
    photoContainer.replaceChildren();
    (r.photos || []).forEach(function (url) {
        const image = document.createElement('img');
        image.src = url;
        image.alt = 'Customer review photo';
        image.loading = 'lazy';
        photoContainer.appendChild(image);
    });
    document.getElementById('rv_photos_row').hidden = !(r.photos || []).length;
    document.getElementById('rv_content_empty').hidden = Boolean(r.title || r.text || (r.photos || []).length);
    document.getElementById('reviewModal').style.display = 'flex';
}
function closeReviewModal() { document.getElementById('reviewModal').style.display = 'none'; }
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeReviewModal(); });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
