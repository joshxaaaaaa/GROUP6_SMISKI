<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/smis.php';

requireAdminAccess();

$db = getDB();
$adminId = (int)$_SESSION['user_id'];
$message = getFlash('success');
$error = getFlash('error');
$schemaReady = smisSchemaReady();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$schemaReady) {
        abortRequest(503, 'Initialize the database by running database.sql first.', 'smis.php');
    }
    $v = new Validator($_POST);
    $action = $v->choice('action', ['toggle', 'retention', 'purge', 'delete', 'test'], ['message' => MSG_INVALID_OPERATION]);
    if ($action === null) {
        abortRequest(400, MSG_INVALID_OPERATION, 'smis.php');
    }
    try {
        if ($action === 'toggle') {
            $on = $v->choice('enabled', ['0', '1'], ['message' => MSG_INVALID_OPERATION]);
            if ($on === null) {
                abortRequest(400, MSG_INVALID_OPERATION, 'smis.php');
            }
            setSetting('smis_enabled', $on);
            logActivity($adminId, 'SMIS_SETTINGS', 'SMIS chat assistant turned ' . ($on === '1' ? 'on' : 'off'));
            setFlash('success', $on === '1' ? 'SMIS is now on for customers.' : 'SMIS is now off. The chat bubble is hidden from the store.');
        } elseif ($action === 'retention') {
            $days = $v->int('retention_days', ['min' => 7, 'max' => 365, 'message' => 'Please enter a whole number of days.',
                'minMessage' => 'Keep chats for at least 7 days.', 'maxMessage' => 'Keep chats for at most 365 days.']);
            if ($days === null) {
                abortRequest(422, $v->errors()['retention_days'] ?? MSG_INVALID_OPERATION, 'smis.php');
            }
            setSetting('smis_retention_days', (string)$days);
            $deleted = smisPurgeExpired($db);
            logActivity($adminId, 'SMIS_SETTINGS', 'SMIS chat retention set to ' . $days . ' days');
            setFlash('success', 'Chats are now kept for ' . $days . ' days.' . ($deleted ? ' ' . $deleted . ' older conversation(s) were deleted.' : ''));
        } elseif ($action === 'purge') {
            $deleted = smisPurgeExpired($db);
            logActivity($adminId, 'SMIS_SETTINGS', 'Deleted ' . $deleted . ' expired SMIS conversation(s)');
            setFlash('success', $deleted ? $deleted . ' expired conversation(s) deleted.' : 'No conversations are past the retention period.');
        } elseif ($action === 'test') {
            if (!geminiEnabled()) {
                unset($_SESSION['smis_gemini_test']);
            } else {
                $started = microtime(true);
                $keyFingerprint = hash('sha256', geminiConfig()['api_key']);
                try {
                    geminiGenerateContent([['role' => 'user', 'parts' => [['text' => 'Reply with the single word OK.']]]], 'You are a connection test. Reply with OK.', [], 'AUTO', 20);
                    $ms = (int)round((microtime(true) - $started) * 1000);
                    logActivity($adminId, 'SMIS_SETTINGS', 'Gemini connection test passed (' . $ms . ' ms)');
                    $_SESSION['smis_gemini_test'] = [
                        'fingerprint' => $keyFingerprint,
                        'status' => 'connected',
                        'message' => 'Connected to Gemini (model ' . geminiConfig()['model'] . ' · ' . number_format($ms) . ' ms).',
                    ];
                } catch (GeminiException $e) {
                    $hints = [
                        0 => 'Could not connect to Google. Check that PHP cURL can make HTTPS requests from this server (SSL certificates, firewall).',
                        400 => 'Google rejected the request. If the details mention the API key, the key is wrong; if they mention thinking, set thinking_level to blank.',
                        403 => 'The key is not allowed to use the Gemini API. Check the key and its restrictions in Google AI Studio.',
                        404 => 'The model was not found. Set a current model ID in config/gemini.local.php.',
                        408 => 'Gemini did not answer in time. Try again.',
                        429 => 'Quota or rate limit reached. Wait, or check billing in Google AI Studio.',
                    ];
                    $hint = $hints[$e->httpStatus] ?? 'Gemini returned an error.';
                    logActivity($adminId, 'SMIS_ERROR', 'Gemini connection test failed (HTTP ' . $e->httpStatus . ')');
                    $_SESSION['smis_gemini_test'] = [
                        'fingerprint' => $keyFingerprint,
                        'status' => 'error',
                        'message' => 'Gemini connection test failed. ' . $hint . ' Details: ' . mb_substr($e->getMessage(), 0, 220),
                    ];
                }
            }
        } elseif ($action === 'delete') {
            $id = $v->id('id');
            if ($id === null) {
                abortRequest(400, MSG_INVALID_OPERATION, 'smis.php');
            }
            $db->prepare('DELETE FROM smis_conversations WHERE id = ?')->execute([$id]);
            logActivity($adminId, 'SMIS_DELETE', 'Deleted SMIS conversation #' . $id);
            setFlash('success', 'Conversation #' . $id . ' deleted.');
        }
    } catch (Exception $e) {
        if ($action === 'test' && geminiEnabled()) {
            $_SESSION['smis_gemini_test'] = [
                'fingerprint' => hash('sha256', geminiConfig()['api_key']),
                'status' => 'error',
                'message' => safeErrorMessage($e, 'Gemini connection test failed.'),
            ];
        } else {
            setFlash('error', safeErrorMessage($e, 'SMIS admin action failed'));
        }
    }
    redirectTo('smis.php');
}

