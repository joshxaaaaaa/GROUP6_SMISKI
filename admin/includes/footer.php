<?php
require_once __DIR__ . '/../../config/db.php';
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
</body>
</html>
