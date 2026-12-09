<?php
require_once __DIR__ . '/../config/db.php';

requireAdminAccess();

$db = getDB();

$actionsList = [
    'ADMIN_LOGIN',
    'CATEGORY_ACTIVATED',
    'CATEGORY_ADDED',
    'CATEGORY_DEACTIVATED',
    'CATEGORY_DELETED',
    'CATEGORY_UPDATED',
    'CUSTOMER_ACTIVATED',
    'CUSTOMER_DEACTIVATED',
    'CUSTOMER_DELETED',
    'CUSTOMER_LOGIN',
    'CUSTOMER_LOGOUT',
    'CUSTOMER_REGISTER',
    'CUSTOMER_UPDATED',
    'DISCOUNT_CREATED',
    'DISCOUNT_DELETED',
    'DISCOUNT_STATUS_CHANGED',
    'DISCOUNT_UPDATED',
    'LOGIN_FAILED',
    'MESSAGE_DELETED',
    'MESSAGE_REPLIED',
    'ORDER_DELETED',
    'ORDER_PLACED',
    'ORDER_STATUS_UPDATED',
    'PASSWORD_CHANGED',
    'PASSWORD_CHANGE_FAILED',
    'PRODUCT_ACTIVATED',
    'PRODUCT_ADDED',
    'PRODUCT_DEACTIVATED',
    'PRODUCT_DELETED',
    'PRODUCT_UPDATED',
    'PROFILE_UPDATED',
    'REVIEW_MODERATED',
    'REVIEW_REMOVED',
    'REVIEW_RESTORED',
    'REVIEW_SUBMITTED'
];

$filterNotice = '';

$selectedActions = array_merge((array)($_GET['actions'] ?? []), (array)($_GET['action'] ?? []));
$requestedActions = array_filter($selectedActions, 'is_string');
$selectedActions = array_values(array_intersect($requestedActions, $actionsList));
if (count($selectedActions) !== count(array_filter($requestedActions))) {
    $filterNotice = 'Some selected action filters were not recognised and have been ignored.';
}

$rawSearch = $_GET['search'] ?? '';
$search = is_string($rawSearch) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $rawSearch)) : '';
if (!is_string($rawSearch) || !mb_check_encoding($search, 'UTF-8')) {
    $search = '';
    $filterNotice = 'The search keyword could not be processed. Please try a different keyword.';
} elseif (mb_strlen($search, 'UTF-8') > 100) {
    $search = mb_substr($search, 0, 100, 'UTF-8');
    $filterNotice = 'Search keywords are limited to 100 characters, so your search was shortened.';
}

