<?php
$undoPillEndpoint = $undoPillEndpoint ?? 'cart.php';
$undoPillReturnTo = $undoPillReturnTo ?? $undoPillEndpoint;
?>
<div class="cart-undo" data-undo-pill role="status" aria-live="polite">
    <span class="cart-undo-copy"><?= htmlspecialchars($undoPillMessage, ENT_QUOTES, 'UTF-8') ?></span>
    <form method="POST" action="<?= htmlspecialchars($undoPillEndpoint, ENT_QUOTES, 'UTF-8') ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="undo_remove">
        <input type="hidden" name="return_to" value="<?= htmlspecialchars($undoPillReturnTo, ENT_QUOTES, 'UTF-8') ?>">
        <button class="cart-undo-restore" type="submit"><span>Undo</span></button>
    </form>
</div>
