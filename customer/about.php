<?php
require_once __DIR__ . '/../config/db.php';
$db = getDB();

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

require_once __DIR__ . '/includes/header.php';
?>
<div class="container narrow">

    <section class="about-hero">
        <img src="../assets/ecommerce-logo.png" alt="Project Smiski logo">
        <h1>About Project Smiski</h1>
        <p>Bringing the quiet charm of curious little figures into your everyday spaces, one glow-in-the-dark surprise at a time.</p>
    </section>

    <section class="section">
        <div class="card split" style="padding: clamp(1.5rem, 4vw, 2.5rem);">
            <div class="prose">
                <h2 style="font-size: 1.7rem; margin-bottom: 1rem;">Finding joy in the little corners</h2>
                <p>Project Smiski began as a personal fascination with the whimsical world of companion figures. Founded out of a deep love for things that peek out from bookshelves, desk corners, and potted plants, our store was created to be a safe haven for fellow collectors.</p>
                <p><strong>The Smiski philosophy:</strong> even in the quietest or darkest corners of life, there's always a little light and joy to be found. These phosphorescent creatures bring a subtle sense of comfort and magic to busy, modern spaces.</p>
            </div>
            <div class="pedestal" style="aspect-ratio: 1/1; border-radius: var(--r-lg); border: 1px solid var(--line); flex-direction: column; text-align:center; padding: 2rem;">
                <i class="fa-solid fa-store" style="font-size: 3.2rem; color: var(--glow-deep); margin-bottom: 1rem; position:relative; z-index:1;"></i>
                <h3 style="font-size: 1.2rem; position:relative; z-index:1;">The Smiski Sanctuary</h3>
                <p class="muted" style="font-size: .9rem; position:relative; z-index:1; margin-top:.4rem;">Curated with care for collectors who appreciate the quiet, quirky moments of everyday life.</p>
            </div>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2>Why collect with us?</h2></div>
        <div class="perk-grid">
            <div class="card perk"><div class="perk-icon"><i class="fa-solid fa-shield-halved"></i></div><div><h4>100% authentic</h4><p>Guaranteed original, top-quality figures delivered to your doorstep.</p></div></div>
            <div class="card perk"><div class="perk-icon"><i class="fa-solid fa-layer-group"></i></div><div><h4>Direct collection</h4><p>Complete and select your desired figures without relying entirely on blind box luck.</p></div></div>
            <div class="card perk"><div class="perk-icon"><i class="fa-solid fa-box-open"></i></div><div><h4>Collector-safe packaging</h4><p>Packed with protective layers to guard boxes and figures against dents or damage.</p></div></div>
            <div class="card perk"><div class="perk-icon"><i class="fa-solid fa-comments"></i></div><div><h4>Collector friendly</h4><p>Approachable support ready to help with series questions and updates.</p></div></div>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2>Mission and core values</h2></div>
        <div class="perk-grid">
            <div class="card perk"><div class="perk-icon"><i class="fa-solid fa-bullseye"></i></div><div><h4>Our mission</h4><p>To spread joy and spark imagination by providing accessible, authentic collectible figures that turn ordinary spaces into magical hiding spots.</p></div></div>
            <div class="card perk"><div class="perk-icon"><i class="fa-solid fa-heart"></i></div><div><h4>Customer first</h4><p>We treat every order with care, with secure packaging and a delightful buying experience for fellow collectors.</p></div></div>
            <div class="card perk"><div class="perk-icon"><i class="fa-solid fa-shield-halved"></i></div><div><h4>Transparency and trust</h4><p>Guaranteed authentic figures and honest service. No hidden gimmicks, just collecting passion you can rely on.</p></div></div>
            <div class="card perk"><div class="perk-icon"><i class="fa-solid fa-bolt"></i></div><div><h4>Continuous innovation</h4><p>Constantly improving our platform, expanding our catalog, and connecting with a growing community of enthusiasts.</p></div></div>
        </div>
    </section>

    <section class="section" style="margin-bottom:0;">
        <div class="section-head"><h2>Meet our team</h2></div>
        <div class="team-grid">
            <?php foreach ($teamMembers as $member): ?>
                <article class="card team-card">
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
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
