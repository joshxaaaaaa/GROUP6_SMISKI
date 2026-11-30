<div class="modal-overlay" id="contactModal" role="dialog" aria-modal="true" aria-labelledby="contactModalTitle" onclick="if (event.target === this) closeContactPane()">
    <div class="modal-card">
        <button type="button" class="modal-close" onclick="closeContactPane()" aria-label="Close">&times;</button>
        <h3 id="contactModalTitle"><i class="fa-solid fa-paper-plane" style="color: var(--glow-deep);"></i> Contact us</h3>
        <p class="muted" style="font-size: 0.92rem; margin-bottom: 1.4rem;">
            Send us a message and our support team will respond shortly.
        </p>

        <form action="index.php" method="POST" onsubmit="const b = this.querySelector('button[type=submit]'); if (b) { b.disabled = true; b.innerHTML = 'Sending...'; }">
            <input type="hidden" name="action" value="submit_contact">
            <input type="hidden" name="form_token" value="<?= htmlspecialchars(generateFormToken('contact_form')) ?>">

            <div class="field">
                <label for="contactName">Name</label>
                <input type="text" id="contactName" name="name" required value="<?= htmlspecialchars($_SESSION['user_name'] ?? '') ?>" class="input" placeholder="Your name">
            </div>

            <div class="field">
                <label for="contactEmail">Email</label>
                <input type="email" id="contactEmail" name="email" required value="<?= htmlspecialchars($_SESSION['user_email'] ?? '') ?>" class="input" placeholder="name@example.com">
            </div>

            <div class="field">
                <label for="contactSubject">Subject</label>
                <input type="text" id="contactSubject" name="subject" required placeholder="What is this about?" class="input">
            </div>

            <div class="field">
                <label for="contactMessage">Message</label>
                <textarea id="contactMessage" name="message" rows="4" required placeholder="Type your message here..." class="textarea"></textarea>
            </div>

            <button type="submit" class="btn btn-primary btn-block btn-lg">
                <i class="fa-solid fa-paper-plane"></i> Send message
            </button>
        </form>
    </div>
</div>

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
function openContactPane() {
    document.getElementById('contactModal').classList.add('active');
}
function closeContactPane() {
    document.getElementById('contactModal').classList.remove('active');
}
</script>
</body>
</html>
