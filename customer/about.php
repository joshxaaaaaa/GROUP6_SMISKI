<?php
require_once __DIR__ . '/../config/db.php';
$aboutHeroLogo = '../assets/ecommerce-logo.png';

$teamDir = __DIR__ . '/../assets/team/';
$teamMembers = [];
foreach ([
    ['Anajoy Abila', 'Project Manager', 'Anajoy_Abila'],
    ['Kisha Mae Opiña', 'UI/UX / Frontend Developer', 'Kisha_Mae_Opiña'],
    ['Joshua Abalo', 'Backend Developer', 'Abalo_Joshua'],
    ['Jhayciel Santiago', 'Full-Stack Developer / UI/UX', 'Jhayciel_Santiago'],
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
        <div class="about-hero-figure">
            <img src="<?= htmlspecialchars($aboutHeroLogo) ?>" alt="Project Smiski logo">
        </div>
        <div class="about-hero-copy">
            <span class="about-eyebrow">Our story</span>
            <h1>About Project Smiski</h1>
            <p>Little glow-in-the-dark friends for your everyday spaces.</p>
        </div>
    </section>

    <section class="about-story about-section" aria-labelledby="aboutStoryTitle">
        <div class="about-story-copy">
            <h2 id="aboutStoryTitle">Finding joy in the little corners</h2>
            <p>Project Smiski began as a personal fascination with companion figures, the kind that peek out from bookshelves, desk corners and potted plants.</p>
            <p>Our mission is to share that joy with fellow collectors through authentic figures that turn ordinary spaces into magical hiding spots.</p>
        </div>
        <picture class="about-story-art">
            <img class="about-story-light" src="../assets/about/story-light.png" alt="Three glowing Smiski figures playing around a stack of books, a potted plant and a glass bookend" loading="lazy">
            <img class="about-story-dark" src="../assets/about/story-dark.png" alt="Three glowing Smiski figures playing around a stack of books, a potted plant and a glass bookend" loading="lazy">
        </picture>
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
        <picture class="about-contact-figure" aria-hidden="true">
            <img class="about-contact-light" src="../assets/about/contact-light.jpeg" alt="" loading="lazy">
            <img class="about-contact-dark" src="../assets/about/contact-dark.jpeg" alt="" loading="lazy">
        </picture>
        <div class="about-contact-copy">
            <h2 id="aboutContactTitle">Have a question?</h2>
            <p>Ask us about a series, an order or a figure you're looking for.</p>
        </div>
        <button type="button" class="btn btn-primary about-contact-button" onclick="openContactPane()"><span>Contact Us</span></button>
    </section>
</div>

<script src="../assets/js/about-page.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/about-page.js') ?>"></script>
<?php include __DIR__ . '/includes/footer.php'; ?>
