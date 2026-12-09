<?php
require_once __DIR__ . '/../../config/db.php';
if (($pageShell ?? '') === 'standalone') {
    echo '</body></html>';
    return;
}
requireAdminAccess();
?>
<?php if (isAdminLoggedIn()): ?>
        </div>
        <footer class="admin-footer">
            <p>&copy; <?= date('Y') ?> Project Smiski - Admin Management System</p>
        </footer>
    </div>
</div>
<?php else: ?>
</div>
<?php endif; ?>

<div class="modal-overlay" id="appConfirmModal" role="alertdialog" aria-modal="true" aria-labelledby="appConfirmTitle" aria-describedby="appConfirmMessage">
    <div class="modal-card app-confirm-card">
        <div class="app-confirm-icon"><i class="fa-solid fa-circle-question" aria-hidden="true"></i></div>
        <h3 id="appConfirmTitle">Please confirm</h3>
        <p id="appConfirmMessage" class="muted"></p>
        <div class="app-confirm-actions">
            <button type="button" class="btn btn-secondary" id="appConfirmCancel">Cancel</button>
            <button type="button" class="btn btn-primary" id="appConfirmAccept">Continue</button>
        </div>
    </div>
</div>

<script src="../assets/js/confirm-dialog.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/confirm-dialog.js') ?>"></script>
<script src="../assets/js/password-toggle.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/password-toggle.js') ?>"></script>
<script>
function toggleSidebar() {
    const sidebar = document.getElementById('adminSidebar');
    if (window.innerWidth <= 992) {
        sidebar.classList.toggle('active');
    } else {
        sidebar.classList.toggle('collapsed');
    }
}
</script>
<script src="../assets/js/admin-ui.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/admin-ui.js') ?>"></script>
</body>
</html>
