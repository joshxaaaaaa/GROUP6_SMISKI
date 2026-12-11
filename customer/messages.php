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
$contactSuccess = $_SESSION['contact_flash_success'] ?? '';
unset($_SESSION['support_flash_success'], $_SESSION['support_flash_error'], $_SESSION['contact_flash_success']);
$contactFormState = takeFormState('contact');
$contactReturnTo = 'messages.php';
$formSubject = '';
$formMessage = '';
$reopenForm = false;
$openTicketId = isset($_GET['open']) && is_string($_GET['open']) && ctype_digit($_GET['open']) ? (int)$_GET['open'] : 0;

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
            $newTicketId = saveSupportMessage($values, $userId);
            $_SESSION['support_flash_success'] = 'Message sent. Ticket #' . $newTicketId . ' was created.';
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_followup') {
    if (!$isLoggedIn) {
        abortRequest(401, 'Please log in to send a follow-up.', 'login.php');
    }
    $rawTicketId = $_POST['ticket_id'] ?? '';
    $followupTicketId = is_string($rawTicketId) && ctype_digit($rawTicketId) ? (int)$rawTicketId : 0;
    $followupText = is_string($_POST['followup'] ?? null) ? $_POST['followup'] : '';
    $followupResult = $followupTicketId > 0
        ? addSupportFollowup($followupTicketId, $userId, $followupText)
        : ['ok' => false, 'error' => 'That ticket could not be found.'];
    if ($followupResult['ok']) {
        $_SESSION['support_flash_success'] = 'Follow-up sent. Ticket #' . $followupTicketId . ' is still waiting for a reply.';
    } else {
        $_SESSION['support_flash_error'] = $followupResult['error'];
    }
    header('Location: messages.php?open=' . $followupTicketId, true, 303);
    exit;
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

$followupsByTicket = $myMessages ? getSupportFollowups(array_column($myMessages, 'id')) : [];
$ticketCounts = ['all' => count($myMessages), 'pending' => 0, 'answered' => 0, 'closed' => 0];
foreach ($myMessages as $countedTicket) {
    $ticketCounts[supportTicketStatus($countedTicket)]++;
}
$statusMeta = [
    'pending' => ['Pending', 'fa-clock'],
    'answered' => ['Answered', 'fa-circle-check'],
    'closed' => ['Closed', 'fa-lock'],
];