$filterUser = isset($_GET['user']) && is_string($_GET['user']) && ctype_digit($_GET['user']) ? (int)$_GET['user'] : 0;
$filterFrom = isset($_GET['from']) && is_string($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from']) ? $_GET['from'] : '';
$filterTo = isset($_GET['to']) && is_string($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']) ? $_GET['to'] : '';

$fromSql = "
    FROM activity_logs a
    LEFT JOIN users u ON a.user_id = u.id
    WHERE 1=1
";
$params = [];
if ($filterUser > 0) {
    $fromSql .= " AND a.user_id = ?";
    $params[] = $filterUser;
}
if ($filterFrom !== '') {
    $fromSql .= " AND DATE(a.created_at) >= ?";
    $params[] = $filterFrom;
}
if ($filterTo !== '') {
    $fromSql .= " AND DATE(a.created_at) <= ?";
    $params[] = $filterTo;
}

if (!empty($search)) {
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $fromSql .= " AND (a.action LIKE ? OR a.description LIKE ? OR u.full_name LIKE ? OR u.email LIKE ?)";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if (!empty($selectedActions)) {
    $inClause = implode(',', array_fill(0, count($selectedActions), '?'));
    $fromSql .= " AND a.action IN ($inClause)";
    foreach ($selectedActions as $act) {
        $params[] = $act;
    }
}

$countStmt = $db->prepare("SELECT COUNT(*) " . $fromSql);
$countStmt->execute($params);
$totalLogs = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalLogs / ADMIN_PAGE_SIZE));
$rawPage = $_GET['page'] ?? '1';
$currentPage = (is_string($rawPage) && ctype_digit($rawPage) && (int)$rawPage >= 1) ? (int)$rawPage : 1;
$currentPage = min($currentPage, $totalPages);
$stmt = $db->prepare("SELECT a.*, u.full_name, u.email, u.role " . $fromSql . " ORDER BY a.id DESC LIMIT " . ADMIN_PAGE_SIZE . " OFFSET " . (($currentPage - 1) * ADMIN_PAGE_SIZE));
$stmt->execute($params);
$logs = $stmt->fetchAll();

$logUsers = $db->query("SELECT DISTINCT u.id, u.full_name FROM activity_logs a JOIN users u ON a.user_id = u.id ORDER BY u.full_name ASC")->fetchAll();
$actionOptions = [];
foreach ($actionsList as $actionKey) {
    $actionOptions[$actionKey] = ucfirst(strtolower(str_replace('_', ' ', $actionKey)));
}
$filtersActive = $search !== '' || !empty($selectedActions) || $filterUser > 0 || $filterFrom !== '' || $filterTo !== '';
$pagerParams = array_filter([
    'search' => $search,
    'action' => $selectedActions[0] ?? '',
    'user' => $filterUser > 0 ? (string)$filterUser : '',
    'from' => $filterFrom,
    'to' => $filterTo,
], function ($value) { return $value !== ''; });

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/filter-bar.php';
?>
<?php
    $actionPill = function ($action) {
        $a = strtoupper($action);
        if (preg_match('/DELETE|REJECT|CANCEL|DEACTIVAT|FAILED|REMOVED/', $a)) return 'pill-bad';
        if (preg_match('/LOGIN|LOGOUT/', $a)) return 'pill-info';
        if (preg_match('/UPDATE|EDIT|STATUS/', $a)) return 'pill-warn';
        if (preg_match('/ADD|CREATE|REGISTER|PLACED|APPROVE|REPLY/', $a)) return 'pill-ok';
        return 'pill-mute';
    };
?>
<div class="a-head">
    <div>
        <h1>Audit logs</h1>
        <p>Track user and system activity history.</p>
    </div>
</div>

<?= alertBox('info', $filterNotice) ?>

<form method="GET" action="audit.php" class="filter-bar" role="search" aria-label="Filter audit logs">
    <?= adminFilterSearch('audit_search', 'search', $search, 'Search logs') ?>
    <?= adminFilterSelect('audit_action', 'action', 'Action', $actionOptions, $selectedActions[0] ?? '', 'All actions') ?>
    <?= adminFilterSelect('audit_user', 'user', 'User', array_column($logUsers, 'full_name', 'id'), $filterUser > 0 ? $filterUser : '', 'All users') ?>
    <?= adminFilterDate('audit_from', 'from', 'From', $filterFrom) ?>
    <?= adminFilterDate('audit_to', 'to', 'To', $filterTo) ?>
    <?= adminFilterActions('audit.php', $filtersActive) ?>
</form>

<div>
    <div class="admin-filter-results" data-admin-filter-results>
    <section class="a-card flush">
        <div style="padding: 1rem 1.25rem; border-bottom: 1px solid var(--line);">
            <h3 class="a-title" style="margin:0;">
                <i class="fa-solid fa-list"></i> Activity records <span class="faint" data-admin-result-count style="font-family:var(--font-body); font-weight:500; font-size:.85rem;">(<?= $totalLogs ?> entries<?= $totalPages > 1 ? ' · Page ' . $currentPage . ' of ' . $totalPages : '' ?>)</span>
            </h3>
        </div>

        <?php if (empty($logs)): ?>
            <p class="empty-row" style="padding:2.5rem 1rem;"><?= $filtersActive ? 'No audit logs matched your filters.' : 'No audit logs recorded yet.' ?></p>
        <?php else: ?>
            <div class="a-table-wrap">
                <table class="a-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>User</th>
                            <th>Action</th>
                            <th>Description</th>
                            <th>IP address</th>
                            <th>Timestamp</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="faint"><?= $log['id'] ?></td>
                                <td>
                                    <span class="cell-strong"><?= htmlspecialchars($log['full_name'] ?? 'System / Guest') ?></span>
                                    <span class="sub"><?= htmlspecialchars($log['email'] ?? '') ?></span>
                                </td>
                                <td>
                                    <span class="status-pill <?= $actionPill($log['action']) ?>"><?= htmlspecialchars(ucfirst(strtolower(str_replace('_', ' ', $log['action'])))) ?></span>
                                </td>
                                <td><div class="clamp"><?= htmlspecialchars($log['description']) ?></div></td>
                                <td class="muted mono"><?= htmlspecialchars($log['ip_address'] ?? '127.0.0.1') ?></td>
                                <td class="muted cell-line"><?= date('M d, Y', strtotime($log['created_at'])) ?><span class="cell-sub"><?= date('h:i:s A', strtotime($log['created_at'])) ?></span></td>
                                <td>
                                    <button onclick='openLogModal(<?= jsonAttr($log) ?>)' class="btn btn-secondary btn-sm" title="View Details">
                                        <i class="fa-solid fa-eye"></i> View
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?= renderPagination($currentPage, $totalPages, $pagerParams, 'audit.php') ?>
    </section>
    </div>
</div>

<div class="modal-overlay" id="logModal" style="display: none;" onclick="if (event.target === this) closeLogModal()">
    <div class="modal-card">
        <button onclick="closeLogModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Audit log details</h3>
        <div class="kv-list">
            <div><strong>Log ID:</strong> <span id="log_id"></span></div>
            <div><strong>Action:</strong> <span id="log_action"></span></div>
            <div><strong>User:</strong> <span id="log_user"></span></div>
            <div><strong>IP address:</strong> <span id="log_ip"></span></div>
            <div><strong>Timestamp:</strong> <span id="log_time"></span></div>
            <div><strong>Description:</strong> <p id="log_desc"></p></div>
        </div>
    </div>
</div>

<script>
function openLogModal(l) {
    document.getElementById('log_id').innerText = l.id;
    document.getElementById('log_action').innerText = String(l.action || '').replace(/_/g, ' ').toLowerCase().replace(/^./, function (c) { return c.toUpperCase(); });
    document.getElementById('log_user').innerText = (l.full_name ? l.full_name + ' (' + (l.email || '') + ')' : 'System / Guest');
    document.getElementById('log_ip').innerText = l.ip_address || '127.0.0.1';
    document.getElementById('log_time').innerText = l.created_at;
    document.getElementById('log_desc').innerText = l.description || 'No description';
    document.getElementById('logModal').style.display = 'flex';
}
function closeLogModal() { 
    document.getElementById('logModal').style.display = 'none'; 
}
</script>

<?php
include __DIR__ . '/includes/footer.php';
?>
