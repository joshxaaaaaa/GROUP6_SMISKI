<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/support_email.php';

requireAdminAccess();

$db = getDB();
$message = getFlash('success');
$error = getFlash('error');
$replyErrors = [];
$replyOld = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $action = $v->choice('action', ['reply', 'delete'], ['message' => MSG_INVALID_OPERATION]);
    $id = $v->id('id');
    if ($action === null || $id === null) {
        abortRequest(400, MSG_INVALID_OPERATION, 'messages.php');
    }
    $find = $db->prepare("SELECT * FROM contact_messages WHERE id = ?");
    $find->execute([$id]);
    $ticket = $find->fetch(PDO::FETCH_ASSOC);
    if (!$ticket) {
        abortRequest(404, 'This message no longer exists. It may have been deleted.', 'messages.php');
    }
    $userId = $_SESSION['user_id'] ?? null;

    if ($action === 'reply') {
        $replyText = $v->message('admin_reply', ['required' => true, 'min' => 2, 'max' => 2000,
            'minMessage' => 'Please write a reply of at least 2 characters.']);
        $replyErrors = $v->errors();

        if ($replyErrors) {
            $replyOld = $ticket;
            $replyOld['admin_reply'] = $replyText;
            $error = 'Reply not sent. ' . MSG_FORM_ERRORS;
            http_response_code(422);
        } else {
            try {
                $stmt = $db->prepare("UPDATE contact_messages SET admin_reply = ?, is_read = 1, replied_at = NOW(), reply_emailed_at = NULL WHERE id = ?");
                $stmt->execute([$replyText, $id]);
                $isGuest = $ticket['sender_type'] === 'guest';
                $emailResult = null;
                if ($isGuest) {
                    $emailResult = sendContactReplyEmail($ticket, $replyText);
                    if ($emailResult === 'sent') {
                        $db->prepare("UPDATE contact_messages SET reply_emailed_at = NOW() WHERE id = ?")->execute([$id]);
                    }
                }
                if (function_exists('logActivity') && $userId) {
                    logActivity($userId, 'MESSAGE_REPLIED', ($isGuest ? "Replied to guest message ID $id (email $emailResult)" : "Replied to customer message ID $id"));
                }
                if (!$isGuest) {
                    setFlash('success', 'Reply saved successfully! The customer can now see it under My Messages.');
                } elseif ($emailResult === 'sent') {
                    setFlash('success', 'Reply sent! It was emailed to ' . $ticket['email'] . ', because guests have no My Messages page.');
                } elseif ($emailResult === 'skipped') {
                    setFlash('success', 'Reply saved. It was not emailed because ' . $ticket['email'] . ' is a reserved test address that cannot receive mail.');
                } else {
                    setFlash('error', 'Your reply has been saved, but email delivery failed. Please try again. The guest has not received it yet; reopen Reply to resend.');
                }
                redirectTo('messages.php');
            } catch (Exception $e) {
                $replyOld = $ticket;
                $replyOld['admin_reply'] = $replyText;
                $error = 'Reply not sent. ' . safeErrorMessage($e, 'Message reply failed');
                http_response_code(500);
            }
        }
    }

    if ($action === 'delete') {
        try {
            $stmt = $db->prepare("DELETE FROM contact_messages WHERE id = ?");
            $stmt->execute([$id]);
            if (function_exists('logActivity') && $userId) {
                logActivity($userId, 'MESSAGE_DELETED', "Deleted message ID $id");
            }
            setFlash('success', 'Message deleted successfully!');
        } catch (Exception $e) {
            setFlash('error', 'Message not deleted. ' . safeErrorMessage($e, 'Message delete failed'));
        }
        redirectTo('messages.php');
    }
}