$unreadTicketIds = [];
if ($isLoggedIn && $myMessages && isCustomerLoggedIn() && !isAdminLoggedIn()) {
    $unreadTicketIds = array_flip(customerUnreadReplyIds($userId));
    if ($unreadTicketIds) {
        markCustomerRepliesSeen($userId);
    }
}

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="container sp account-activity-shell">

    <div class="sp-head">
        <div class="sp-head-text">
            <h1>Support &amp; messages</h1>
            <p>Your past inquiries and the replies from our support team</p>
        </div>
    </div>

    <?php if ($messageSuccess): ?>
        <div class="sp-confirm" role="status" id="spConfirm">
            <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
            <span><?= htmlspecialchars($messageSuccess) ?></span>
            <button type="button" class="sp-confirm-close aqua-close-orb" id="spConfirmClose" aria-label="Dismiss message"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </div>
    <?php endif; ?>

    <?php if ($messageError): ?>
        <div class="sp-error" role="alert">
            <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
            <span><?= htmlspecialchars($messageError) ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$isLoggedIn): ?>
        <div class="card empty-state sp-empty-state">
            <div class="es-icon"><i class="fa-regular fa-comments" aria-hidden="true"></i></div>
            <h3>Log in to see your messages</h3>
            <p>Your support conversations are tied to your account.</p>
            <a href="login.php" class="btn btn-primary"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i> Log in</a>
        </div>
    <?php elseif (empty($myMessages)): ?>
        <div class="card empty-state sp-empty-state account-empty-state">
            <div class="account-empty-mascot" aria-hidden="true">
                <img class="account-empty-light" src="../assets/account-activity/empty-messages-light.webp" alt="" width="768" height="768">
                <img class="account-empty-dark" src="../assets/account-activity/empty-messages-dark.webp" alt="" width="768" height="768">
            </div>
            <h3>No messages yet</h3>
            <p>Questions about a series, an order, or a delivery? Send us a note and we'll reply here.</p>
            <button type="button" onclick="openContactPane()" class="btn btn-primary account-aqua-cta"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> New message</button>
        </div>
    <?php else: ?>
        <div class="sp-tabs" role="tablist" aria-label="Filter tickets by status">
            <?php foreach (['all' => 'All', 'pending' => 'Pending', 'answered' => 'Answered', 'closed' => 'Closed'] as $tabKey => $tabLabel): ?>
                <button type="button" class="sp-tab" role="tab" id="spTab-<?= $tabKey ?>" data-filter="<?= $tabKey ?>" aria-selected="<?= $tabKey === 'all' ? 'true' : 'false' ?>" aria-controls="spList" tabindex="<?= $tabKey === 'all' ? '0' : '-1' ?>">
                    <?= $tabLabel ?> <span class="sp-count"><?= (int)$ticketCounts[$tabKey] ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="sp-list" id="spList" role="tabpanel" aria-labelledby="spTab-all">
            <?php foreach ($myMessages as $m): ?>
                <?php
                    $ticketId = (int)$m['id'];
                    $ticketStatus = supportTicketStatus($m);
                    $hasReply = !empty($m['admin_reply']);
                    $followups = $followupsByTicket[$ticketId] ?? [];
                    $thread = [['who' => 'me', 'text' => $m['message'], 'time' => $m['created_at']]];
                    foreach ($followups as $followup) {
                        $thread[] = ['who' => 'me', 'text' => $followup['message'], 'time' => $followup['created_at']];
                    }
                    if ($hasReply) {
                        $thread[] = ['who' => 'staff', 'text' => $m['admin_reply'], 'time' => $m['replied_at'] ?? ($m['created_at'])];
                    }
                    $latest = end($thread);
                    $preview = trim(preg_replace('/\s+/', ' ', (string)$latest['text']));
                    if (mb_strlen($preview, 'UTF-8') > 140) {
                        $preview = mb_substr($preview, 0, 140, 'UTF-8') . '...';
                    }
                    $isOpen = $openTicketId === $ticketId;
                ?>
                <article class="sp-ticket" data-status="<?= $ticketStatus ?>" id="ticket-<?= $ticketId ?>">
                    <h2 class="sp-ticket-title">
                        <button type="button" class="sp-ticket-head" aria-expanded="<?= $isOpen ? 'true' : 'false' ?>" aria-controls="spBody-<?= $ticketId ?>">
                            <span class="sp-ticket-main">
                                <span class="sp-subject"><?php if (isset($unreadTicketIds[$ticketId])): ?><?= newItemDot('New reply') ?> <?php endif; ?><?= htmlspecialchars($m['subject']) ?></span>
                                <span class="sp-meta">Ticket #<?= $ticketId ?> &middot; <?= htmlspecialchars(date('M j, Y', strtotime($m['created_at']))) ?></span>
                                <span class="sp-preview"><?= htmlspecialchars($preview) ?></span>
                            </span>
                            <span class="sp-chip is-<?= $ticketStatus ?>"><i class="fa-solid <?= $statusMeta[$ticketStatus][1] ?>" aria-hidden="true"></i> <?= $statusMeta[$ticketStatus][0] ?></span>
                            <i class="fa-solid fa-chevron-down sp-chevron" aria-hidden="true"></i>
                        </button>
                    </h2>
                    <div class="sp-ticket-body" id="spBody-<?= $ticketId ?>"<?= $isOpen ? '' : ' hidden' ?>>
                        <ol class="sp-thread">
                            <?php foreach ($thread as $entry): ?>
                                <li class="sp-msg is-<?= $entry['who'] ?>">
                                    <span class="sp-avatar" aria-hidden="true"><i class="fa-solid <?= $entry['who'] === 'me' ? 'fa-user' : 'fa-headset' ?>"></i></span>
                                    <div class="sp-msg-body">
                                        <div class="sp-msg-meta"><strong><?= $entry['who'] === 'me' ? 'You' : 'Smiski Support Team' ?></strong> <span><?= htmlspecialchars(date('M j, Y, g:i A', strtotime($entry['time']))) ?></span></div>
                                        <div class="sp-bubble"><?= nl2br(htmlspecialchars($entry['text'])) ?></div>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                        <?php if ($ticketStatus === 'pending'): ?>
                            <p class="sp-waiting"><i class="fa-regular fa-clock" aria-hidden="true"></i> Waiting for a reply &middot; We usually respond within <?= htmlspecialchars(SUPPORT_RESPONSE_TIME) ?></p>
                            <form method="POST" action="messages.php" class="sp-followup">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="send_followup">
                                <input type="hidden" name="ticket_id" value="<?= $ticketId ?>">
                                <div class="sp-followup-field">
                                    <label for="followup-<?= $ticketId ?>">Add a follow-up</label>
                                    <textarea id="followup-<?= $ticketId ?>" name="followup" rows="2" required minlength="2" maxlength="<?= (int)SUPPORT_FOLLOWUP_MAX_LENGTH ?>" placeholder="Share more details or ask another question"></textarea>
                                </div>
                                <button type="submit" class="sp-btn sp-btn-primary"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
            <p class="sp-filter-empty" id="spFilterEmpty" hidden></p>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    const confirmBox = document.getElementById('spConfirm');
    const confirmClose = document.getElementById('spConfirmClose');
    if (confirmBox && confirmClose) {
        confirmClose.addEventListener('click', function () {
            confirmBox.remove();
        });
    }

    document.querySelectorAll('.sp-ticket-head').forEach(function (head) {
        head.addEventListener('click', function () {
            const open = head.getAttribute('aria-expanded') === 'true';
            head.setAttribute('aria-expanded', open ? 'false' : 'true');
            document.getElementById(head.getAttribute('aria-controls')).hidden = open;
        });
    });

    const tabs = Array.from(document.querySelectorAll('.sp-tab'));
    const list = document.getElementById('spList');
    const emptyNote = document.getElementById('spFilterEmpty');
    const emptyText = { pending: 'No pending tickets right now.', answered: 'No answered tickets yet.', closed: 'No closed tickets yet.' };

    function applyFilter(tab, focus) {
        const filter = tab.dataset.filter;
        tabs.forEach(function (item) {
            const active = item === tab;
            item.setAttribute('aria-selected', active ? 'true' : 'false');
            item.tabIndex = active ? 0 : -1;
        });
        list.setAttribute('aria-labelledby', tab.id);
        let shown = 0;
        document.querySelectorAll('.sp-ticket').forEach(function (ticket) {
            const match = filter === 'all' || ticket.dataset.status === filter;
            ticket.hidden = !match;
            if (match) shown++;
        });
        if (emptyNote) {
            emptyNote.hidden = shown > 0;
            emptyNote.textContent = shown > 0 ? '' : (emptyText[filter] || '');
        }
        if (focus) tab.focus();
    }

    tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () { applyFilter(tab, false); });
        tab.addEventListener('keydown', function (event) {
            let next = index;
            if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
            else if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = tabs.length - 1;
            else return;
            event.preventDefault();
            applyFilter(tabs[next], true);
        });
    });

    if (window.location.hash.indexOf('#ticket-') === 0) {
        const target = document.querySelector(window.location.hash);
        if (target) target.scrollIntoView({ block: 'start' });
    }
})();

</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
