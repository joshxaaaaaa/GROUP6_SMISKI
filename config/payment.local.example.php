<?php
// Copy this file to config/payment.local.php and fill in your PayMongo keys.
// payment.local.php is ignored by git: never commit real keys.
// Keys: PayMongo Dashboard > Developers > API Keys. Use the test keys (pk_test_/sk_test_) until you go live.
// Hosts that use environment variables can set PAYMONGO_SECRET_KEY, PAYMONGO_PUBLIC_KEY,
// PAYMONGO_WEBHOOK_SECRET and APP_URL instead.
return [
    // Secret key, e.g. sk_test_xxxxxxxx. Server-side only.
    'secret_key' => '',

    // Public key, e.g. pk_test_xxxxxxxx (not required by the hosted checkout, kept for reference).
    'public_key' => '',

    // Webhook secret, e.g. whsk_xxxxxxxx, shown when you add the webhook
    // https://YOUR-DOMAIN/webhooks/paymongo.php with the event checkout_session.payment.paid.
    'webhook_secret' => '',

    // Public base URL of the site without a trailing slash, e.g. https://smiski.example.com
    // or http://localhost/GROUP6_SMISKI. Leave blank to detect it from the request.
    'app_url' => '',

    // Methods offered on the PayMongo checkout page. Only list methods enabled on your PayMongo account.
    // Allowed: card, gcash, paymaya, grab_pay, qrph, shopee_pay, billease, dob, dob_ubp, ...
    'payment_method_types' => ['card', 'gcash', 'paymaya'],
];