ensureSupportTables();
$messagesList = $db->query("SELECT * FROM contact_messages ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$followupsByTicket = getSupportFollowups(array_column($messagesList, 'id'));
foreach ($messagesList as &$row) {
    $row['is_guest'] = $row['sender_type'] === 'guest';
    $row['followups'] = array_map(function ($followup) {
        return ['message' => $followup['message'], 'created_at' => $followup['created_at']];
    }, $followupsByTicket[(int)$row['id']] ?? []);
}
unset($row);
$messageCounts = ['all' => count($messagesList), 'new' => 0, 'replied' => 0];
foreach ($messagesList as $countRow) {
    if (!empty($countRow['admin_reply'])) {
        $messageCounts['replied']++;
    } elseif (!$countRow['is_read']) {
        $messageCounts['new']++;
    }
}
$messageQ = isset($_GET['q']) && is_string($_GET['q']) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $_GET['q'])) : '';
if (mb_strlen($messageQ, 'UTF-8') > 100) {
    $messageQ = mb_substr($messageQ, 0, 100, 'UTF-8');
}
$messageFilter = isset($_GET['filter']) && is_string($_GET['filter']) && in_array($_GET['filter'], ['new', 'replied'], true) ? $_GET['filter'] : 'all';
if ($messageQ !== '') {
    $messagesList = array_values(array_filter($messagesList, function ($row) use ($messageQ) {
        $searchable = implode(' ', [
            $row['name'] ?? '',
            $row['email'] ?? '',
            $row['subject'] ?? '',
            $row['message'] ?? '',
            $row['admin_reply'] ?? '',
        ]);
        return mb_stripos($searchable, $messageQ, 0, 'UTF-8') !== false;
    }));
}
if ($messageFilter === 'new') {
    $messagesList = array_values(array_filter($messagesList, function ($row) { return empty($row['admin_reply']) && !$row['is_read']; }));
} elseif ($messageFilter === 'replied') {
    $messagesList = array_values(array_filter($messagesList, function ($row) { return !empty($row['admin_reply']); }));
}
if ($replyOld !== null) {
    $replyOld['is_guest'] = $replyOld['sender_type'] === 'guest';
}
include __DIR__ . '/includes/filter-bar.php';

$newSince = adminTakeNewSince((int)$_SESSION['user_id'], ['messages', 'followups']);
$followupMaxIds = [];
foreach ($followupsByTicket as $ticketId => $ticketFollowups) {
    $followupMaxIds[(int)$ticketId] = max(array_map('intval', array_column($ticketFollowups, 'id')));
}
$isNewMessage = function (array $m) use ($newSince, $followupMaxIds) {
    return (int)$m['id'] > $newSince['messages'] || ($followupMaxIds[(int)$m['id']] ?? 0) > $newSince['followups'];
};

$pageTitle = $pageTitle ?? 'Admin Portal - Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="a-head">
    <div>
        <h1>Customer messages</h1>
        <p>View and reply to inquiries sent through the Contact Us form.</p>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success" role="status"><i class="fa-solid fa-circle-check"></i> <span><?= htmlspecialchars($message) ?></span></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <span><?= htmlspecialchars($error) ?></span></div>
<?php endif; ?>

<div class="mini-stats" role="group" aria-label="Filter messages">
    <?php foreach (['all' => 'All', 'new' => 'New', 'replied' => 'Replied'] as $chipKey => $chipLabel): ?>
        <?php
        $chipParams = [];
        if ($messageQ !== '') {
            $chipParams['q'] = $messageQ;
        }
        if ($chipKey !== 'all') {
            $chipParams['filter'] = $chipKey;
        }
        $chipHref = 'messages.php' . ($chipParams ? '?' . http_build_query($chipParams) : '');
        ?>
        <a href="<?= htmlspecialchars($chipHref) ?>" class="mini-stat<?= $messageFilter === $chipKey ? ' is-active' : '' ?>"<?= $messageFilter === $chipKey ? ' aria-current="true"' : '' ?>>
            <span class="status-pill <?= $chipKey === 'new' ? 'pill-info' : ($chipKey === 'replied' ? 'pill-ok' : 'pill-mute') ?>"><?= $chipLabel ?></span>
            <strong><?= (int)$messageCounts[$chipKey] ?></strong>
        </a>
    <?php endforeach; ?>
</div>

<form method="get" action="messages.php" class="filter-bar" role="search" aria-label="Search customer messages">
    <?= adminFilterSearch('messageSearch', 'q', $messageQ, 'Name, email, subject or message') ?>
    <?= adminFilterActions('messages.php', $messageQ !== '' || $messageFilter !== 'all') ?>
</form>

