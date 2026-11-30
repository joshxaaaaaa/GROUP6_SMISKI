<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Ensure the path to db.php is correct
require_once '../config/db.php';

$db = getDB();

// Check if user is logged in
$isLoggedIn = !empty($_SESSION['user_id']) || !empty($_SESSION['user_email']);
$userEmail = $_SESSION['user_email'] ?? '';

// Flash messages set before a redirect (Post/Redirect/Get)
$messageSuccess = $_SESSION['support_flash_success'] ?? '';
$messageError = $_SESSION['support_flash_error'] ?? '';
unset($_SESSION['support_flash_success'], $_SESSION['support_flash_error']);
$formSubject = '';
$formMessage = '';
$reopenForm = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_message') {
    $formSubject = $_POST['subject'] ?? '';
    $formMessage = $_POST['message'] ?? '';

    if (!$isLoggedIn) {
        $messageError = 'You must be logged in to send a support inquiry.';
    } else {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $subject = trim($formSubject);
        $message = trim($formMessage);

        if (empty($name) || empty($email) || empty($subject) || empty($message)) {
            $messageError = 'Please fill in all required fields.';
            $reopenForm = true;
        } elseif (!consumeFormToken('support_message', $_POST['form_token'] ?? '')) {
            // The same form was submitted again (page refresh / double click): do not create another ticket
            $_SESSION['support_flash_error'] = 'This message was already submitted. Your ticket is listed below.';
            header("Location: messages.php");
            exit;
        } else {
            try {
                $stmt = $db->prepare("INSERT INTO contact_messages (name, email, subject, message) VALUES (?, ?, ?, ?)");
                $result = $stmt->execute([$name, $email, $subject, $message]);
                
                if ($result) {
                    $_SESSION['support_flash_success'] = 'Your message has been sent successfully!';
                    // Redirect so refreshing the page does not resubmit the form
                    header("Location: messages.php");
                    exit;
                }
                $messageError = 'Failed to send your message. Please try again.';
                $reopenForm = true;
            } catch (PDOException $e) {
                $messageError = 'Database Error: ' . $e->getMessage();
                $reopenForm = true;
            }
        }
    }
}

$supportFormToken = $isLoggedIn ? generateFormToken('support_message') : '';

$myMessages = [];
if ($isLoggedIn && !empty($userEmail)) {
    try {
        $stmt = $db->prepare("SELECT * FROM contact_messages WHERE email = ? ORDER BY id DESC");
        $stmt->execute([$userEmail]);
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
        <?php endif; ?>
    </div>

    <!-- Success / Error Alerts -->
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

    <!-- Main Content Sections -->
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
                        <!-- Customer message -->
                        <div class="bubble-row me">
                            <div class="avatar"><i class="fa-solid fa-user"></i></div>
                            <div>
                                <div class="bubble"><?= nl2br(htmlspecialchars($m['message'])) ?></div>
                                <div class="bubble-meta">You &bull; <?= date('M d, h:i A', strtotime($m['created_at'])) ?></div>
                            </div>
                        </div>

                        <?php if ($hasReply): ?>
                            <!-- Support reply -->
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

<!-- Modal Popup for New Inquiry -->
<?php if ($isLoggedIn): ?>
<div id="contactPane" class="modal-overlay" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="contactPaneTitle">
    <div class="modal-card" style="max-width: 540px;">
        <button type="button" onclick="closeContactPane()" class="modal-close" aria-label="Close">&times;</button>
        <h3 id="contactPaneTitle" style="margin-bottom: 1.25rem;">Send a support inquiry</h3>
        <form method="POST" action="messages.php" onsubmit="const b = this.querySelector('button[type=submit]'); if (b) { b.disabled = true; b.textContent = 'Sending...'; }">
            <input type="hidden" name="action" value="send_message">
            <input type="hidden" name="form_token" value="<?= htmlspecialchars($supportFormToken) ?>">
            <div class="field">
                <label for="msgName">Name</label>
                <input type="text" id="msgName" name="name" required value="<?= htmlspecialchars($_SESSION['user_name'] ?? '') ?>" class="input">
            </div>
            <div class="field">
                <label for="msgEmail">Email</label>
                <input type="email" id="msgEmail" name="email" required readonly value="<?= htmlspecialchars($userEmail) ?>" class="input">
            </div>
            <div class="field">
                <label for="msgSubject">Subject</label>
                <input type="text" id="msgSubject" name="subject" required value="<?= htmlspecialchars($formSubject) ?>" class="input">
            </div>
            <div class="field">
                <label for="msgBody">Message</label>
                <textarea id="msgBody" name="message" rows="4" required class="textarea"><?= htmlspecialchars($formMessage) ?></textarea>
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
    <div class="site-footer-inner">
        <p>&copy; <?= date('Y') ?> Project Smiski. All rights reserved.</p>
        <nav class="footer-links" aria-label="Footer">
            <a href="index.php">Products</a>
            <a href="about.php">About Us</a>
            <a href="orders.php">Track Orders</a>
        </nav>
    </div>
</footer>

<script>
function openContactPane() { document.getElementById('contactPane').style.display = 'flex'; }
function closeContactPane() { document.getElementById('contactPane').style.display = 'none'; }

<?php if ($reopenForm): ?>
    window.addEventListener('DOMContentLoaded', () => {
        openContactPane();
    });
<?php endif; ?>
</script>

</body>
</html>
