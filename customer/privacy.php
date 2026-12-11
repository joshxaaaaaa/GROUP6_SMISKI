<?php
define('POLICY_DOCUMENT_PAGE', true);
require_once __DIR__ . '/../config/db.php';
$pageTitle = 'Privacy Policy - Project Smiski';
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
    <h1>Privacy Policy</h1>
    <p class="policy-updated">Version <?= htmlspecialchars($policyVersions['privacy']['version'], ENT_QUOTES, 'UTF-8') ?> · Effective <?= htmlspecialchars(date('F j, Y', strtotime($policyVersions['privacy']['effective_date'])), ENT_QUOTES, 'UTF-8') ?></p>
    <p>This policy explains how Project Smiski handles information when you browse the store, register, place an order, or contact the team. It is intended to describe the system's current data practices and should be read with applicable Philippine law, including the Data Privacy Act of 2012 (Republic Act No. 10173).</p>

    <h2>1. Information we collect</h2>
    <ul>
        <li><strong>Account details:</strong> name, email address, password (stored as a secure hash), phone number, delivery address, email-verification status, and the time and versions of the policies you accepted.</li>
        <li><strong>Orders and checkout:</strong> items and quantities, recipient and delivery details, payment method and status, order totals, and payment receipt images uploaded for supported e-wallet payments. For card checkout, the application receives card fields to validate the submitted order; it does not save the card number or security code in the order record, which stores only the payment method and final four digits.</li>
        <li><strong>Messages and reviews:</strong> the details and message content you send through Contact Us, and product reviews you submit.</li>
        <li><strong>SMIS chat assistant:</strong> the messages you type to SMIS and its replies, when they were sent, the IP address used to limit how many messages can be sent, your account if you are signed in, and which store lookups SMIS made to answer.</li>
        <li><strong>Technical and preference data:</strong> session information needed to operate sign-in and cart features, IP addresses recorded in administrator activity logs, hashed IP addresses used for OTP request limits, and your theme preference stored in your browser's local storage.</li>
    </ul>

    <h2>2. How we use information</h2>
    <p>We use this information to create and protect accounts, verify email addresses, send password-reset codes, process and deliver orders, manage carts and saved products, answer questions through the SMIS chat assistant, respond to inquiries, administer reviews, prevent misuse, and maintain the store. We do not use your password in readable form.</p>

    <h2>3. Email codes and communications</h2>
    <p>We send one-time codes to verify a new account or confirm a password-reset request. Codes are time-limited and are not a substitute for your password. We also use your email or phone number for important account, order, and support messages.</p>

    <h2>4. Sharing and service providers</h2>
    <p>We do not sell personal information. Authorized Project Smiski administrators can access customer, order, support, and activity records to operate the store. Email addresses are sent through the configured email service to deliver verification, password-reset, and order messages. The current checkout has no integrated payment gateway: card details submitted through the card option are handled by the application for order submission, but the order stores only a payment-method label with the final four digits, not the full number or security code. E-wallet payments use an uploaded receipt for administrator review. The SMIS chat assistant uses Google's Gemini API, provided by Google LLC. When you chat with SMIS, your message, earlier messages from the same chat, and the store information SMIS looks up to answer are sent to Google to produce the reply. That store information can include product details and, if you are signed in and ask about your orders, your own order numbers, items, totals, statuses, and delivery city and province. Your email address, phone number, password, and street address are not sent. Google processes this content under its own terms and privacy policy, may keep it for a limited time to detect abuse, and, depending on the Gemini service tier the store uses, may use it to improve its services. Please do not type passwords, codes, card numbers, or other sensitive personal information into the chat. The application has no integrated courier service; where a delivery provider is arranged for an order, relevant recipient and delivery information may be shared to complete that delivery. We may also disclose information when required by law or to protect the store, customers, or others.</p>

    <h2>5. Storage, security, and retention</h2>
    <p>Account, order, review, contact, and activity records are stored in the store's database. Uploaded payment receipts are stored as files and referenced by the related order. Passwords and one-time verification codes are stored as hashes; the application does not store full card numbers or card security codes in order records. The system does not currently apply an automatic retention period to these records. They may remain until removed through authorized administration, subject to order, dispute, security, and legal needs. SMIS chat conversations are the exception: they are deleted automatically once they have had no activity for the period set by the store (90 days by default), and administrators can review or delete them sooner. If you choose "Talk to a person" in the chat, a copy of the recent conversation is saved as a Contact Us message and handled like other messages. No online system can guarantee absolute security.</p>

    <h2>6. Your privacy rights and requests</h2>
    <p>You can review or update account details through your profile. Under applicable law, including the Data Privacy Act of 2012 and its rules, you may have rights to access or correct personal information and to object to or request blocking, erasure, or other action where applicable. To exercise a right or ask a privacy question, contact us through the Contact Us form and identify the account involved. We may need to verify the request, and some records may need to be retained or processed where the law permits or requires it. You can change or clear the theme preference in your browser's local storage.</p>

    <h2>7. Cookies, sessions, and external resources</h2>
    <p>The store uses a session cookie to support sign-in, cart, and security features. The application configures that cookie as HttpOnly and SameSite=Lax, and sets Secure when the site is accessed over HTTPS. The theme toggle uses local storage for your day or Glow Mode preference, and the SMIS chat uses session storage to remember whether its window is open while you browse. Some pages load fonts or icons from external content-delivery services; those providers may receive basic connection information when your browser requests those resources.</p>

    <h2>8. Children and policy updates</h2>
    <p>The store is intended for people able to make purchases and manage an account under applicable law. If you believe a child has provided personal information without appropriate permission, contact us. We may update this policy as the store changes; the current version and effective date appear above.</p>

    <h2>9. Contact</h2>
    <p>For privacy questions or requests, use the Contact Us button on this page. Please do not include passwords or one-time verification codes in your message.</p>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