<div class="admin-filter-results" data-admin-filter-results>
<div class="a-card flush">
    <div class="a-card-bar" data-admin-result-count><?= count($messagesList) ?> message<?= count($messagesList) === 1 ? '' : 's' ?> found</div>
    <div class="a-table-wrap">
        <table class="a-table custom-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Sender</th>
                    <th>Subject &amp; message</th>
                    <th>Date</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($messagesList)): ?>
                    <tr><td colspan="6" class="empty-row"><?= ($messageQ !== '' || $messageFilter !== 'all') ? 'No messages match your filters.' : 'No customer messages found.' ?></td></tr>
                <?php else: ?>
                    <?php foreach ($messagesList as $index => $m): ?>
                        <tr>
                            <td class="faint" data-sort="<?= (int)$m['id'] ?>"><span class="cell-new"><?php if ($isNewMessage($m)): ?><?= newItemDot((int)$m['id'] > $newSince['messages'] ? 'New message' : 'New follow-up') ?><?php endif; ?><?= (int)$m['id'] ?></span></td>
                            <td>
                                <span class="cell-strong"><?= htmlspecialchars($m['name']) ?></span>
                                <span class="sub"><?= htmlspecialchars($m['email']) ?></span>
                                <span class="status-pill <?= $m['is_guest'] ? 'pill-mute' : 'pill-info' ?>" style="margin-top:.3rem;">
                                    <i class="fa-solid <?= $m['is_guest'] ? 'fa-user-secret' : 'fa-user' ?>"></i> <?= $m['is_guest'] ? 'Guest' : 'Registered customer' ?>
                                </span>
                            </td>
                            <td>
                                <span class="cell-strong" style="display:block;"><?= htmlspecialchars($m['subject']) ?></span>
                                <div class="clamp"><?= nl2br(htmlspecialchars($m['message'])) ?></div>
                                <?php if (!empty($m['followups'])): ?>
                                    <span class="status-pill pill-info" style="margin-top:.3rem;"><i class="fa-solid fa-comment-dots"></i> <?= count($m['followups']) ?> follow-up<?= count($m['followups']) === 1 ? '' : 's' ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="muted cell-line"><?= date('M d, Y', strtotime($m['created_at'])) ?><span class="cell-sub"><?= date('h:i A', strtotime($m['created_at'])) ?></span></td>
                            <td>
                                <?php if (!empty($m['admin_reply']) && $m['is_guest'] && empty($m['reply_emailed_at'])): ?>
                                    <span class="status-pill pill-warn" title="The reply is saved but was not emailed. Open Reply and send it again."><i class="fa-solid fa-envelope-circle-check"></i> Replied, not emailed</span>
                                <?php elseif (!empty($m['admin_reply']) && $m['is_guest']): ?>
                                    <span class="status-pill pill-ok"><i class="fa-solid fa-envelope-circle-check"></i> Replied by email</span>
                                <?php elseif (!empty($m['admin_reply'])): ?>
                                    <span class="status-pill pill-ok"><i class="fa-solid fa-check-double"></i> Replied</span>
                                <?php elseif ($m['is_read']): ?>
                                    <span class="status-pill pill-mute">Read</span>
                                <?php else: ?>
                                    <span class="status-pill pill-info">New</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <button type="button" onclick='openViewModal(<?= jsonAttr($m) ?>)' class="btn btn-secondary btn-sm" title="View Full Message">
                                        <i class="fa-solid fa-eye"></i> View
                                    </button>
                                    <button type="button" onclick='openReplyModal(<?= jsonAttr($m) ?>)' class="btn btn-primary btn-sm" data-row-primary title="Reply to Message">
                                        <i class="fa-solid fa-reply"></i> Reply
                                    </button>
                                    <form method="POST" data-confirm="Are you sure you want to delete this message?">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $m['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" title="Delete Message" aria-label="Delete message">
                                            <i class="fa-solid fa-trash"></i> Delete
                                        </button>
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
</div>

<div id="viewModal" class="modal-overlay" style="display: none;">
    <div class="modal-card wide">
        <button type="button" onclick="closeViewModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Customer message</h3>
        <div class="kv-list">
            <div><strong>From:</strong> <span id="view_name"></span> (<span class="faint" id="view_email"></span>)</div>
            <div><strong>Subject:</strong> <span id="view_subject"></span></div>
            <div><strong>Date sent:</strong> <span class="faint" id="view_date"></span></div>
            <div style="padding: .9rem 1rem; border-radius: var(--r-md); background: var(--surface-alt); border: 1px solid var(--line);">
                <strong>Message:</strong>
                <p id="view_msg"></p>
            </div>
            <div id="followupContainer" style="display: none; padding: .9rem 1rem; border-radius: var(--r-md); background: var(--surface-alt); border: 1px solid var(--line);">
                <strong>Customer follow-ups:</strong>
                <div id="view_followups"></div>
            </div>
            <div id="replyContainer" style="padding: .9rem 1rem; border-radius: var(--r-md); background: var(--ok-bg);">
                <strong>Admin reply:</strong>
                <p id="view_reply"></p>
                <div class="faint" style="font-size:.8rem; margin-top:.4rem;">Replied on: <span id="view_replied_at"></span></div>
            </div>
        </div>
    </div>
</div>

<div id="replyModal" class="modal-overlay" style="display: none;">
    <div class="modal-card">
        <button type="button" onclick="closeReplyModal()" class="modal-close" aria-label="Close">&times;</button>
        <h3>Reply to message</h3>
        <form id="replyForm" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="reply">
            <input type="hidden" name="id" id="reply_id">
            <div class="muted" style="margin-bottom:.35rem;"><strong>To:</strong> <span id="reply_to"></span></div>
            <div class="muted" style="margin-bottom:.75rem;"><strong>Subject:</strong> <span id="reply_subj"></span></div>
            <div id="reply_delivery" class="alert alert-info" role="note" style="margin-bottom:1rem;"></div>
            <div class="field">
                <label for="reply_text">Reply message</label>
                <textarea name="admin_reply" id="reply_text" rows="5" required minlength="2" maxlength="2000" data-counter<?= invalidAttr($replyErrors, 'admin_reply') ?> placeholder="Type your response here..." class="textarea<?= invalidClass($replyErrors, 'admin_reply') ?>"></textarea>
                <?= fieldError($replyErrors, 'admin_reply') ?>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">
                <i class="fa-solid fa-paper-plane"></i> Send reply
            </button>
        </form>
    </div>
</div>

<script>
function openViewModal(m) {
    document.getElementById('view_name').innerText = m.name;
    document.getElementById('view_email').innerText = m.email;
    document.getElementById('view_subject').innerText = m.subject;
    document.getElementById('view_date').innerText = m.created_at;
    document.getElementById('view_msg').innerText = m.message;

    var followupBox = document.getElementById('view_followups');
    followupBox.replaceChildren();
    (m.followups || []).forEach(function (followup) {
        var item = document.createElement('p');
        item.textContent = followup.message;
        var stamp = document.createElement('div');
        stamp.className = 'faint';
        stamp.style.fontSize = '.8rem';
        stamp.textContent = followup.created_at;
        followupBox.appendChild(item);
        followupBox.appendChild(stamp);
    });
    document.getElementById('followupContainer').style.display = (m.followups && m.followups.length) ? 'block' : 'none';

    if (m.admin_reply) {
        document.getElementById('replyContainer').style.display = 'block';
        document.getElementById('view_reply').innerText = m.admin_reply;
        document.getElementById('view_replied_at').innerText = m.replied_at || 'N/A';
    } else {
        document.getElementById('replyContainer').style.display = 'none';
    }

    document.getElementById('viewModal').style.display = 'flex';
}
function closeViewModal() { document.getElementById('viewModal').style.display = 'none'; }

function openReplyModal(m, keepErrors) {
    if (!keepErrors && window.FormValidation) FormValidation.clearErrors(document.getElementById('replyForm'));
    document.getElementById('reply_id').value = m.id;
    document.getElementById('reply_to').innerText = m.name + ' (' + m.email + ')';
    document.getElementById('reply_subj').innerText = m.subject;
    document.getElementById('reply_text').value = m.admin_reply || '';
    var delivery = document.getElementById('reply_delivery');
    delivery.innerHTML = '';
    var icon = document.createElement('i');
    icon.className = m.is_guest ? 'fa-solid fa-envelope' : 'fa-solid fa-inbox';
    var note = document.createElement('span');
    note.textContent = m.is_guest
        ? ' This sender is a guest with no account. Your reply will be emailed to ' + m.email + '.'
        : ' This sender has a customer account. They will see your reply under My Messages.';
    delivery.appendChild(icon);
    delivery.appendChild(note);
    document.getElementById('replyModal').style.display = 'flex';
}
function closeReplyModal() { document.getElementById('replyModal').style.display = 'none'; }
<?php if ($replyOld !== null): ?>
document.addEventListener('DOMContentLoaded', function () {
    openReplyModal(<?= json_encode($replyOld, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>, true);
});
<?php endif; ?>
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
