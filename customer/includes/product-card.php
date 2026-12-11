<?php
$productCardOptions = $productCardOptions ?? [];
$isSavedCard = ($productCardOptions['saved'] ?? false) === true;
$productCardActive = !$isSavedCard || ($productCardOptions['active'] ?? false) === true;
$isBundle = strtolower(trim((string)($product['category_name'] ?? ''))) === 'bundle series'
    || preg_match('/\s+Bundle Series$/i', (string)($product['name'] ?? '')) === 1;
$availabilityState = smisProductAvailabilityState($product);
$canPurchase = smisProductIsPurchasable($product);
$isImageDimmed = in_array($availabilityState, ['out_of_stock', 'restocking'], true);
$seriesName = $isSavedCard
    ? (string)($productCardOptions['series_name'] ?? 'General')
    : ($isBundle
        ? preg_replace('/\s+Bundle Series$/i', '', (string)$product['name'])
        : (string)($product['category_name'] ?? 'General'));
$cardTitle = trim((string)($productCardOptions['display_title'] ?? ''));
if ($cardTitle === '') {
    $cardTitle = smisProductCardTitle($product, $seriesName, $isBundle);
}
$bundleEachPrice = (float)$product['price'] / 6;
$bundleSavings = $isBundle ? (float)($product['singles_total'] ?? 0) - (float)$product['price'] : 0;
$availabilityTag = $isSavedCard
    ? (in_array($availabilityState, ['low_stock', 'out_of_stock'], true) ? renderProductAvailabilityTag($product) : '')
    : renderProductAvailabilityTag($product);
$cardClasses = 'product-card'
    . ($isSavedCard ? ' saved-item' : '')
    . ($isImageDimmed ? ' is-image-dimmed' : '')
    . ($isSavedCard && !$productCardActive ? ' is-unavailable' : '')
    . ($isBundle ? ' is-bundle' : '');
$savedTimestamp = !empty($productCardOptions['saved_at']) ? (int)strtotime($productCardOptions['saved_at']) : 0;
?>
<?php if ($isSavedCard): ?>
<li class="<?= $cardClasses ?>" data-product-id="<?= (int)$product['id'] ?>" data-series="<?= htmlspecialchars($seriesName, ENT_QUOTES, 'UTF-8') ?>" data-price="<?= htmlspecialchars(number_format((float)$product['price'], 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>" data-saved-at="<?= $savedTimestamp ?>" data-saved-id="<?= (int)($productCardOptions['saved_id'] ?? 0) ?>">
<?php else: ?>
<article class="<?= $cardClasses ?>">
<?php endif; ?>
    <div class="pedestal">
        <?php if (!empty($product['image'])): ?>
            <img src="../<?= htmlspecialchars($product['image']) ?>" alt="<?= htmlspecialchars($cardTitle, ENT_QUOTES, 'UTF-8') ?>" class="product-img" loading="lazy">
        <?php else: ?>
            <i class="fa-solid fa-box-open ph-icon" aria-hidden="true"></i>
        <?php endif; ?>
        <?= $availabilityTag ?>
    </div>
    <?= renderSaveButton($product) ?>

    <div class="pc-body">
        <div class="pc-copy">
            <span class="pc-eyebrow"><?= htmlspecialchars($seriesName) ?><?= $isBundle ? ' · 6 figures' : '' ?></span>
            <h4>
                <?php if ($productCardActive): ?>
                    <a href="product.php?id=<?= (int)$product['id'] ?>" aria-label="<?= htmlspecialchars($cardTitle, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($cardTitle) ?></a>
                <?php else: ?>
                    <?= htmlspecialchars($cardTitle) ?>
                <?php endif; ?>
            </h4>
        </div>

        <div class="pc-bottom">
            <div class="pc-price-row">
                <div class="pc-pricing">
                    <span class="price">₱<?= number_format((float)$product['price'], 2) ?></span>
                    <?php if ($isBundle): ?>
                        <span class="pc-price-secondary">
                            <span class="pc-per-figure">₱<?= number_format($bundleEachPrice, 2) ?> each</span>
                            <?php if ($bundleSavings > 0): ?><span class="pc-savings">Save ₱<?= number_format($bundleSavings, 2) ?></span><?php endif; ?>
                        </span>
                    <?php else: ?>
                        <span class="pc-price-secondary pc-price-placeholder" aria-hidden="true">&nbsp;</span>
                    <?php endif; ?>
                </div>
                <?php if (!$isSavedCard && function_exists('isAdminLoggedIn') && isAdminLoggedIn()): ?>
                    <button type="button" class="cart-icon-btn" disabled aria-disabled="true" aria-label="Cart disabled in Admin mode">
                        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
                    </button>
                <?php elseif (!$isSavedCard): ?>
                    <button type="button" class="cart-icon-btn" aria-label="Add <?= htmlspecialchars($cardTitle, ENT_QUOTES, 'UTF-8') ?> to cart" <?= !$canPurchase ? 'disabled aria-disabled="true"' : '' ?> onclick='addToCart(<?= (int)$product['id'] ?>, <?= htmlspecialchars(json_encode($product['name']), ENT_QUOTES, 'UTF-8') ?>, this)'>
                        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
                    </button>
                <?php elseif ($canPurchase): ?>
                    <button type="button" class="cart-icon-btn" aria-label="Add <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?> to cart" onclick='addToCart(<?= (int)$product['id'] ?>, <?= htmlspecialchars(json_encode($product['name']), ENT_QUOTES, 'UTF-8') ?>, this)'>
                        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
                    </button>
                <?php else: ?>
                    <button type="button" class="cart-icon-btn" disabled aria-disabled="true" aria-label="Add <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?> to cart">
                        <i class="fa-solid fa-cart-plus" aria-hidden="true"></i>
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php if ($isSavedCard): ?>
</li>
<?php else: ?>
</article>
<?php endif; ?>
