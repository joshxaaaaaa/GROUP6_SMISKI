<?php
require_once __DIR__ . '/../config/db.php';
$db = getDB();
$figureStmt = $db->query("SELECT p.name, p.image
                          FROM products p
                          WHERE p.status = 'active'
                            AND p.image IS NOT NULL
                            AND p.image <> ''
                            AND p.name NOT LIKE '%Bundle Series'
                          ORDER BY p.id ASC
                          LIMIT 3");
$aboutFigures = $figureStmt->fetchAll(PDO::FETCH_ASSOC);

$seriesFigureStmt = $db->query("SELECT p.name, p.image, p.category_id
                                FROM products p
                                WHERE p.status = 'active'
                                  AND p.image IS NOT NULL
                                  AND p.image <> ''
                                  AND p.category_id IS NOT NULL
                                  AND p.name NOT LIKE '%Bundle Series'
                                ORDER BY p.category_id ASC, p.id ASC");
$storyFigures = [];
foreach ($seriesFigureStmt->fetchAll(PDO::FETCH_ASSOC) as $seriesFigure) {
    if (!isset($storyFigures[$seriesFigure['category_id']])) {
        $storyFigures[$seriesFigure['category_id']] = $seriesFigure;
    }
    if (count($storyFigures) === 3) {
        break;
    }
}
$storyFigures = array_values($storyFigures);

$teamDir = __DIR__ . '/../assets/team/';
$teamMembers = [];
foreach ([
    ['Anajoy Abila', 'Project Manager', 'Anajoy_Abila'],
    ['Kisha Mae Opiña', 'UI/UX Developer / Frontend Developer', 'Kisha_Mae_Opiña'],
    ['Joshua Abalo', 'Backend Developer', 'Abalo_Joshua'],
    ['Jhayciel Santiago', 'Backend Developer', 'Jhayciel_Santiago'],
    ['Arvelyn Jawili', 'QA Tester', 'Arvelyn_Jawili'],
    ['Rhaine Cyrel Valera', 'Documentation', 'Rhaine_Cyrel_Valera'],
] as [$memberName, $memberRole, $fileBase]) {
    $photo = null;
    foreach (['jpg', 'jpeg', 'webp', 'png', 'gif', 'JPG', 'JPEG', 'WEBP', 'PNG', 'GIF'] as $ext) {
        if (is_file($teamDir . $fileBase . '.' . $ext)) {
            $photo = '../assets/team/' . rawurlencode($fileBase . '.' . $ext);
            break;
        }
    }
    $teamMembers[] = ['name' => $memberName, 'role' => $memberRole, 'photo' => $photo];
}

$pageTitle = $pageTitle ?? 'Project Smiski';
include __DIR__ . '/includes/header.php';
?>
<div class="container about-page">

    <section class="about-hero">
        <img class="about-hero-logo" src="../assets/ecommerce-logo.png" alt="Project Smiski logo">
        <h1>About Project Smiski</h1>
        <p>Little glow-in-the-dark friends for your everyday spaces.</p>
    </section>

    <section class="about-story about-section" aria-labelledby="aboutStoryTitle">
        <div class="about-story-copy">
            <h2 id="aboutStoryTitle">Finding joy in the little corners</h2>
            <p>Project Smiski began as a personal fascination with companion figures, the kind that peek out from bookshelves, desk corners and potted plants.</p>
            <p>Our mission is to share that joy with fellow collectors through authentic figures that turn ordinary spaces into magical hiding spots.</p>
        </div>
        <div class="about-story-shelf" aria-hidden="true">
            <div class="about-story-glow"></div>
            <div class="about-story-figures">
                <?php foreach ($storyFigures as $figure): ?>
                    <img src="../<?= htmlspecialchars($figure['image']) ?>" alt="" loading="lazy">
                <?php endforeach; ?>
                <?php if (empty($storyFigures)): ?>
                    <i class="fa-solid fa-ghost"></i>
                <?php endif; ?>
            </div>
            <span class="about-story-ledge"></span>
        </div>
    </section>

    <section class="about-section" aria-labelledby="aboutBenefitsTitle">
        <h2 class="about-section-title" id="aboutBenefitsTitle">Why collect with us?</h2>
        <div class="about-benefit-grid">
            <article class="about-benefit-card">
                <span class="about-benefit-icon" aria-hidden="true"><i class="fa-solid fa-shield-halved"></i></span>
                <h3>100% authentic</h3>
                <p>Original figures, delivered to your door.</p>
            </article>
            <article class="about-benefit-card">
                <span class="about-benefit-icon" aria-hidden="true"><i class="fa-solid fa-table-cells-large"></i></span>
                <h3>Direct collection</h3>
                <p>Choose the figures you want. No blind boxes.</p>
            </article>
            <article class="about-benefit-card">
                <span class="about-benefit-icon" aria-hidden="true"><i class="fa-solid fa-box-open"></i></span>
                <h3>Safe packaging</h3>
                <p>Protective layers guard against dents and damage.</p>
            </article>
            <article class="about-benefit-card">
                <span class="about-benefit-icon" aria-hidden="true"><i class="fa-solid fa-comments"></i></span>
                <h3>Friendly support</h3>
                <p>Quick help with series questions and updates.</p>
            </article>
        </div>
    </section>

    <section class="about-section about-team" aria-labelledby="aboutTeamTitle">
        <h2 class="about-section-title" id="aboutTeamTitle">Meet our team</h2>
        <div class="team-grid">
            <?php foreach ($teamMembers as $member): ?>
                <article class="team-card">
                    <div class="team-photo">
                        <?php if ($member['photo']): ?>
                            <img src="<?= htmlspecialchars($member['photo']) ?>" alt="<?= htmlspecialchars($member['name']) ?>" loading="lazy">
                        <?php else: ?>
                            <i class="fa-solid fa-user"></i>
                        <?php endif; ?>
                    </div>
                    <h3><?= htmlspecialchars($member['name']) ?></h3>
                    <p class="faint"><?= htmlspecialchars($member['role']) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="about-contact" aria-labelledby="aboutContactTitle">
        <div class="about-contact-figure" aria-hidden="true">
            <?php if (!empty($aboutFigures[1]['image'])): ?>
                <img src="../<?= htmlspecialchars($aboutFigures[1]['image']) ?>" alt="" loading="lazy">
            <?php else: ?>
                <i class="fa-solid fa-ghost"></i>
            <?php endif; ?>
        </div>
        <div class="about-contact-copy">
            <h2 id="aboutContactTitle">Have a question?</h2>
            <p>Ask us about a series, an order or a figure you're looking for.</p>
        </div>
        <button type="button" class="btn btn-primary about-contact-button" onclick="openContactPane()">Contact Us</button>
    </section>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
