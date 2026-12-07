<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once '../config/db.php';

$db = getDB();

$isLoggedIn = isCustomerLoggedIn() && !isAdminLoggedIn();
$userEmail = $_SESSION['user_email'] ?? '';
$userId = $isLoggedIn ? (int)$_SESSION['user_id'] : 0;

$messageSuccess = $_SESSION['support_flash_success'] ?? '';
$messageError = $_SESSION['support_flash_error'] ?? '';
unset($_SESSION['support_flash_success'], $_SESSION['support_flash_error']);
$formSubject = '';
$formMessage = '';
$reopenForm = false;

$msgErrors = [];
$msgOld = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_message') {
    if (!$isLoggedIn) {
        abortRequest(401, 'Please log in to send a support inquiry.', 'login.php');
    }
    if (isAdminLoggedIn()) {
        abortRequest(403, MSG_UNAUTHORIZED . ' Support inquiries can only be sent from customer accounts.', 'messages.php');
    }

    [$values, $msgErrors] = validateSupportMessage($_POST, $userEmail);
    $msgOld = $values;
    $formSubject = $values['subject'];
    $formMessage = $values['message'];

    if ($msgErrors) {
        $messageError = 'Your message was not sent. ' . MSG_FORM_ERRORS;
        $reopenForm = true;
        http_response_code(422);
    } elseif (isMessageRateLimited($values['email'])) {
        $messageError = MSG_RATE_LIMITED;
        $reopenForm = true;
        http_response_code(429);
    } elseif (!consumeFormToken('support_message', $_POST['form_token'] ?? '')) {
        $_SESSION['support_flash_error'] = MSG_DUPLICATE . ' Your ticket is listed below.';
        header("Location: messages.php", true, 303);
        exit;
    } else {
        try {
            saveSupportMessage($values, $userId);
            $_SESSION['support_flash_success'] = 'Your message has been sent successfully.';
            header("Location: messages.php", true, 303);
            exit;
        } catch (Exception $e) {
            safeErrorMessage($e, 'Support message save failed');
            $messageError = "We couldn't send your message right now. Please try again later.";
            $reopenForm = true;
            http_response_code(500);
        }
    }
}

$supportFormToken = $isLoggedIn ? generateFormToken('support_message') : '';

$myMessages = [];
if ($isLoggedIn && !empty($userEmail)) {
    try {
        $stmt = $db->prepare("SELECT * FROM contact_messages WHERE user_id = ? ORDER BY id DESC");
        $stmt->execute([$userId]);
        $myMessages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $myMessages = [];
    }
}

if (file_exists('includes/header.php')) {
    include 'includes/header.php';
}
?>
<div class="container narrow">

    <div class="page-head">
        <div>
            <h1>Support &amp; messages</h1>
            <p>Your past inquiries and the replies from our support team.</p>
        </div>
        <?php if ($isLoggedIn): ?>
            <button type="button" onclick="openContactPane()" class="btn btn-primary btn-lg">
                <i class="fa-solid fa-paper-plane"></i> New message
            </button>
        <?php else: ?>
            <a href="login.php" class="btn btn-primary btn-lg">
                <i class="fa-solid fa-right-to-bracket"></i> Log in to send a message
            </a>
            <a href="index.php?contact=1" class="btn btn-secondary btn-lg">
                <i class="fa-solid fa-envelope"></i> Contact Us as a guest
            </a>
        <?php endif; ?>
    </div>

    <?php if ($messageSuccess): ?>
        <div class="alert alert-success" role="status">
            <i class="fa-solid fa-circle-check"></i>
            <span><?= htmlspecialchars($messageSuccess) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($messageError): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i>
            <span><?= htmlspecialchars($messageError) ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$isLoggedIn): ?>
        <div class="card empty-state">
            <div class="es-icon"><i class="fa-solid fa-lock"></i></div>
            <h3>Log in to see your messages</h3>
            <p>Your support conversations are tied to your account.</p>
            <a href="login.php" class="btn btn-primary btn-lg">Log in</a>
        </div>
    <?php elseif (empty($myMessages)): ?>
        <div class="card empty-state">
            <div class="es-icon"><i class="fa-solid fa-comments"></i></div>
            <h3>No messages yet</h3>
            <p>Questions about a series, an order, or a delivery? Send us a note and we'll reply here.</p>
            <button type="button" onclick="openContactPane()" class="btn btn-primary btn-lg">Send your first message</button>
        </div>
    <?php else: ?>
        <div class="stack">
            <?php foreach ($myMessages as $m): ?>
                <?php
                    $hasReply = !empty($m['admin_reply'] ?? null);
                    $rawReplyTime = $m['replied_at'] ?? ($m['updated_at'] ?? $m['created_at']);
                    $replyTime = date('M d, Y - h:i A', strtotime($rawReplyTime));
                ?>
                <article class="card thread">
                    <div class="thread-head">
                        <div>
                            <h3><?= htmlspecialchars($m['subject']) ?></h3>
                            <small>Ticket #<?= $m['id'] ?> &bull; <?= date('M d, Y h:i A', strtotime($m['created_at'])) ?></small>
                        </div>
                        <?php if ($hasReply): ?>
                            <span class="status-pill st-delivered"><i class="fa-solid fa-circle-check"></i> Replied</span>
                        <?php else: ?>
                            <span class="status-pill st-pending"><i class="fa-solid fa-clock"></i> Pending</span>
                        <?php endif; ?>
                    </div>

                    <div class="chat">
                        <div class="bubble-row me">
                            <div class="avatar"><i class="fa-solid fa-user"></i></div>
                            <div>
                                <div class="bubble"><?= nl2br(htmlspecialchars($m['message'])) ?></div>
                                <div class="bubble-meta">You &bull; <?= date('M d, h:i A', strtotime($m['created_at'])) ?></div>
                            </div>
                        </div>

                        <?php if ($hasReply): ?>
                            <div class="bubble-row staff">
                                <div class="avatar"><i class="fa-solid fa-headset"></i></div>
                                <div>
                                    <div class="bubble"><?= nl2br(htmlspecialchars($m['admin_reply'])) ?></div>
                                    <div class="bubble-meta">Smiski Support Team &bull; <?= $replyTime ?></div>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="typing-wait"><i class="fa-regular fa-clock"></i> Waiting for a reply from our support team</div>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($isLoggedIn): ?>
