<?php
require_once __DIR__ . '/../config/db.php';
$db = getDB();

$catStmt = $db->query("
    SELECT c.*,
           (SELECT p.image FROM products p WHERE p.category_id = c.id AND p.status = 'active' AND p.image != '' LIMIT 1) AS sample_image,
           (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id AND p.status = 'active') AS figure_count
    FROM categories c
    WHERE c.status = 'active'
    ORDER BY LOWER(c.name) ASC
");
$categories = $catStmt->fetchAll();

$normalizeSeriesName = static function (string $name): string {
    $name = preg_replace('/\s+Bundle Series$/iu', '', trim($name)) ?? trim($name);
    $name = preg_replace('/\s+Series$/iu', '', $name) ?? $name;
    $name = preg_replace('/^SMISKI\s+/iu', '', $name) ?? $name;
    return mb_strtolower(trim($name), 'UTF-8');
};

$categoryBySeriesKey = [];
$bundleCategoryId = null;
foreach ($categories as $category) {
    $categoryKey = $normalizeSeriesName((string)$category['name']);
    if ($categoryKey !== '') {
        $categoryBySeriesKey[$categoryKey] = $category;
    }
    if (strtolower(trim((string)$category['name'])) === 'bundle series') {
        $bundleCategoryId = (int)$category['id'];
    }
}

$singleTotalsStmt = $db->query("
    SELECT category_id, SUM(price) AS total
    FROM products
    WHERE status = 'active'
    GROUP BY category_id
");
$singleTotalsByCategoryId = [];
foreach ($singleTotalsStmt->fetchAll() as $totalRow) {
    $singleTotalsByCategoryId[(int)$totalRow['category_id']] = (float)$totalRow['total'];
}

$featuredStmt = $db->query("
    SELECT p.*, c.name AS category_name
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.status = 'active'
    ORDER BY RAND()
    LIMIT 8
");
$featuredProducts = $featuredStmt->fetchAll();
foreach ($featuredProducts as &$featuredProduct) {
    $isBundle = strtolower(trim((string)($featuredProduct['category_name'] ?? ''))) === 'bundle series'
        || preg_match('/\s+Bundle Series$/iu', (string)($featuredProduct['name'] ?? '')) === 1;
    if ($isBundle) {
        $bundleSeries = preg_replace('/\s+Bundle Series$/iu', '', (string)$featuredProduct['name']) ?? (string)$featuredProduct['name'];
        $matchedCategory = $categoryBySeriesKey[$normalizeSeriesName($bundleSeries)] ?? null;
        $featuredProduct['singles_total'] = $matchedCategory
            ? (float)($singleTotalsByCategoryId[(int)$matchedCategory['id']] ?? 0)
            : 0;
    }
}
unset($featuredProduct);

$bundleStmt = $db->query("
    SELECT p.*, c.name AS category_name
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.status = 'active'
      AND (LOWER(TRIM(c.name)) = 'bundle series' OR LOWER(p.name) LIKE '% bundle series')
    ORDER BY p.id ASC
");
$bundleProducts = $bundleStmt->fetchAll();
$featuredBundle = null;
foreach ($bundleProducts as $bundleProduct) {
    $bundleSeries = preg_replace('/\s+Bundle Series$/iu', '', (string)$bundleProduct['name']) ?? (string)$bundleProduct['name'];
    $matchedCategory = $categoryBySeriesKey[$normalizeSeriesName($bundleSeries)] ?? null;
    $figureCount = (int)($matchedCategory['figure_count'] ?? 0);

    if ($figureCount > 0 && (float)$bundleProduct['price'] > 0) {
        $bundleProduct['figure_count'] = $figureCount;
        $featuredBundle = $bundleProduct;
        break;
    }
}

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<main class="container home-page">
    <section class="hero" aria-roledescription="carousel" aria-label="Featured collections">
        <div class="carousel-track" id="carouselTrack">
            <article class="carousel-slide is-active" role="group" aria-roledescription="slide" aria-label="1 of 3" aria-hidden="false" data-slide-index="0">
                <div class="hero-copy">
                    <h1>Little glow-in-the-dark friends for every corner</h1>
                    <p>Cute, quirky, mysterious figures that soak up daylight and glow green once the lights go out. Now available as complete series sets, no duplicates.</p>
                    <div class="hero-actions">
                        <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-store" aria-hidden="true"></i> Shop Now</a>
                    </div>
                </div>
                <div class="hero-art">
                    <img class="hero-art-light" src="../assets/home/hero-slide-1-light.png" alt="Smiski figures glowing gently among glassy shapes">
                    <img class="hero-art-dark" src="../assets/home/hero-slide-1-dark.png" alt="Smiski figures glowing among glassy shapes in the dark">
                </div>
            </article>
            <article class="carousel-slide" role="group" aria-roledescription="slide" aria-label="2 of 3" aria-hidden="true" inert data-slide-index="1">
                <div class="hero-copy">
                    <h1>Pick the exact Smiski you want</h1>
                    <p>Skip the blind-box guessing game. Browse individual figures or grab a guaranteed duplicate-free set.</p>
                    <div class="hero-actions">
                        <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Browse Figures</a>
                    </div>
                </div>
                <div class="hero-art">
                    <img class="hero-art-light" src="../assets/home/hero-slide-2-light.png" alt="Smiski figures arranged in a bright playful scene">
                    <img class="hero-art-dark" src="../assets/home/hero-slide-2-dark.png" alt="Smiski figures arranged in a softly glowing dark scene">
                </div>
            </article>
            <article class="carousel-slide" role="group" aria-roledescription="slide" aria-label="3 of 3" aria-hidden="true" inert data-slide-index="2">
                <div class="hero-copy">
                    <h1>Light up your whole shelf</h1>
                    <p>Collect an entire 6-figure series in one click—charged by daylight, glowing softly all night.</p>
                    <div class="hero-actions">
                        <a href="index.php<?= $bundleCategoryId ? '?category=' . $bundleCategoryId : '' ?>" class="btn btn-primary btn-lg"><i class="fa-solid fa-layer-group" aria-hidden="true"></i> Shop Bundles</a>
                    </div>
                </div>
                <div class="hero-art">
                    <img class="hero-art-light" src="../assets/home/hero-slide-3-light.png" alt="A collection of glowing Smiski figures for a shelf">
                    <img class="hero-art-dark" src="../assets/home/hero-slide-3-dark.png" alt="Glowing Smiski figures lighting up a shelf at night">
                </div>
            </article>
        </div>
        <div class="carousel-dots" id="carouselDots" role="group" aria-label="Choose a featured slide">
            <button type="button" class="dot active" aria-label="Show slide 1" aria-current="true" data-slide="0"></button>
            <button type="button" class="dot" aria-label="Show slide 2" data-slide="1"></button>
            <button type="button" class="dot" aria-label="Show slide 3" data-slide="2"></button>
        </div>
    </section>

    <section class="home-trust" aria-label="Why shop Project Smiski">
        <ul class="home-trust-grid">
            <li class="home-trust-item">
                <span class="home-trust-seal"><img src="../assets/home/trust-authentic.png" alt="100% Authentic seal"></span>
                <span class="home-trust-copy"><strong>100% Authentic</strong><span>Genuine SMISKI only</span></span>
            </li>
            <li class="home-trust-item">
                <span class="home-trust-seal"><img src="../assets/home/trust-glow.png" alt="Glows in the Dark seal"></span>
                <span class="home-trust-copy"><strong>Glows in the Dark</strong><span>Charged by daylight</span></span>
            </li>
            <li class="home-trust-item">
                <span class="home-trust-seal"><img src="../assets/home/trust-packaging.png" alt="Safe Packaging seal"></span>
                <span class="home-trust-copy"><strong>Safe Packaging</strong><span>Bubble-wrapped boxes</span></span>
            </li>
            <li class="home-trust-item">
                <span class="home-trust-seal"><img src="../assets/home/trust-shipping.png" alt="Fast Shipping seal"></span>
                <span class="home-trust-copy"><strong>Fast Shipping</strong><span>Ships in 2–10 business days</span></span>
            </li>
        </ul>
    </section>

    <div class="home-showcase">
        <section class="section home-featured">
            <div class="section-head">
                <div><h2>Featured Smiskis</h2></div>
                <a href="index.php" class="link-arrow">View all products <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a>
            </div>
            <div class="product-grid">
                <?php foreach ($featuredProducts as $product): ?>
                    <?php
                    $isBundle = strtolower(trim((string)($product['category_name'] ?? ''))) === 'bundle series'
                        || preg_match('/\s+Bundle Series$/iu', (string)($product['name'] ?? '')) === 1;
                    if ($isBundle) {
                        $bundleSeries = preg_replace('/\s+Bundle Series$/iu', '', (string)$product['name']) ?? (string)$product['name'];
                        $matchedCategory = $categoryBySeriesKey[$normalizeSeriesName($bundleSeries)] ?? null;
                        $displaySeries = (string)($matchedCategory['name'] ?? $bundleSeries);
                        $displaySeries = preg_replace('/\s+Series$/iu', '', $displaySeries) ?? $displaySeries;
                        $displayTitle = $displaySeries . ' Complete Bundle';
                    } else {
                        $displayTitle = smisProductCardTitle($product, (string)($product['category_name'] ?? 'General'), false);
                        $displayTitle = preg_replace('/^SMISKI\s+/iu', '', $displayTitle) ?? $displayTitle;
                        $displayTitle = preg_replace('/\bSMISKI\b/iu', '', $displayTitle) ?? $displayTitle;
                        $displayTitle = preg_replace('/\s+/', ' ', trim($displayTitle)) ?? trim($displayTitle);
                        $displayTitle = 'SMISKI ' . ucwords($displayTitle);
                    }
                    $productCardOptions = ['saved' => false, 'display_title' => $displayTitle];
                    ?>
                    <?php include __DIR__ . '/includes/product-card.php'; ?>
                <?php endforeach; ?>
            </div>
        </section>

        <?php if (!empty($categories)): ?>
            <section class="section home-series" id="series">
                <div class="section-head"><div><h2>Shop by Series</h2></div></div>
                <div class="series-grid" id="homeSeriesGrid">
                    <?php foreach ($categories as $index => $cat): ?>
                        <?php $isBundleSeries = strtolower(trim((string)$cat['name'])) === 'bundle series'; ?>
                        <a href="index.php?category=<?= (int)$cat['id'] ?>" class="series-tile<?= $isBundleSeries ? ' is-bundle-series' : '' ?>"<?= $index >= 6 ? ' hidden' : '' ?>>
                            <span class="series-orb">
                                <?php if (!empty($cat['sample_image'])): ?>
                                    <img src="../<?= htmlspecialchars($cat['sample_image'], ENT_QUOTES, 'UTF-8') ?>" alt="Example figure from <?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?>" class="product-img" loading="lazy">
                                <?php else: ?>
                                    <i class="fa-solid fa-box" aria-hidden="true"></i>
                                <?php endif; ?>
                            </span>
                            <span class="series-name"><?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php if (count($categories) > 6): ?>
                    <button type="button" class="btn btn-secondary home-series-toggle" id="homeSeriesToggle" aria-expanded="false" aria-controls="homeSeriesGrid">
                        View all <?= count($categories) ?> series
                    </button>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($featuredBundle): ?>
            <section class="home-shelf" aria-labelledby="homeShelfTitle">
                <div class="home-shelf-visual">
                    <img
                        class="home-shelf-static-art home-shelf-static-art-light"
                        src="../assets/home/complete-the-series-light.png"
                        alt="Six Smiski figures displayed together on a transparent shelf"
                        loading="lazy"
                    >
                    <img
                        class="home-shelf-static-art home-shelf-static-art-dark"
                        src="../assets/home/complete-the-series-dark.png"
                        alt="Six glowing Smiski figures displayed together on a transparent shelf"
                        loading="lazy"
                    >
                </div>
                <div class="home-shelf-copy">
                    <p class="home-shelf-eyebrow">Complete collection</p>
                    <h2 id="homeShelfTitle">Get the whole shelf</h2>
                    <p class="home-shelf-meta">
                        <span class="home-shelf-count" id="homeShelfFigureCount"><?= (int)$featuredBundle['figure_count'] ?> figures</span>
                        <strong id="homeShelfPrice">₱<?= number_format((float)$featuredBundle['price'], 2) ?></strong>
                    </p>
                    <a class="btn btn-primary home-shelf-button" href="index.php<?= $bundleCategoryId ? '?category=' . $bundleCategoryId : '' ?>">
                        Shop the set
                    </a>
                </div>
            </section>
        <?php endif; ?>

        <section class="home-faq" aria-labelledby="homeFaqTitle">
            <div class="home-faq-intro">
                <h2 id="homeFaqTitle">Questions</h2>
                <div class="home-faq-mascot">
                    <img class="home-faq-mascot-light" src="../assets/home/faq-mascot-light.png" alt="A friendly SMISKI mascot">
                    <img class="home-faq-mascot-dark" src="../assets/home/faq-mascot-dark.png" alt="A friendly SMISKI mascot glowing in the dark">
                </div>
                <p>Quick answers about our figures, shipping and returns.</p>
                <button type="button" class="btn btn-primary" onclick="openContactPane()">Contact Us</button>
            </div>
            <div class="home-faq-list">
                <article class="home-faq-item is-open">
                    <h3>
                        <button type="button" class="home-faq-question" id="homeFaqQuestion1" aria-expanded="true" aria-controls="homeFaqAnswer1">
                            <span>Are the figures authentic?</span><span class="home-faq-icon" aria-hidden="true"></span>
                        </button>
                    </h3>
                    <div class="home-faq-answer" id="homeFaqAnswer1" role="region" aria-labelledby="homeFaqQuestion1" aria-hidden="false">
                        <div class="home-faq-answer-inner"><p>Yes. We sell only genuine SMISKI figures, in their original packaging.</p></div>
                    </div>
                </article>
                <article class="home-faq-item">
                    <h3>
                        <button type="button" class="home-faq-question" id="homeFaqQuestion2" aria-expanded="false" aria-controls="homeFaqAnswer2">
                            <span>How long does shipping take?</span><span class="home-faq-icon" aria-hidden="true"></span>
                        </button>
                    </h3>
                    <div class="home-faq-answer" id="homeFaqAnswer2" role="region" aria-labelledby="homeFaqQuestion2" aria-hidden="true" inert>
                        <div class="home-faq-answer-inner"><p>Orders usually arrive in 2 to 5 business days within Metro Manila and 5 to 10 business days for provincial addresses.</p></div>
                    </div>
                </article>
                <article class="home-faq-item">
                    <h3>
                        <button type="button" class="home-faq-question" id="homeFaqQuestion3" aria-expanded="false" aria-controls="homeFaqAnswer3">
                            <span>Can I return an item?</span><span class="home-faq-icon" aria-hidden="true"></span>
                        </button>
                    </h3>
                    <div class="home-faq-answer" id="homeFaqAnswer3" role="region" aria-labelledby="homeFaqQuestion3" aria-hidden="true" inert>
                        <div class="home-faq-answer-inner"><p>Yes. If your item arrives damaged or incorrect, contact us within 7 days of delivery with a photo, and we'll replace or refund it.</p></div>
                    </div>
                </article>
                <article class="home-faq-item">
                    <h3>
                        <button type="button" class="home-faq-question" id="homeFaqQuestion4" aria-expanded="false" aria-controls="homeFaqAnswer4">
                            <span>How long do they glow?</span><span class="home-faq-icon" aria-hidden="true"></span>
                        </button>
                    </h3>
                    <div class="home-faq-answer" id="homeFaqAnswer4" role="region" aria-labelledby="homeFaqQuestion4" aria-hidden="true" inert>
                        <div class="home-faq-answer-inner"><p>Charge your figure under a bright light for a few minutes. The glow is strongest right after the lights go out and slowly fades over time.</p></div>
                    </div>
                </article>
            </div>
        </section>
    </div>
    </main>

<script src="../assets/js/home-page.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/home-page.js') ?>"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
