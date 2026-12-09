<?php
if (($pageShell ?? '') === 'standalone') {
    echo '</body></html>';
    return;
}
?>
<div class="modal-overlay" id="contactModal" role="dialog" aria-modal="true" aria-labelledby="contactModalTitle" onclick="if (event.target === this) closeContactPane()">
    <div class="modal-card">
        <button type="button" class="modal-close" onclick="closeContactPane()" aria-label="Close">&times;</button>
        <h3 id="contactModalTitle">Contact us</h3>
        <p class="muted" style="font-size: 0.92rem; margin-bottom: 1.4rem;">
            Send us a message and our support team will respond shortly.
        </p>

        <?php
        $contactState = $contactFormState ?? ['errors' => [], 'old' => []];
        $cErr = $contactState['errors'];
        $cOld = $contactState['old'];
        $contactEmailLocked = isCustomerLoggedIn() && !isAdminLoggedIn();
        ?>
        <form action="index.php" method="POST" id="contactForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="submit_contact">
            <?php if (($contactReturnTo ?? '') === 'messages.php'): ?>
                <input type="hidden" name="return" value="messages.php">
            <?php endif; ?>
            <input type="hidden" name="form_token" value="<?= htmlspecialchars(generateFormToken('contact_form')) ?>">

            <div class="field">
                <label for="contact_name">Full Name</label>
                <input type="text" id="contact_name" name="name" required minlength="2" maxlength="100" class="input<?= invalidClass($cErr, 'name') ?>"<?= invalidAttr($cErr, 'name') ?> value="<?= oldValue($cOld, 'name', $_SESSION['user_name'] ?? '') ?>" placeholder="Your name">
                <?= fieldError($cErr, 'name') ?>
            </div>

            <div class="field">
                <label for="contact_email">Email Address</label>
                <input type="email" id="contact_email" name="email" required maxlength="100" <?= $contactEmailLocked ? 'readonly title="Messages are sent from your account email"' : '' ?> class="input<?= invalidClass($cErr, 'email') ?>"<?= invalidAttr($cErr, 'email') ?> value="<?= $contactEmailLocked ? htmlspecialchars($_SESSION['user_email'] ?? '') : oldValue($cOld, 'email', $_SESSION['user_email'] ?? '') ?>" placeholder="name@example.com">
                <?= fieldError($cErr, 'email') ?>
            </div>

            <div class="field">
                <label for="contact_subject">Subject</label>
                <input type="text" id="contact_subject" name="subject" required minlength="3" maxlength="200" placeholder="What is this about?" class="input<?= invalidClass($cErr, 'subject') ?>"<?= invalidAttr($cErr, 'subject') ?> value="<?= oldValue($cOld, 'subject') ?>">
                <?= fieldError($cErr, 'subject') ?>
            </div>

            <div class="field">
                <label for="contact_message">Message</label>
                <textarea id="contact_message" name="message" rows="4" required minlength="10" maxlength="2000" data-counter placeholder="Type your message here..." class="textarea<?= invalidClass($cErr, 'message') ?>"<?= invalidAttr($cErr, 'message') ?>><?= oldValue($cOld, 'message') ?></textarea>
                <?= fieldError($cErr, 'message') ?>
            </div>

            <button type="submit" class="btn btn-primary btn-block btn-lg">
                <i class="fa-solid fa-paper-plane"></i> Send message
            </button>
        </form>
    </div>
</div>

<?php if (!defined('POLICY_DOCUMENT_PAGE')): ?>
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
<?php endif; ?>

<script>
function openContactPane() {
    document.getElementById('contactModal').classList.add('active');
}
function closeContactPane() {
    document.getElementById('contactModal').classList.remove('active');
}
<?php if (!empty($cErr) || (($_GET['contact'] ?? '') === '1')): ?>
document.addEventListener('DOMContentLoaded', openContactPane);
<?php endif; ?>
</script>
<?php if (!empty($smisWidgetEnabled)): ?>
<?php require __DIR__ . '/smis_widget.php'; ?>
<script src="../assets/js/smis-chat.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/smis-chat.js') ?>"></script>
<?php endif; ?>
<script src="../assets/js/password-toggle.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/password-toggle.js') ?>"></script>
</body>
</html>
