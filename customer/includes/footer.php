<?php
if (($pageShell ?? '') === 'standalone') {
    echo '</body></html>';
    return;
}

$contactState = $contactFormState ?? ['errors' => [], 'old' => []];
$cErr = $contactState['errors'];
$cOld = $contactState['old'];
$contactEmailLocked = isCustomerLoggedIn() && !isAdminLoggedIn();
$contactWasSent = !empty($contactSuccess);
$contactOpenOnLoad = !empty($cErr)
    || !empty($contactError)
    || $contactWasSent
    || (($_GET['contact'] ?? '') === '1');
?>
<div class="modal-overlay contact-modal-overlay" id="contactModal" role="dialog" aria-modal="true" aria-labelledby="<?= $contactWasSent ? 'contactSuccessTitle' : 'contactModalTitle' ?>" aria-describedby="<?= $contactWasSent ? 'contactSuccessDescription' : 'contactModalDescription' ?>" onclick="if (event.target === this) closeContactPane()">
    <div class="modal-card contact-modal-card">
        <button type="button" class="modal-close contact-modal-close" onclick="closeContactPane()" aria-label="Close">&times;</button>

        <div class="contact-form-view" id="contactFormView"<?= $contactWasSent ? ' hidden' : '' ?>>
            <div class="contact-modal-header">
                <h2 id="contactModalTitle">Contact us</h2>
                <p class="contact-modal-intro" id="contactModalDescription">Send us a message and our support team will respond shortly.</p>
            </div>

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

                <div class="field contact-message-field">
                    <label for="contact_message">Message</label>
                    <textarea id="contact_message" name="message" rows="4" required minlength="10" maxlength="2000" placeholder="Type your message here..." class="textarea<?= invalidClass($cErr, 'message') ?>"<?= invalidAttr($cErr, 'message') ?>><?= oldValue($cOld, 'message') ?></textarea>
                    <small class="char-counter contact-message-counter" id="contactMessageCounter" aria-live="polite">0 / 2000</small>
                    <?= fieldError($cErr, 'message') ?>
                </div>

                <div class="contact-submit-dock">
                    <button type="submit" class="btn btn-primary btn-block btn-lg contact-send-button">
                        <span class="contact-button-content"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send message</span>
                    </button>
                </div>
            </form>
        </div>

        <section class="contact-success-view" id="contactSuccessView" role="status" aria-live="polite" aria-labelledby="contactSuccessTitle"<?= $contactWasSent ? '' : ' hidden' ?>>
            <picture class="contact-sent-mascot" aria-hidden="true">
                <img class="contact-sent-light" src="../assets/contact/sent-mascot-light.jpeg" alt="">
                <img class="contact-sent-dark" src="../assets/contact/sent-mascot-dark.jpeg" alt="">
            </picture>
            <h2 id="contactSuccessTitle">Message sent!</h2>
            <p id="contactSuccessDescription">We'll get back to you shortly.</p>
            <button type="button" class="btn btn-primary contact-done-button" onclick="closeContactPane()"><span class="contact-button-content">Done</span></button>
        </section>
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
var contactModal = document.getElementById('contactModal');
var contactReturnFocus = null;

function openContactPane() {
    if (!contactModal || contactModal.classList.contains('active')) return;
    contactReturnFocus = document.activeElement;
    contactModal.classList.add('active');
    document.body.classList.add('contact-modal-open');

    var focusTarget = contactModal.querySelector('#contactSuccessView:not([hidden])')
        ? contactModal.querySelector('.contact-done-button')
        : contactModal.querySelector('[aria-invalid="true"]')
            || (window.matchMedia('(max-width: 640px)').matches
                ? contactModal.querySelector('.contact-modal-close')
                : contactModal.querySelector('#contact_name'));
    if (focusTarget) focusTarget.focus({ preventScroll: true });
}
function closeContactPane() {
    if (!contactModal || !contactModal.classList.contains('active')) return;
    contactModal.classList.remove('active');
    document.body.classList.remove('contact-modal-open');
    if (contactReturnFocus && contactReturnFocus.isConnected) {
        contactReturnFocus.focus({ preventScroll: true });
    }
}

if (contactModal) {
    contactModal.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeContactPane();
        }
    });

    var contactMessage = contactModal.querySelector('#contact_message');
    var contactCounter = contactModal.querySelector('#contactMessageCounter');
    if (contactMessage && contactCounter) {
        var updateContactCounter = function () {
            var length = Array.from(contactMessage.value).length;
            contactCounter.textContent = length + ' / 2000';
            contactCounter.classList.toggle('is-warning', length > 1800 && length < 2000);
            contactCounter.classList.toggle('is-limit', length >= 2000);
        };
        contactMessage.addEventListener('input', updateContactCounter);
        updateContactCounter();
    }

}

<?php if ($contactOpenOnLoad): ?>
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
