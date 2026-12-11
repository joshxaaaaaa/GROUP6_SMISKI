<?php
define('POLICY_DOCUMENT_PAGE', true);
require_once __DIR__ . '/../config/db.php';
$pageTitle = 'Terms of Service - Project Smiski';
$policyVersions = require __DIR__ . '/../config/policy_versions.php';
?>
<?php
$pageShell = 'policy';
include __DIR__ . '/includes/header.php';
?>
    <script>
        (function () { try { if (localStorage.getItem('smiski-theme') === 'glow') { document.documentElement.setAttribute('data-theme', 'glow'); } } catch (e) {} })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/smiski.css">
    <link rel="stylesheet" href="../assets/css/aqua-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-pages.css') ?>">
    <link rel="stylesheet" href="../assets/css/form-feedback.css">
    <link rel="stylesheet" href="../assets/css/aqua-motion.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/aqua-motion.css') ?>">
</head>
<body>
<header class="policy-header">
    <div class="policy-header-inner">
        <a href="home.php" class="brand" aria-label="Project Smiski home">
            <img src="../assets/ecommerce-logo.png" alt="">
            <span class="brand-word">Project Smiski</span>
        </a>
        <button type="button" class="btn btn-primary btn-sm" onclick="openContactPane()">Contact Us</button>
    </div>
</header>

<main class="policy-page">
    <h1>Terms of Service</h1>
    <p class="policy-updated">Version <?= htmlspecialchars($policyVersions['terms']['version'], ENT_QUOTES, 'UTF-8') ?> · Effective <?= htmlspecialchars(date('F j, Y', strtotime($policyVersions['terms']['effective_date'])), ENT_QUOTES, 'UTF-8') ?></p>
    <p>These Terms of Service apply when you visit or use the Project Smiski online store, create an account, or place an order. By using the site, you agree to these terms. If you do not agree, please do not create an account or place an order.</p>

    <h2>1. Accounts</h2>
    <p>Provide accurate account, contact, and delivery information and keep your password confidential. You are responsible for activity performed through your account. Email verification is required to activate customer accounts. Contact us promptly if you believe your account has been used without your permission.</p>

    <h2>2. Products, prices, and availability</h2>
    <p>Product descriptions, images, prices, and stock are provided to help you choose items. We make reasonable efforts to keep them current, but availability and displayed details may change. An item in your cart is not reserved. If a listing or price is incorrect, we may contact you to correct it or cancel the affected order before fulfillment. The SMIS chat assistant is an automated AI tool that helps you find products and store information. Its answers are for guidance only and can be wrong; the product pages, checkout, and your order records are what apply. SMIS cannot place, change, or cancel orders, apply discounts, or make commitments on the store's behalf.</p>

    <h2>3. Orders and payment</h2>
    <p>Submitting checkout details is an offer to purchase. We will use the contact and delivery details you provide to process the order and communicate about it. Orders may be reviewed or declined when information is incomplete, an item is unavailable, or a payment or fulfillment issue prevents completion. Available payment choices are shown during checkout; online payment options may require a payment receipt upload. Keep your order details and follow any payment instructions shown at checkout.</p>

    <h2>4. Delivery and order updates</h2>
    <p>Delivery is arranged using the address and phone number supplied at checkout. Delivery timing can vary because of location, carrier, weather, or other circumstances outside the store's control. Keep your contact details reachable and use the order-tracking area of your account for status updates. Contact us if your order appears delayed, incomplete, or damaged.</p>

    <h2>5. Cancellations, returns, and refunds</h2>
    <p>Customers may cancel an order using the Cancel Order button in Track Orders while its status is Placed. The option is unavailable after the order enters Processing, Shipped, Delivered, or Cancelled status. Contact us as soon as possible about changing an order or requesting cancellation after it has progressed. The store does not currently provide an automated returns or refunds workflow. Contact us with your order number and details of an incorrect, missing, damaged, or otherwise disputed item; the team will review the request under the circumstances and applicable consumer-protection requirements. Nothing in these terms removes rights that cannot be excluded by law.</p>

    <h2>6. Customer responsibilities and acceptable use</h2>
    <p>Keep your account information accurate, protect your sign-in details, and use the store only for lawful purposes. Do not misuse the site, interfere with its operation, attempt unauthorized access, submit false information, abuse checkout, messaging, or chat features (including trying to make SMIS reveal other people's information or act outside its purpose), or use another person's account.</p>

    <h2>7. Intellectual property</h2>
    <p>Project Smiski site text, layout, and original graphics are for use with this store and may not be copied or used commercially without permission, except where applicable law allows. Product names, logos, and other third-party materials remain with their respective rights holders.</p>

    <h2>8. Account suspension and termination</h2>
    <p>Project Smiski may restrict or deactivate an account when information is materially inaccurate, the account is misused, or action is needed to protect the store or its users. You may contact us to request account deactivation. Order, payment, and other records may be retained where needed to handle transactions, disputes, security, or legal obligations.</p>

    <h2>9. Service availability, liability, and law</h2>
    <p>We work to keep the store information current, but products and site features may change and access may be interrupted. To the extent permitted by law, Project Smiski is not responsible for indirect losses caused by temporary site interruptions or events beyond reasonable control. These terms are governed by applicable laws of the Philippines, including applicable consumer-protection requirements. Nothing here limits rights or remedies that cannot legally be excluded.</p>

    <h2>10. Changes and contact</h2>
    <p>We may update these terms as the store or its practices change. The current version and effective date appear above. Please review the page when notified of an update.</p>
    <p>Questions about these terms or an order? Use the Contact Us button on this page to send the Project Smiski team a message.</p>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
