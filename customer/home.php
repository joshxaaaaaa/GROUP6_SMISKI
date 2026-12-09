<?php
require_once __DIR__ . '/../config/db.php';
$db = getDB();

$stmt = $db->query("SELECT p.*, c.name AS category_name,
                    (SELECT SUM(single.price)
                     FROM products single
                     INNER JOIN categories single_category ON single.category_id = single_category.id
                     WHERE single_category.name = TRIM(REPLACE(p.name, ' Bundle Series', ''))) AS singles_total
                    FROM products p
                    LEFT JOIN categories c ON p.category_id = c.id
                    WHERE p.status = 'active'
                    ORDER BY RAND() LIMIT 8");
$featuredProducts = $stmt->fetchAll();

$bundleStmt = $db->query("SELECT p.*, c.name AS category_name,
                    (SELECT SUM(single.price)
                     FROM products single
                     INNER JOIN categories single_category ON single.category_id = single_category.id
                     WHERE single_category.name = TRIM(REPLACE(p.name, ' Bundle Series', ''))) AS singles_total
                    FROM products p
                    LEFT JOIN categories c ON p.category_id = c.id
                    WHERE p.status = 'active'
                      AND (LOWER(TRIM(c.name)) = 'bundle series' OR p.name LIKE '% Bundle Series')
                    ORDER BY p.id ASC LIMIT 1");
$featuredBundle = $bundleStmt->fetch() ?: null;

$catStmt = $db->query("
    SELECT c.*, 
           (SELECT p.image FROM products p WHERE p.category_id = c.id AND p.status = 'active' AND p.image != '' LIMIT 1) AS sample_image
    FROM categories c 
    WHERE c.status = 'active' 
    ORDER BY LOWER(c.name) ASC
");
$categories = $catStmt->fetchAll();

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<?php
    $heroImgs = [];
    foreach ($featuredProducts as $fp) {
        if (!empty($fp['image'])) { $heroImgs[] = ['image' => $fp['image'], 'name' => $fp['name']]; }
    }
    $heroImg = function ($i) use ($heroImgs) {
        return $heroImgs ? $heroImgs[$i % count($heroImgs)] : null;
    };
?>
<div class="container home-page">

    <section class="hero" aria-roledescription="carousel" aria-label="Featured collections">
        <div class="carousel-track" id="carouselTrack">

            <div class="carousel-slide">
                <div class="hero-copy">
                    <h1>Little glow-in-the-dark friends for every corner</h1>
                    <p>Cute, quirky, mysterious figures that soak up daylight and glow green once the lights go out. Now available as complete series sets, no duplicates.</p>
                    <div class="hero-actions">
                        <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-store"></i> Shop Now</a>
                    </div>
                </div>
                <?php $h = $heroImg(0); ?>
                <div class="pedestal hero-stage">
                    <?php if ($h): ?>
                        <img src="../<?= htmlspecialchars($h['image']) ?>" alt="<?= htmlspecialchars($h['name']) ?>">
                    <?php else: ?>
                        <i class="fa-solid fa-ghost ph-icon" style="font-size:4rem;"></i>
                    <?php endif; ?>
                </div>
            </div>

            <div class="carousel-slide">
                <div class="hero-copy">
                    <h1>Complete series bundles</h1>
                    <p>Buy whole series sets directly and fill your shelf without getting repeats.</p>
                    <div class="hero-actions">
                        <a href="index.php?category=<?= htmlspecialchars($categories[0]['id'] ?? 1) ?>" class="btn btn-primary btn-lg"><i class="fa-solid fa-layer-group"></i> Shop Now</a>
                    </div>
                </div>
                <?php $h = $heroImg(1); ?>
                <div class="pedestal hero-stage is-box">
                    <?php if ($h): ?>
                        <img src="../<?= htmlspecialchars($h['image']) ?>" alt="<?= htmlspecialchars($h['name']) ?>">
                    <?php else: ?>
                        <i class="fa-solid fa-layer-group ph-icon" style="font-size:4rem;"></i>
                    <?php endif; ?>
                </div>
            </div>

            <div class="carousel-slide">
                <div class="hero-copy">
                    <h1>Luminous room companions</h1>
                    <p>They absorb light during the day and give off a soft, comforting green glow when you turn the lights off. Try the theme toggle up top.</p>
                    <div class="hero-actions">
                        <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-lightbulb"></i> Shop Now</a>
                    </div>
                </div>
                <?php $h = $heroImg(2); ?>
                <div class="pedestal hero-stage">
                    <?php if ($h): ?>
                        <img src="../<?= htmlspecialchars($h['image']) ?>" alt="<?= htmlspecialchars($h['name']) ?>">
                    <?php else: ?>
                        <i class="fa-solid fa-lightbulb ph-icon" style="font-size:4rem;"></i>
                    <?php endif; ?>
                </div>
            </div>

        </div>

        <div class="carousel-dots" id="carouselDots">
            <span class="dot active" onclick="currentSlide(0)"></span>
            <span class="dot" onclick="currentSlide(1)"></span>
            <span class="dot" onclick="currentSlide(2)"></span>
        </div>
    </section>

    <script>
        let slideIndex = 0;
        const slides = document.querySelectorAll('.carousel-slide');
        const dots = document.querySelectorAll('.dot');
        const track = document.getElementById('carouselTrack');
        let slideInterval;

        function updateCarousel() {
            track.style.transform = `translateX(-${slideIndex * 100}%)`;
            dots.forEach((dot, index) => {
                dot.classList.toggle('active', index === slideIndex);
            });
        }

        function nextSlide() {
            slideIndex = (slideIndex + 1) % slides.length;
            updateCarousel();
        }

        function currentSlide(index) {
            slideIndex = index;
            updateCarousel();
            resetTimer();
        }

        function resetTimer() {
            clearInterval(slideInterval);
            slideInterval = setInterval(nextSlide, 5000);
        }

        slideInterval = setInterval(nextSlide, 5000);
    </script>

    <div class="home-showcase">
    <section class="section home-featured" style="margin-bottom: 0;">
        <div class="section-head">
            <div>
                <h2>Featured Smiskis</h2>
            </div>
            <a href="index.php" class="link-arrow">View all products <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a>
        </div>

        <div class="product-grid">
            <?php foreach ($featuredProducts as $product): ?>
                <?php $productCardOptions = ['saved' => false]; ?>
                <?php include __DIR__ . '/includes/product-card.php'; ?>
            <?php endforeach; ?>
        </div>
    </section>
    <?php if (!empty($categories)): ?>
    <section class="section home-series" id="series">
        <div class="section-head">
            <div>
                <h2>Shop by series</h2>
            </div>
        </div>

        <div class="series-grid" id="homeSeriesGrid">
            <?php foreach ($categories as $index => $cat): ?>
                <a href="index.php?category=<?= htmlspecialchars($cat['id']) ?>" class="series-tile"<?= $index >= 6 ? ' hidden' : '' ?>>
                    <span class="series-orb">
                        <?php if (!empty($cat['sample_image'])): ?>
                            <img src="../<?= htmlspecialchars($cat['sample_image']) ?>" alt="" class="product-img" loading="lazy">
                        <?php else: ?>
                            <i class="fa-solid fa-box" aria-hidden="true"></i>
                        <?php endif; ?>
                    </span>
                    <span class="series-name"><?= htmlspecialchars($cat['name']) ?></span>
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
        <?php
            $bundleSeriesName = preg_replace('/\s+Bundle Series$/i', '', (string)$featuredBundle['name']);
            $bundlePrice = (float)$featuredBundle['price'];
            $bundleFigures = 6;
            $bundleAvailable = smisProductIsPurchasable($featuredBundle);
            $bundleTitle = (string)$featuredBundle['name'];
        ?>
        <section class="home-shelf" aria-labelledby="homeShelfTitle">
            <div class="home-shelf-copy">
                <p class="home-shelf-eyebrow">Complete collection</p>
                <h2 id="homeShelfTitle">Get the whole shelf</h2>
                <p class="home-shelf-meta">
                    <span><?= htmlspecialchars($bundleSeriesName) ?> Series</span>
                    <span class="home-shelf-count"><?= $bundleFigures ?> figures</span>
                    <strong>₱<?= number_format($bundlePrice, 2) ?></strong>
                </p>
                <button type="button" class="btn btn-primary home-shelf-button" aria-label="Add <?= htmlspecialchars($bundleTitle, ENT_QUOTES, 'UTF-8') ?> to cart" <?= !$bundleAvailable ? 'disabled aria-disabled="true"' : '' ?> onclick='addToCart(<?= (int)$featuredBundle['id'] ?>, <?= htmlspecialchars(json_encode($bundleTitle), ENT_QUOTES, 'UTF-8') ?>, this)'>
                    <i class="fa-solid fa-cart-plus" aria-hidden="true"></i> Add set to cart
                </button>
            </div>
            <div class="home-shelf-visual" aria-hidden="true">
                <?php if (!empty($featuredBundle['image'])): ?>
                    <img src="../<?= htmlspecialchars($featuredBundle['image']) ?>" alt="" loading="lazy">
                <?php else: ?>
                    <i class="fa-solid fa-layer-group"></i>
                <?php endif; ?>
                <span class="home-shelf-ledge"></span>
            </div>
        </section>
    <?php endif; ?>

    <section class="home-faq" aria-labelledby="homeFaqTitle">
        <h2 id="homeFaqTitle">Questions</h2>
        <div class="home-faq-list">
            <article class="home-faq-item">
                <h3>
                    <button type="button" class="home-faq-question" id="homeFaqQuestion1" aria-expanded="true" aria-controls="homeFaqAnswer1">
                        <span>Are the figures authentic?</span>
                        <span class="home-faq-icon" aria-hidden="true">−</span>
                    </button>
                </h3>
                <div class="home-faq-answer" id="homeFaqAnswer1" role="region" aria-labelledby="homeFaqQuestion1">
                    <p>Yes. We sell only genuine SMISKI figures, in their original packaging.</p>
                </div>
            </article>
            <article class="home-faq-item">
                <h3>
                    <button type="button" class="home-faq-question" id="homeFaqQuestion2" aria-expanded="false" aria-controls="homeFaqAnswer2">
                        <span>How long does shipping take?</span>
                        <span class="home-faq-icon" aria-hidden="true">+</span>
                    </button>
                </h3>
                <div class="home-faq-answer" id="homeFaqAnswer2" role="region" aria-labelledby="homeFaqQuestion2" hidden>
                    <p>Orders usually arrive in 2 to 5 business days within Metro Manila and 5 to 10 business days for provincial addresses.</p>
                </div>
            </article>
            <article class="home-faq-item">
                <h3>
                    <button type="button" class="home-faq-question" id="homeFaqQuestion3" aria-expanded="false" aria-controls="homeFaqAnswer3">
                        <span>Can I return an item?</span>
                        <span class="home-faq-icon" aria-hidden="true">+</span>
                    </button>
                </h3>
                <div class="home-faq-answer" id="homeFaqAnswer3" role="region" aria-labelledby="homeFaqQuestion3" hidden>
                    <p>Yes. If your item arrives damaged or incorrect, contact us within 7 days of delivery with a photo, and we'll replace or refund it.</p>
                </div>
            </article>
            <article class="home-faq-item">
                <h3>
                    <button type="button" class="home-faq-question" id="homeFaqQuestion4" aria-expanded="false" aria-controls="homeFaqAnswer4">
                        <span>How long do they glow?</span>
                        <span class="home-faq-icon" aria-hidden="true">+</span>
                    </button>
                </h3>
                <div class="home-faq-answer" id="homeFaqAnswer4" role="region" aria-labelledby="homeFaqQuestion4" hidden>
                    <p>Charge your figure under a bright light for a few minutes. The glow is strongest right after the lights go out and slowly fades over time.</p>
                </div>
            </article>
        </div>
    </section>
    </div>

<script>
const homeSeriesToggle = document.getElementById('homeSeriesToggle');
if (homeSeriesToggle) {
    homeSeriesToggle.addEventListener('click', () => {
        const expanded = homeSeriesToggle.getAttribute('aria-expanded') === 'true';
        document.querySelectorAll('#homeSeriesGrid .series-tile').forEach((tile, index) => {
            if (index >= 6) tile.hidden = expanded;
        });
        homeSeriesToggle.setAttribute('aria-expanded', String(!expanded));
        homeSeriesToggle.textContent = expanded ? 'View all <?= count($categories) ?> series' : 'Show fewer series';
    });
}

const homeFaqButtons = Array.from(document.querySelectorAll('.home-faq-question'));
homeFaqButtons.forEach(button => {
    button.addEventListener('click', () => {
        const shouldOpen = button.getAttribute('aria-expanded') !== 'true';
        homeFaqButtons.forEach(item => {
            const isOpen = item === button && shouldOpen;
            item.setAttribute('aria-expanded', String(isOpen));
            item.querySelector('.home-faq-icon').textContent = isOpen ? '−' : '+';
            document.getElementById(item.getAttribute('aria-controls')).hidden = !isOpen;
        });
    });
});
</script>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
