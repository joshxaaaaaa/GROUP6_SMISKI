<?php
require_once __DIR__ . '/../config/db.php';

if (!isAdminLoggedIn()) {
    header("Location: login.php");
    exit;
}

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

$selectedActions = $_GET['actions'] ?? [];
if (!is_array($selectedActions)) {
    $selectedActions = [$selectedActions];
}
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

$sql = "
    SELECT a.*, u.full_name, u.email, u.role
    FROM activity_logs a
    LEFT JOIN users u ON a.user_id = u.id
    WHERE 1=1
";
$params = [];

if (!empty($search)) {
    $like = '%' . addcslashes($search, '%_\\') . '%';
    $sql .= " AND (a.action LIKE ? OR a.description LIKE ? OR u.full_name LIKE ? OR u.email LIKE ?)";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if (!empty($selectedActions)) {
    $inClause = implode(',', array_fill(0, count($selectedActions), '?'));
    $sql .= " AND a.action IN ($inClause)";
    foreach ($selectedActions as $act) {
        $params[] = $act;
    }
}

$sql .= " ORDER BY a.id DESC LIMIT 200";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<?php
    $actionPill = function ($action) {
        $a = strtoupper($action);
        if (preg_match('/DELETE|REJECT|CANCEL|DEACTIVAT/', $a)) return 'pill-bad';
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

<div class="filter-layout">

    <aside class="a-card">
        <h3 class="a-title"><i class="fa-solid fa-filter"></i> Filter logs</h3>
        <form method="GET" action="audit.php">
            <div class="field">
                <label for="audit_search">Search logs</label>
                <div class="input-icon">
                    <i class="fa-solid fa-search"></i>
                    <input id="audit_search" type="text" name="search" maxlength="100" value="<?= htmlspecialchars($search) ?>" placeholder="Search keyword..." class="input">
                </div>
            </div>

            <div class="field">
                <span class="label">Action type</span>
                <div class="check-list">
                    <?php foreach ($actionsList as $act): ?>
                        <label>
                            <input type="checkbox" name="actions[]" value="<?= $act ?>" <?= in_array($act, $selectedActions) ? 'checked' : '' ?>>
                            <?= htmlspecialchars($act) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <button type="submit" class="btn btn-primary btn-block">
                <i class="fa-solid fa-filter"></i> Filter logs
            </button>
            <?php if (!empty($search) || !empty($selectedActions)): ?>
                <a href="audit.php" class="btn btn-ghost btn-block" style="margin-top:.4rem;">
                    <i class="fa-solid fa-rotate-left"></i> Reset filter
                </a>
            <?php endif; ?>
        </form>
    </aside>

    <section class="a-card flush">
        <div style="padding: 1rem 1.25rem; border-bottom: 1px solid var(--line);">
            <h3 class="a-title" style="margin:0;">
                <i class="fa-solid fa-list"></i> Activity records <span class="faint" style="font-family:var(--font-body); font-weight:500; font-size:.85rem;">(<?= count($logs) ?> entries)</span>
            </h3>
        </div>

        <?php if (empty($logs)): ?>
            <p class="empty-row" style="padding:2.5rem 1rem;">No audit logs matched your filter criteria.</p>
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
                            <th></th>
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
                                    <span class="status-pill <?= $actionPill($log['action']) ?>"><?= htmlspecialchars($log['action']) ?></span>
                                </td>
                                <td><div class="clamp"><?= htmlspecialchars($log['description']) ?></div></td>
                                <td class="muted mono"><?= htmlspecialchars($log['ip_address'] ?? '127.0.0.1') ?></td>
                                <td class="muted" style="white-space:nowrap;"><?= date('M d, Y h:i:s A', strtotime($log['created_at'])) ?></td>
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
    </section>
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
    document.getElementById('log_action').innerText = l.action;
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
require_once __DIR__ . '/includes/footer.php';
?>