$config = geminiConfig();
$keySet = geminiEnabled();
if (strpos($error, 'No Gemini API key is set.') === 0) {
    $error = '';
}
$keyFingerprint = $keySet ? hash('sha256', $config['api_key']) : '';
$testResult = $_SESSION['smis_gemini_test'] ?? null;
if (
    !$keySet
    || !is_array($testResult)
    || !isset($testResult['fingerprint'], $testResult['status'], $testResult['message'])
    || !is_string($testResult['fingerprint'])
    || !is_string($testResult['status'])
    || !is_string($testResult['message'])
    || !hash_equals($keyFingerprint, (string)$testResult['fingerprint'])
    || !in_array($testResult['status'], ['connected', 'error'], true)
) {
    unset($_SESSION['smis_gemini_test']);
    $testResult = null;
}
$enabledSetting = $schemaReady ? getSetting('smis_enabled', '1') === '1' : false;
$retention = $schemaReady ? smisRetentionDays() : SMIS_DEFAULT_RETENTION_DAYS;

$stats = ['messages' => 0, 'conversations' => 0, 'errors' => 0, 'tokens' => 0, 'handoffs' => 0];
$conversations = [];
$view = null;
$viewMessages = [];
$page = max(1, (int)($_GET['page'] ?? 1));
$totalPages = 1;

