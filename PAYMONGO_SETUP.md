# PayMongo online payments: setup and deployment

Checkout offers **Cash on Delivery** and **Pay online** (GCash, Maya, card through PayMongo's hosted checkout).
"Pay online" only appears once PayMongo keys are configured.

How it works:

1. The customer chooses **Pay online**. The cart, address and totals are saved in `payment_checkouts` (this is **not** an order yet), and the customer is sent to PayMongo's secure page. Card details are entered there and never reach this server.
2. When PayMongo reports the payment as **paid**, the order is created with `payment_status = paid`, stock is taken, and the receipt email is sent. This check runs from the return page (`customer/payment_return.php`) and from the webhook (`webhooks/paymongo.php`), and the payment is always re-checked with PayMongo's API first. Both paths are safe to run together; only one order is ever created.
3. If the customer cancels, or the payment fails or never completes, the PayMongo session is expired, an error is shown at checkout, and **no order is saved**.

## 1. Local setup (XAMPP)

1. Create a PayMongo account at https://dashboard.paymongo.com (test mode works before business verification).
2. Run the database migration once on `ecommerce_activity_db` (phpMyAdmin > SQL, or the mysql CLI):
   `migrations/006_paymongo_payments.sql` (and `005_ph_address.sql` if not yet applied).
3. Copy `config/payment.local.example.php` to `config/payment.local.php` (already done locally) and fill in
   `secret_key` (`sk_test_...`) and `public_key` (`pk_test_...`) from **Developers > API Keys**.
   This file is git-ignored. Never commit keys, and never put the secret key in JavaScript.
4. Open checkout: **Pay online** now appears.

The webhook cannot reach `localhost`. Locally, orders are confirmed by the return page, which is enough for testing.

### Test payments (test mode, no real money)

| Scenario | How |
|---|---|
| Card success | `4343 4343 4343 4345`, any future expiry, any CVC |
| Card success with 3-D Secure | `4120 0000 0000 0007`, then choose **Authorize** |
| Card declined | `4111 1111 1111 1111` (generic decline), `5100 0000 0000 0198` (insufficient funds) |
| GCash / Maya | Choose the wallet, then **Authorize** (success) or **Fail** on PayMongo's test page |
| Cancel | Use the back / cancel link on PayMongo's page: checkout shows "Payment cancelled. No order was placed." |

## 2. Deploying to the live website

1. Use **PHP 8.0 or newer** on the host. `composer.json` pins Composer's platform to PHP 8.0.28, so the vendor packages run on 8.0 through 8.3+.
2. Upload the code, including `vendor/`. Do not upload your local `config/payment.local.php`; create one on the server instead.
3. Import `database.sql` for a fresh database, or run `migrations/005_ph_address.sql` and `migrations/006_paymongo_payments.sql` on an existing one.
4. The site must be on **HTTPS**, because PayMongo webhooks only go to HTTPS URLs.
5. On the server, create `config/payment.local.php` with:
   - `secret_key` / `public_key`: test keys first, live keys (`sk_live_`/`pk_live_`) only when going live
   - `app_url`: the public site URL, e.g. `https://your-domain.com` (no trailing slash)
   - `webhook_secret`: from the next step

   If the host supports environment variables, `PAYMONGO_SECRET_KEY`, `PAYMONGO_PUBLIC_KEY`, `PAYMONGO_WEBHOOK_SECRET` and `APP_URL` work instead.
6. Add the webhook in PayMongo: **Developers > Webhooks > Add endpoint**
   - URL: `https://your-domain.com/webhooks/paymongo.php` (add the subfolder if the site lives in one)
   - Event: `checkout_session.payment.paid`
   - Copy the secret (`whsk_...`) into `webhook_secret`.

   Test-mode and live-mode webhooks are separate, so add one in each mode.
7. Place a test-mode order on the live site: pay with a test card, check the order shows **Paid** in Admin > Orders, then try a cancel.
8. Going live: complete PayMongo's business verification, switch to the live keys and the live webhook secret, make one small real payment, and refund it from the PayMongo dashboard.

## Notes

- Online payments need a total of at least PHP 20.00.
- Refunds are done in the PayMongo dashboard. Update the order status in Admin > Orders afterwards.
- If a paid amount does not match the saved checkout, no order is created; the attempt is marked `needs_review` in `payment_checkouts` and logged in the audit log as `PAYMENT_REVIEW`.
- `payment_method_types` in `config/payment.local.php` must list only methods enabled on your PayMongo account.