<div id="contactPane" class="modal-overlay" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="contactPaneTitle">
    <div class="modal-card" style="max-width: 540px;">
        <button type="button" onclick="closeContactPane()" class="modal-close" aria-label="Close">&times;</button>
        <h3 id="contactPaneTitle" style="margin-bottom: 1.25rem;">Send a support inquiry</h3>
        <form method="POST" action="messages.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="send_message">
            <input type="hidden" name="form_token" value="<?= htmlspecialchars($supportFormToken) ?>">
            <div class="field">
                <label for="msgName">Name</label>
                <input type="text" id="msgName" name="name" required minlength="2" maxlength="100" value="<?= oldValue($msgOld, 'name', $_SESSION['user_name'] ?? '') ?>" class="input<?= invalidClass($msgErrors, 'name') ?>"<?= invalidAttr($msgErrors, 'name') ?>>
                <?= fieldError($msgErrors, 'name') ?>
            </div>
            <div class="field">
                <label for="msgEmail">Email</label>
                <input type="email" id="msgEmail" name="email" required readonly value="<?= htmlspecialchars($userEmail) ?>" class="input">
            </div>
            <div class="field">
                <label for="msgSubject">Subject</label>
                <input type="text" id="msgSubject" name="subject" required minlength="3" maxlength="200" value="<?= htmlspecialchars($formSubject) ?>" class="input<?= invalidClass($msgErrors, 'subject') ?>"<?= invalidAttr($msgErrors, 'subject') ?>>
                <?= fieldError($msgErrors, 'subject') ?>
            </div>
            <div class="field">
                <label for="msgBody">Message</label>
                <textarea id="msgBody" name="message" rows="4" required minlength="10" maxlength="2000" data-counter class="textarea<?= invalidClass($msgErrors, 'message') ?>"<?= invalidAttr($msgErrors, 'message') ?>><?= htmlspecialchars($formMessage) ?></textarea>
                <?= fieldError($msgErrors, 'message') ?>
            </div>
            <div style="display: flex; gap: .65rem; justify-content: flex-end;">
                <button type="button" onclick="closeContactPane()" class="btn btn-secondary">Cancel</button>
                <button type="submit" class="btn btn-primary">Submit inquiry</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<footer class="site-footer">
    <div class="site-footer-inner policy-footer-inner">
        <nav class="footer-links" aria-label="Legal">
            <a href="terms.php">Terms of Service</a>
            <span aria-hidden="true">|</span>
            <a href="privacy.php">Privacy Policy</a>
        </nav>
        <p>&copy; <?= date('Y') ?> Project Smiski. All rights reserved.</p>
    </div>
</footer>

<script>
function openContactPane() {
    const pane = document.getElementById('contactPane');
    if (pane) {
        pane.style.display = 'flex';
    } else {
        window.location.href = 'index.php?contact=1';
    }
}
function closeContactPane() { document.getElementById('contactPane').style.display = 'none'; }

<?php if ($reopenForm): ?>
    window.addEventListener('DOMContentLoaded', () => {
        openContactPane();
    });
<?php endif; ?>
</script>

</body>
</html>