if ($schemaReady) {
    $stats['messages'] = (int)$db->query("SELECT COUNT(*) FROM smis_messages WHERE role = 'user' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
    $stats['errors'] = (int)$db->query("SELECT COUNT(*) FROM smis_messages WHERE role = 'assistant' AND is_error = 1 AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
    $stats['tokens'] = (int)$db->query("SELECT COALESCE(SUM(COALESCE(prompt_tokens, 0) + COALESCE(output_tokens, 0)), 0) FROM smis_messages WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
    $stats['conversations'] = (int)$db->query("SELECT COUNT(*) FROM smis_conversations WHERE last_message_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
    $stats['handoffs'] = (int)$db->query("SELECT COUNT(*) FROM smis_conversations WHERE handed_off_message_id IS NOT NULL AND last_message_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();

    $viewId = (int)($_GET['view'] ?? 0);
    if ($viewId > 0) {
        $stmt = $db->prepare('SELECT c.*, u.full_name, u.email FROM smis_conversations c LEFT JOIN users u ON u.id = c.user_id WHERE c.id = ?');
        $stmt->execute([$viewId]);
        $view = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($view) {
            $stmt = $db->prepare('SELECT * FROM smis_messages WHERE conversation_id = ? ORDER BY id ASC');
            $stmt->execute([$viewId]);
            $viewMessages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $error = 'That conversation no longer exists. It may have been deleted.';
        }
    }

    $total = (int)$db->query('SELECT COUNT(*) FROM smis_conversations WHERE message_count > 0')->fetchColumn();
    $totalPages = max(1, (int)ceil($total / ADMIN_PAGE_SIZE));
    $page = min($page, $totalPages);
    $stmt = $db->query("SELECT c.id, c.user_id, c.started_at, c.last_message_at, c.message_count, c.handed_off_message_id,
                               u.full_name, u.email,
                               (SELECT m.content FROM smis_messages m WHERE m.conversation_id = c.id AND m.role = 'user' ORDER BY m.id ASC LIMIT 1) AS first_question,
                               (SELECT COUNT(*) FROM smis_messages m WHERE m.conversation_id = c.id AND m.is_error = 1 AND m.role = 'assistant') AS error_count
                        FROM smis_conversations c
                        LEFT JOIN users u ON u.id = c.user_id
                        WHERE c.message_count > 0
                        ORDER BY c.last_message_at DESC, c.id DESC
                        LIMIT " . ADMIN_PAGE_SIZE . ' OFFSET ' . (($page - 1) * ADMIN_PAGE_SIZE));
    $conversations = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$live = $keySet && $schemaReady && $enabledSetting;
$testStatus = $testResult['status'] ?? '';
$statusLabel = !$keySet
    ? 'Not configured'
    : ($testStatus === 'error'
        ? 'Error'
        : ($testStatus === 'connected' && $live ? 'Active' : 'Configured'));
$statusClass = $statusLabel === 'Active'
    ? 'pill-ok'
    : ($statusLabel === 'Error' ? 'pill-bad' : ($statusLabel === 'Configured' ? 'pill-info' : 'pill-warn'));

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="a-head">
    <div>
        <h1>SMIS chat assistant</h1>
        <p>Gemini-powered shopping assistant shown to customers as the "Ask SMIS" chat bubble.</p>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success" role="status"><i class="fa-solid fa-circle-check"></i> <span><?= htmlspecialchars($message) ?></span></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span></div>
<?php endif; ?>

<?php if (!$schemaReady): ?>
    <div class="alert alert-danger" role="alert"><i class="fa-solid fa-database"></i> <span>The SMIS tables are missing. Initialize the database using <code>database.sql</code>, then reload this page.</span></div>
<?php endif; ?>
<?php if (!$keySet): ?>
    <div class="alert alert-danger smis-key-alert" role="alert"><i class="fa-solid fa-key" aria-hidden="true"></i> <span><strong>Gemini API key missing.</strong> SMIS is hidden from customers until a key is set. <a href="#smis-how-to-fix">How to fix</a></span></div>
<?php endif; ?>

<?php if (!$keySet): ?>
<div class="a-card" id="smis-how-to-fix">
    <h2 class="smis-h">How to fix</h2>
    <ol class="smis-steps">
        <li>Create an API key in Google AI Studio.</li>
        <li>Add it to <code>config/gemini.local.php</code>, or set the <code>GEMINI_API_KEY</code> environment variable.</li>
        <li>Reload this page, then use Test connection to check it.</li>
    </ol>
    <p class="muted">See the SMIS shopping assistant section in the project <code>README.md</code> for full setup and troubleshooting instructions.</p>
</div>
<?php endif; ?>

<div class="kpi-grid">
    <div class="kpi">
        <div class="kpi-top"><span>Status</span><div class="kpi-icon"><i class="fa-solid fa-robot"></i></div></div>
        <div class="kpi-value" style="font-size:1.3rem;">
            <span class="status-pill <?= $statusClass ?> lg"><?= htmlspecialchars($statusLabel) ?></span>
        </div>
        <div class="kpi-note">Model: <?= htmlspecialchars($config['model']) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span>Questions (7 days)</span><div class="kpi-icon"><i class="fa-solid fa-comments"></i></div></div>
        <div class="kpi-value"><?= number_format($stats['messages']) ?></div>
        <div class="kpi-note"><?= number_format($stats['conversations']) ?> conversation(s)</div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span>Hand-offs (7 days)</span><div class="kpi-icon"><i class="fa-solid fa-headset"></i></div></div>
        <div class="kpi-value"><?= number_format($stats['handoffs']) ?></div>
        <div class="kpi-note">Chats sent to <a href="messages.php">Messages</a></div>
    </div>
    <div class="kpi">
        <div class="kpi-top"><span>Errors (7 days)</span><div class="kpi-icon"><i class="fa-solid fa-triangle-exclamation"></i></div></div>
        <div class="kpi-value"><?= number_format($stats['errors']) ?></div>
        <div class="kpi-note"><?= number_format($stats['tokens']) ?> tokens used</div>
    </div>
</div>

<div class="a-grid cols-2">
    <div class="a-card">
        <h2 style="font-size:1.05rem;margin-bottom:.4rem;">Show SMIS to customers</h2>
        <p class="muted" style="font-size:.88rem;margin-bottom:1rem;">Turning SMIS off hides the chat bubble immediately. Chats already saved are kept.</p>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="toggle">
            <?php if ($enabledSetting): ?>
                <input type="hidden" name="enabled" value="0">
                <button type="submit" class="btn btn-secondary" <?= $schemaReady ? '' : 'disabled' ?>><i class="fa-solid fa-power-off"></i> Turn SMIS off</button>
            <?php else: ?>
                <input type="hidden" name="enabled" value="1">
                <button type="submit" class="btn btn-primary" <?= $schemaReady ? '' : 'disabled' ?>><i class="fa-solid fa-power-off"></i> Turn SMIS on</button>
            <?php endif; ?>
        </form>
        <h2 style="font-size:1.05rem;margin:1.3rem 0 .4rem;">Check the Gemini connection</h2>
        <p class="muted" style="font-size:.88rem;margin-bottom:1rem;">Sends one short test question to Gemini from this server. Use it after deploying or changing the key.</p>
        <?php if ($testResult): ?>
            <div class="alert <?= $testResult['status'] === 'connected' ? 'alert-success' : 'alert-danger' ?>" role="status">
                <i class="fa-solid <?= $testResult['status'] === 'connected' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i>
                <span><?= htmlspecialchars($testResult['message']) ?></span>
            </div>
        <?php endif; ?>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="test">
            <button type="submit" class="btn btn-secondary" <?= $keySet && $schemaReady ? '' : 'disabled aria-describedby="testDisabledWhy"' ?>><i class="fa-solid fa-plug-circle-check"></i> <?= $testResult ? 'Test again' : 'Test connection' ?></button>
            <?php if (!$keySet): ?>
                <p id="testDisabledWhy" class="hint">Disabled because no Gemini API key is set. Add a key first.</p>
            <?php elseif (!$schemaReady): ?>
                <p id="testDisabledWhy" class="hint">Initialize the SMIS tables before testing the connection.</p>
            <?php endif; ?>
        </form>
    </div>
    <div class="a-card">
        <h2 style="font-size:1.05rem;margin-bottom:.4rem;">Chat history retention</h2>
        <p class="muted" style="font-size:.88rem;margin-bottom:1rem;">Conversations are deleted automatically after this many days without activity (7 to 365).</p>
        <form method="POST" style="display:flex;gap:.6rem;align-items:flex-end;flex-wrap:wrap;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="retention">
            <div class="field" style="margin:0;">
                <label for="retention_days">Keep chats for (days)</label>
                <input type="number" id="retention_days" name="retention_days" min="7" max="365" required class="input" style="width:140px;" value="<?= (int)$retention ?>">
            </div>
            <button type="submit" class="btn btn-primary" <?= $schemaReady ? '' : 'disabled' ?>>Save</button>
        </form>
        <form method="POST" style="margin-top:.8rem;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="purge">
            <button type="submit" class="btn btn-secondary btn-sm" <?= $schemaReady ? '' : 'disabled' ?>><i class="fa-solid fa-broom"></i> Delete expired chats now</button>
        </form>
    </div>
</div>

<?php if ($view): ?>
<div class="a-card" id="conversation" style="margin-top:1.25rem;">
    <div style="display:flex;justify-content:space-between;gap:1rem;align-items:flex-start;flex-wrap:wrap;margin-bottom:1rem;">
        <div>
            <h2 style="font-size:1.05rem;">Conversation #<?= (int)$view['id'] ?></h2>
            <p class="muted" style="font-size:.85rem;">
                <?= $view['user_id'] ? htmlspecialchars($view['full_name'] . ' (' . $view['email'] . ')') : 'Guest visitor' ?>
                · started <?= date('M d, Y h:i A', strtotime($view['started_at'])) ?>
                <?php if ($view['handed_off_message_id']): ?> · <a href="messages.php">sent to Messages</a><?php endif; ?>
            </p>
        </div>
        <a href="smis.php?page=<?= (int)$page ?>" class="btn btn-secondary btn-sm"><i class="fa-solid fa-xmark"></i> Close</a>
    </div>
    <div style="display:flex;flex-direction:column;gap:.6rem;">
        <?php foreach ($viewMessages as $m): ?>
            <div style="max-width:80%;<?= $m['role'] === 'user' ? 'align-self:flex-end;background:var(--surface-tint);' : 'align-self:flex-start;background:var(--bg-alt);' ?>border:1px solid var(--line);border-radius:14px;padding:.6rem .85rem;">
                <div style="font-size:.72rem;font-weight:700;color:var(--ink-faint);margin-bottom:.2rem;">
                    <?= $m['role'] === 'user' ? 'Customer' : 'SMIS' ?> · <?= date('M d, h:i A', strtotime($m['created_at'])) ?>
                    <?php if ((int)$m['is_error']): ?><span class="status-pill pill-bad" style="margin-left:.3rem;">error</span><?php endif; ?>
                    <?php if ($m['tools_used']): ?><span class="faint"> · looked up: <?= htmlspecialchars(str_replace(',', ', ', $m['tools_used'])) ?></span><?php endif; ?>
                </div>
                <div style="white-space:pre-wrap;font-size:.9rem;"><?= htmlspecialchars($m['content']) ?></div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="a-card flush" style="margin-top:1.25rem;">
    <div class="a-card-bar">Recent conversations</div>
    <div class="a-table-wrap">
        <table class="a-table custom-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Visitor</th>
                    <th>First question</th>
                    <th>Messages</th>
                    <th>Last activity</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$conversations): ?>
                    <tr><td colspan="6" class="empty-row">No SMIS conversations yet. They appear here after a customer chats with SMIS.</td></tr>
                <?php else: ?>
                    <?php foreach ($conversations as $c): ?>
                        <tr>
                            <td class="faint"><?= (int)$c['id'] ?></td>
                            <td>
                                <?php if ($c['user_id']): ?>
                                    <span class="cell-strong"><?= htmlspecialchars($c['full_name']) ?></span>
                                    <span class="sub"><?= htmlspecialchars($c['email']) ?></span>
                                <?php else: ?>
                                    <span class="muted">Guest</span>
                                <?php endif; ?>
                            </td>
                            <td><div class="clamp"><?= htmlspecialchars((string)$c['first_question']) ?></div></td>
                            <td>
                                <?= (int)$c['message_count'] ?>
                                <?php if ((int)$c['error_count']): ?><span class="status-pill pill-bad"><?= (int)$c['error_count'] ?> error(s)</span><?php endif; ?>
                                <?php if ($c['handed_off_message_id']): ?><span class="status-pill pill-info">Hand-off</span><?php endif; ?>
                            </td>
                            <td class="muted cell-line"><?php if ($c['last_message_at']): ?><?= date('M d, Y', strtotime($c['last_message_at'])) ?><span class="cell-sub"><?= date('h:i A', strtotime($c['last_message_at'])) ?></span><?php endif; ?></td>
                            <td>
                                <div class="row-actions">
                                    <a href="smis.php?view=<?= (int)$c['id'] ?>&amp;page=<?= (int)$page ?>#conversation" class="btn btn-secondary btn-sm" data-row-primary><i class="fa-solid fa-eye"></i> View</a>
                                    <form method="POST" data-confirm="Delete this conversation? This cannot be undone.">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" aria-label="Delete conversation <?= (int)$c['id'] ?>"><i class="fa-solid fa-trash"></i> Delete</button>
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
<?= renderPagination($page, $totalPages, [], 'smis.php') ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
