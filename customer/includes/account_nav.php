<?php
$accountPage = basename($_SERVER['PHP_SELF']);
$accountLinks = [
    'profile.php' => ['fa-solid fa-id-card', 'My Profile'],
    'change_password.php' => ['fa-solid fa-key', 'Change Password'],
    'saved.php' => ['fa-solid fa-heart', 'Saved Lists'],
    'orders.php' => ['fa-solid fa-receipt', 'My Orders'],
    'messages.php' => ['fa-solid fa-comments', 'My Messages'],
];
?>
<nav class="pill-row account-nav" aria-label="My Account">
    <?php foreach ($accountLinks as $href => [$icon, $label]): ?>
        <?php $isCurrent = $accountPage === $href; ?>
        <a href="<?= htmlspecialchars($href) ?>" class="pill<?= $isCurrent ? ' active' : '' ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>>
            <i class="<?= $icon ?>"></i> <?= htmlspecialchars($label) ?>
        </a>
    <?php endforeach; ?>
</nav>
