<?php
require_once __DIR__ . '/../config/db.php';
$db = getDB();

// Kunin ang mga random na produkto para sa featured list
$stmt = $db->query("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.status = 'active' ORDER BY RAND() LIMIT 8");
$featuredProducts = $stmt->fetchAll();

// Kunin ang mga active categories at isabay ang pagkuha ng isang product image mula sa category na yon para sa Explore by Series
$catStmt = $db->query("
    SELECT c.*, 
           (SELECT p.image FROM products p WHERE p.category_id = c.id AND p.status = 'active' AND p.image != '' LIMIT 1) AS sample_image
    FROM categories c 
    WHERE c.status = 'active' 
    ORDER BY LOWER(c.name) ASC
");
$categories = $catStmt->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<?php
    // Presentation helpers (no queries): hero figure images come from the featured products already loaded above
    $heroImgs = [];
    foreach ($featuredProducts as $fp) {
        if (!empty($fp['image'])) { $heroImgs[] = ['image' => $fp['image'], 'name' => $fp['name']]; }
    }
    $heroImg = function ($i) use ($heroImgs) {
        return $heroImgs ? $heroImgs[$i % count($heroImgs)] : null;
    };
?>
<div class="container">

    <!-- HERO CAROUSEL -->
    <section class="hero" aria-roledescription="carousel" aria-label="Featured collections">
        <div class="carousel-track" id="carouselTrack">

            <!-- Slide 1 -->
            <div class="carousel-slide">
                <div class="hero-copy">
                    <span class="hero-kicker"><i class="fa-solid fa-star"></i> Featured collection</span>
                    <h1>Little glow-in-the-dark friends for every corner</h1>
                    <p>Cute, quirky, mysterious figures that soak up daylight and glow green once the lights go out. Now available as complete series sets, no duplicates.</p>
                    <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-store"></i> Shop all products</a>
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

            <!-- Slide 2 -->
            <div class="carousel-slide">
                <div class="hero-copy">
                    <span class="hero-kicker"><i class="fa-solid fa-box-open"></i> No blind box gambles</span>
                    <h1>Complete series bundles</h1>
                    <p>Buy whole series sets directly and fill your shelf without getting repeats.</p>
                    <a href="index.php?category=<?= htmlspecialchars($categories[0]['id'] ?? 1) ?>" class="btn btn-primary btn-lg"><i class="fa-solid fa-layer-group"></i> Browse sets</a>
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

            <!-- Slide 3 -->
            <div class="carousel-slide">
                <div class="hero-copy">
                    <span class="hero-kicker"><i class="fa-solid fa-lightbulb"></i> Glow-in-the-dark</span>
                    <h1>Luminous room companions</h1>
                    <p>They absorb light during the day and give off a soft, comforting green glow when you turn the lights off. Try the Lights off switch up top.</p>
                    <a href="index.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-lightbulb"></i> Explore the catalog</a>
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

        <!-- Carousel Navigation Dots -->
        <div class="carousel-dots" id="carouselDots">
            <span class="dot active" onclick="currentSlide(0)"></span>
            <span class="dot" onclick="currentSlide(1)"></span>
            <span class="dot" onclick="currentSlide(2)"></span>
        </div>
    </section>

    <!-- SCRIPT PARA SA CAROUSEL AUTO-SLIDE -->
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

    <!-- WHY COLLECT SMISKIS -->
    <section class="section">
        <div class="perk-grid">
            <div class="card perk">
                <div class="perk-icon"><i class="fa-solid fa-lightbulb"></i></div>
                <div>
                    <h4>Glow-in-the-dark</h4>
                    <p>They absorb light and give off a soft, mysterious green glow in your dark room.</p>
                </div>
            </div>
            <div class="card perk">
                <div class="perk-icon"><i class="fa-solid fa-box-archive"></i></div>
                <div>
                    <h4>Complete sets available</h4>
                    <p>Buy whole series bundles directly. No blind box gambling and zero duplicates.</p>
                </div>
            </div>
            <div class="card perk">
                <div class="perk-icon"><i class="fa-solid fa-face-smile"></i></div>
                <div>
                    <h4>Cute and quirky</h4>
                    <p>Designed to hide in corners, shelves, and small spaces to keep you company.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- EXPLORE BY SERIES -->
    <?php if (!empty($categories)): ?>
    <section class="section">
        <div class="section-head">
            <div>
                <h2>Shop by series</h2>
                <p>Pick a series and buy the complete set directly.</p>
            </div>
            <a href="index.php" class="link-arrow">View all products &rarr;</a>
        </div>

        <div class="series-grid">
            <?php foreach ($categories as $cat): ?>
                <a href="index.php?category=<?= htmlspecialchars($cat['id']) ?>" class="series-tile">
                    <div class="pedestal">
                        <?php if (!empty($cat['sample_image'])): ?>
                            <img src="../<?= htmlspecialchars($cat['sample_image']) ?>" alt="<?= htmlspecialchars($cat['name']) ?>" class="product-img">
                        <?php else: ?>
                            <i class="fa-solid fa-box ph-icon"></i>
                        <?php endif; ?>
                    </div>
                    <div>
                        <b><?= htmlspecialchars($cat['name']) ?></b><br>
                        <small>Complete set available</small>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- FEATURED PRODUCTS -->
    <section class="section" style="margin-bottom: 0;">
        <div class="section-head">
            <div>
                <h2>Featured Smiskis</h2>
                <p>Handpicked glow-in-the-dark figures for your collection.</p>
            </div>
            <a href="index.php" class="link-arrow">View all products &rarr;</a>
        </div>

        <div class="product-grid">
            <?php foreach ($featuredProducts as $product): ?>
                <?php
                    $isBundle = (
                        isset($product['category_name']) && (
                            stripos($product['category_name'], 'Bundle') !== false ||
                            stripos($product['category_name'], 'Set') !== false
                        )
                    ) || (
                        isset($product['name']) && (
                            stripos($product['name'], 'Bundle') !== false ||
                            stripos($product['name'], 'Set') !== false
                        )
                    );

                    // Presentation-only stock label
                    $stockQty = (int)($product['stock_quantity'] ?? 0);
                    if ($stockQty <= 0)      { $stockClass = 'out'; $stockLabel = 'Sold out'; }
                    elseif ($stockQty <= 5)  { $stockClass = 'low'; $stockLabel = 'Low stock'; }
                    else                     { $stockClass = 'in';  $stockLabel = 'In stock'; }
                ?>
                <article class="product-card <?= $stockQty <= 0 ? 'is-soldout' : '' ?>">
                    <a href="product.php?id=<?= htmlspecialchars($product['id']) ?>" class="pedestal" aria-label="<?= htmlspecialchars($product['name']) ?>">
                        <?php if (!empty($product['image'])): ?>
                            <img src="../<?= htmlspecialchars($product['image']) ?>" alt="<?= htmlspecialchars($product['name']) ?>" class="product-img">
                        <?php else: ?>
                            <i class="fa-solid fa-box-open ph-icon"></i>
                        <?php endif; ?>
                    </a>

                    <div class="pc-body">
                        <div class="pc-top">
                            <span class="tag"><?= htmlspecialchars($product['category_name'] ?? 'General') ?></span>
                            <span class="badge-stock <?= $stockClass ?>"><?= $stockLabel ?></span>
                        </div>

                        <h4><a href="product.php?id=<?= htmlspecialchars($product['id']) ?>"><?= htmlspecialchars($product['name']) ?></a></h4>

                        <div class="pc-bottom">
                            <div class="pc-price-row">
                                <span class="price">₱<?= number_format($product['price'], 2) ?></span>
                                <?php if ($isBundle): ?><span class="faint" style="font-size:.78rem;font-weight:600;"><i class="fa-solid fa-layer-group"></i> Bundle</span><?php endif; ?>
                            </div>
                            <a href="product.php?id=<?= htmlspecialchars($product['id']) ?>" class="btn btn-secondary btn-block">View details</a>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
