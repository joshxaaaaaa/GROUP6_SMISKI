<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/support_email.php';

/** A sender is a guest when no customer account uses their email, so they can't see replies in My Messages. */
function contactSenderIsGuest(PDO $db, string $email): bool {
    $stmt = $db->prepare("SELECT 1 FROM users WHERE email = ? AND role = 'customer' LIMIT 1");
    $stmt->execute([$email]);
    return $stmt->fetchColumn() === false;
}

if (!isAdminLoggedIn()) {
    header("Location: login.php");
    exit;
}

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
                $isGuest = contactSenderIsGuest($db, (string)$ticket['email']);
                $emailResult = null;
                if ($isGuest) {
                    // Guests can't log in to see My Messages, so the reply is emailed to them.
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
                    setFlash('error', 'Reply saved, but the email to ' . $ticket['email'] . ' could not be sent, so the guest has not received it yet. Check the email settings, then open Reply and send it again.');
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

$messagesList = $db->query("
    SELECT m.*, NOT EXISTS (SELECT 1 FROM users u WHERE u.email = m.email AND u.role = 'customer') AS is_guest
    FROM contact_messages m
    ORDER BY m.id DESC
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($messagesList as &$row) {
    $row['is_guest'] = (bool)(int)$row['is_guest'];
}
unset($row);
if ($replyOld !== null) {
    $replyOld['is_guest'] = contactSenderIsGuest($db, (string)$replyOld['email']);
}

require_once __DIR__ . '/includes/header.php';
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

<div class="a-card flush">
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
                    <tr><td colspan="6" class="empty-row">No customer messages found.</td></tr>
                <?php else: ?>
                    <?php foreach ($messagesList as $index => $m): ?>
                        <tr>
                            <td class="faint"><?= $m['id'] ?></td>
                            <td>
                                <span class="cell-strong"><?= htmlspecialchars($m['name']) ?></span>
                                <span class="sub"><?= htmlspecialchars($m['email']) ?></span>
                                <span class="status-pill <?= $m['is_guest'] ? 'pill-mute' : 'pill-info' ?>" style="margin-top:.3rem;">
                                    <i class="fa-solid <?= $m['is_guest'] ? 'fa-user-secret' : 'fa-user' ?>"></i> <?= $m['is_guest'] ? 'Guest' : 'Customer' ?>
                                </span>
                            </td>
                            <td>
                                <span class="cell-strong" style="display:block;"><?= htmlspecialchars($m['subject']) ?></span>
                                <div class="clamp"><?= nl2br(htmlspecialchars($m['message'])) ?></div>
                            </td>
                            <td class="muted" style="white-space:nowrap;"><?= date('M d, Y h:i A', strtotime($m['created_at'])) ?></td>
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
                                    <button type="button" onclick='openReplyModal(<?= jsonAttr($m) ?>)' class="btn btn-primary btn-sm" title="Reply to Message">
                                        <i class="fa-solid fa-reply"></i> Reply
                                    </button>
                                    <form method="POST" onsubmit="return confirm('Are you sure you want to delete this message?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $m['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm" title="Delete Message" aria-label="Delete message">
                                            <i class="fa-solid fa-trash"></i>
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

<?php require_once __DIR__ . '/includes/footer.php'; ?>
