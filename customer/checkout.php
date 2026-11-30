<?php
require_once __DIR__ . '/../config/db.php';

if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()) {
    header("Location: index.php");
    exit;
}

if (function_exists('isCustomerLoggedIn') && !isCustomerLoggedIn()) {
    $_SESSION['redirect_after_login'] = 'checkout.php';
    $_SESSION['login_prompt'] = 'Please log in or sign up to complete your order checkout.';
    header("Location: login.php");
    exit;
}

// Load the customer's saved cart so checkout matches what the cart shows
syncCustomerCart();

if (empty($_SESSION['cart'])) {
    header("Location: cart.php");
    exit;
}

$db = getDB();

try {
    $db->exec("ALTER TABLE orders ADD COLUMN payment_receipt VARCHAR(255) NULL AFTER payment_method");
    $db->exec("ALTER TABLE orders ADD COLUMN payment_status VARCHAR(50) DEFAULT 'unpaid' AFTER payment_receipt");
} catch (Exception $e) {
    // Ignore if columns already exist
}

$shippingCost = 50.00;
$taxRate = 12.0; 
$loyaltyDiscountRate = 5.0;   // Loyal Customer Discount (% off product subtotal)
$loyaltyMinPurchases = 5;     // Completed (delivered) purchases needed to qualify

$settingsStmt = $db->query("SELECT setting_key, setting_value FROM system_settings");
while ($row = $settingsStmt->fetch()) {
    if ($row['setting_key'] === 'shipping_cost') $shippingCost = floatval($row['setting_value']);
    if ($row['setting_key'] === 'tax_rate') $taxRate = floatval($row['setting_value']);
    if ($row['setting_key'] === 'loyalty_discount_rate') $loyaltyDiscountRate = floatval($row['setting_value']);
    if ($row['setting_key'] === 'loyalty_min_purchases') $loyaltyMinPurchases = max(1, intval($row['setting_value']));
}

/**
 * Loyalty status from the customer's purchase history.
 * Only successfully completed purchases (orders marked Delivered) count,
 * so the status is re-assessed whenever an order is delivered.
 */
function getLoyaltyStatus(PDO $db, $customerId, $minPurchases) {
    $stmt = $db->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND status = 'delivered'");
    $stmt->execute([$customerId]);
    $completed = (int)$stmt->fetchColumn();
    return [
        'completed' => $completed,
        'required'  => $minPurchases,
        'remaining' => max(0, $minPurchases - $completed),
        'eligible'  => $completed >= $minPurchases,
    ];
}

$loyalty = getLoyaltyStatus($db, (int)($_SESSION['user_id'] ?? 0), $loyaltyMinPurchases);
$loyaltyRateLabel = rtrim(rtrim(number_format($loyaltyDiscountRate, 2, '.', ''), '0'), '.') . '%';

// Applied automatically for eligible customers; they can choose "Remove Discount".
// Removing it only affects this order — loyalty status is based on purchase history.
$applyLoyaltyDiscount = $loyalty['eligible']
    && (($_SERVER['REQUEST_METHOD'] === 'POST') ? (($_POST['apply_loyalty_discount'] ?? '1') === '1') : true);

$productIds = array_keys($_SESSION['cart']);
$inClause = implode(',', array_fill(0, count($productIds), '?'));
$stmt = $db->prepare("SELECT * FROM products WHERE id IN ($inClause)");
$stmt->execute($productIds);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

$cartItems = [];
$subtotal = 0;

foreach ($products as $p) {
    $qty = $_SESSION['cart'][$p['id']];
    $itemSubtotal = $p['price'] * $qty;
    $subtotal += $itemSubtotal;

    $cartItems[] = [
        'id' => $p['id'],
        'name' => $p['name'],
        'price' => $p['price'],
        'quantity' => $qty,
        'subtotal' => $itemSubtotal
    ];
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customerName = sanitize($_POST['customer_name'] ?? ($_SESSION['user_name'] ?? ''));
    $phone = sanitize($_POST['phone'] ?? ($_SESSION['user_phone'] ?? ''));
    $address = sanitize($_POST['delivery_address'] ?? ($_SESSION['user_address'] ?? ''));
    $paymentMethod = sanitize($_POST['payment_method'] ?? 'COD');

    $paymentReceipt = null;
    $paymentStatus = 'unpaid';

    $isGcash = (strpos(strtolower($paymentMethod), 'gcash') !== false || strpos(strtolower($paymentMethod), 'wallet') !== false || strpos(strtolower($paymentMethod), 'e-wallet') !== false);
    $isCard = (strpos(strtolower($paymentMethod), 'card') !== false || strpos(strtolower($paymentMethod), 'credit') !== false);

    if ($isGcash) {
        $paymentStatus = 'pending_verification';
        if (isset($_FILES['payment_receipt']) && $_FILES['payment_receipt']['error'] !== UPLOAD_ERR_NO_FILE) {
            $receiptErr = $_FILES['payment_receipt']['error'];
            if ($receiptErr === UPLOAD_ERR_INI_SIZE || $receiptErr === UPLOAD_ERR_FORM_SIZE) {
                $error = 'The payment receipt image is too large. Please select a screenshot under 5MB or compress it first.';
            } else if ($receiptErr !== UPLOAD_ERR_OK) {
                $error = 'Failed to upload GCash receipt screenshot (Error code: ' . $receiptErr . ').';
            } else {
                $uploadDir = __DIR__ . '/../assets/uploads/receipts/';
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0777, true);
                }
                $ext = strtolower(pathinfo($_FILES['payment_receipt']['name'], PATHINFO_EXTENSION));
                $allowed = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'avif', 'bmp', 'tiff'];
                if (!in_array($ext, $allowed)) {
                    $error = 'Invalid image format (.' . htmlspecialchars($ext) . ') for GCash receipt. Accepted formats: PNG, JPG, WebP, HEIC.';
                } else {
                    $filename = 'gcash_' . time() . '_' . uniqid() . '.' . $ext;
                    $targetFile = $uploadDir . $filename;
                    if (move_uploaded_file($_FILES['payment_receipt']['tmp_name'], $targetFile)) {
                        @chmod($targetFile, 0666);
                        $paymentReceipt = 'assets/uploads/receipts/' . $filename;
                    } else {
                        $error = 'Failed to save GCash receipt screenshot. Please check write permissions for assets/uploads/receipts/';
                    }
                }
            }
        } else {
            $error = 'Please upload a screenshot of your GCash payment receipt.';
        }
    } elseif ($isCard) {
        $cardName = sanitize($_POST['card_name'] ?? '');
        $cardNumber = preg_replace('/\s+/', '', sanitize($_POST['card_number'] ?? ''));
        $cardExpiry = sanitize($_POST['card_expiry'] ?? '');
        $cardCvv = sanitize($_POST['card_cvv'] ?? '');

        if (empty($cardName) || strlen($cardNumber) < 13 || empty($cardExpiry) || strlen($cardCvv) < 3) {
            $error = 'Please enter valid Credit/Debit Card details (Cardholder Name, 16-digit Card Number, Expiry MM/YY, and CVV).';
        } else {
            $paymentStatus = 'paid';
            $last4 = substr($cardNumber, -4);
            $paymentMethod = "Card (ending in $last4)";
        }
    }

    if (empty($customerName) || empty($phone) || empty($address)) {
        $error = 'Please complete your order details (Name, Phone, and Delivery Address).';
    }

    if (empty($error)) {
        // Re-check eligibility against the latest purchase history before placing the order
        $loyalty = getLoyaltyStatus($db, (int)($_SESSION['user_id'] ?? 0), $loyaltyMinPurchases);
        $applyLoyaltyDiscount = $loyalty['eligible'] && (($_POST['apply_loyalty_discount'] ?? '1') === '1');

        // Only one discount per order: the Loyal Customer Discount (no other promotions are combined)
        $discountAmount = $applyLoyaltyDiscount ? round($subtotal * ($loyaltyDiscountRate / 100), 2) : 0;
        $discountedSubtotal = $subtotal - $discountAmount;
        $taxAmount = $discountedSubtotal * ($taxRate / 100);
        $totalAmount = $discountedSubtotal + $taxAmount + $shippingCost;

        try {
            $db->beginTransaction();

            $userCheck = $db->prepare("SELECT id FROM users WHERE id = ?");
            $userCheck->execute([$_SESSION['user_id'] ?? 0]);
            $customerId = $userCheck->fetchColumn();

            if (!$customerId) {
                $email = $_SESSION['user_email'] ?? ('customer_' . time() . '_' . rand(100, 999) . '@store.com');
                $insUser = $db->prepare("INSERT INTO users (full_name, email, password, phone, address, role, status) VALUES (?, ?, 'customer123', ?, ?, 'customer', 'active')");
                $insUser->execute([$customerName, $email, $phone, $address]);
                $customerId = $db->lastInsertId();
                $_SESSION['user_id'] = $customerId;
                $_SESSION['user_name'] = $customerName;
                $_SESSION['user_email'] = $email;
                $_SESSION['user_role'] = 'customer';
            }

            $orderStmt = $db->prepare("
                INSERT INTO orders (customer_id, customer_name, phone, delivery_address, payment_method, payment_receipt, payment_status, subtotal, discount_type, discount_amount, shipping_cost, tax_amount, total_amount, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
            ");

            // discount_type column is VARCHAR(20)
            $discountType = $applyLoyaltyDiscount ? substr('Loyal Customer (' . $loyaltyRateLabel . ')', 0, 20) : 'None';

            $orderStmt->execute([
                $customerId,
                $customerName,
                $phone,
                $address,
                $paymentMethod,
                $paymentReceipt,
                $paymentStatus,
                $subtotal,
                $discountType,
                $discountAmount,
                $shippingCost,
                $taxAmount,
                $totalAmount
            ]);

            $orderId = $db->lastInsertId();

            $noStmt = $db->prepare("SELECT order_number FROM orders WHERE id = ?");
            $noStmt->execute([$orderId]);
            $orderNum = $noStmt->fetchColumn();

            $itemStmt = $db->prepare("INSERT INTO order_items (order_id, product_id, product_name, quantity, price, subtotal) VALUES (?, ?, ?, ?, ?, ?)");
            // Only deduct stock when enough units are available (prevents negative stock)
            $stockStmt = $db->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ? AND stock_quantity >= ?");
            $stockLeftStmt = $db->prepare("SELECT stock_quantity FROM products WHERE id = ?");

            foreach ($cartItems as $item) {
                $stockStmt->execute([$item['quantity'], $item['id'], $item['quantity']]);
                if ($stockStmt->rowCount() === 0) {
                    $stockLeftStmt->execute([$item['id']]);
                    $left = max(0, (int)$stockLeftStmt->fetchColumn());
                    throw new Exception('Sorry, only ' . $left . ' unit(s) of "' . $item['name'] . '" are left in stock. Please update the quantity in your cart.');
                }
                $itemStmt->execute([$orderId, $item['id'], $item['name'], $item['quantity'], $item['price'], $item['subtotal']]);
            }

            $db->commit();

            if (function_exists('logActivity')) {
                $discountNote = $applyLoyaltyDiscount ? " with Loyal Customer Discount (-₱" . number_format($discountAmount, 2) . ")" : "";
                logActivity($_SESSION['user_id'], 'ORDER_PLACED', "Order $orderNum placed for total amount ₱" . number_format($totalAmount, 2) . $discountNote);
            }

            $_SESSION['cart'] = [];
            persistCart(); // clear the saved cart as well
            $_SESSION['latest_order'] = [
                'order_number' => $orderNum,
                'total_amount' => $totalAmount,
                'payment_method' => $paymentMethod
            ];

            header("Location: success.php");
            exit;

        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $error = 'Failed to place order: ' . $e->getMessage();
        }
    }
}

// Values for the initial order summary (JavaScript recalculates when the discount is removed/applied)
$loyaltyDiscountValue = $loyalty['eligible'] ? round($subtotal * ($loyaltyDiscountRate / 100), 2) : 0;
$previewDiscount = $applyLoyaltyDiscount ? $loyaltyDiscountValue : 0;
$previewTax = ($subtotal - $previewDiscount) * ($taxRate / 100);
$previewTotal = ($subtotal - $previewDiscount) + $previewTax + $shippingCost;

if (file_exists('includes/header.php')) {
    include 'includes/header.php';
}
?>
<div class="container">

    <div class="steps" aria-label="Checkout progress">
        <span class="step done"><span class="n"><i class="fa-solid fa-check" style="font-size:.7rem;"></i></span><span class="t">Cart</span></span>
        <span class="step-line"></span>
        <span class="step current"><span class="n">2</span><span class="t">Details &amp; payment</span></span>
        <span class="step-line"></span>
        <span class="step"><span class="n">3</span><span class="t">Done</span></span>
    </div>

    <div class="page-head">
        <div>
            <h1>Checkout</h1>
            <p>Confirm your delivery details, choose how to pay, and place your order.</p>
        </div>
        <a href="cart.php" class="btn btn-secondary"><i class="fa-solid fa-arrow-left"></i> Back to cart</a>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-circle-exclamation"></i>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <form method="POST" action="checkout.php" id="checkoutForm" enctype="multipart/form-data">
        <div class="two-col">

            <!-- Left column: details, payment, items -->
            <div class="stack">

                <!-- Customer Details -->
                <section class="card">
                    <h3 class="panel-title"><i class="fa-solid fa-user-gear"></i> Customer &amp; delivery details</h3>

                    <div class="field-row">
                        <div class="field">
                            <label for="co_name">Full name</label>
                            <input type="text" id="co_name" name="customer_name" required value="<?= htmlspecialchars($_POST['customer_name'] ?? ($_SESSION['user_name'] ?? '')) ?>" class="input">
                        </div>
                        <div class="field">
                            <label for="co_phone">Phone number</label>
                            <input type="text" id="co_phone" name="phone" required value="<?= htmlspecialchars($_POST['phone'] ?? ($_SESSION['user_phone'] ?? '')) ?>" class="input">
                        </div>
                    </div>

                    <div class="field" style="margin-bottom:0;">
                        <label for="co_address">Delivery address</label>
                        <textarea id="co_address" name="delivery_address" rows="3" required class="textarea"><?= htmlspecialchars($_POST['delivery_address'] ?? ($_SESSION['user_address'] ?? '')) ?></textarea>
                    </div>
                </section>

                <!-- Payment Method -->
                <section class="card">
                    <h3 class="panel-title"><i class="fa-solid fa-wallet"></i> Payment method</h3>

                    <div style="display: flex; flex-direction: column; gap: .75rem;">
                        <label class="smiski-subcard pay-option active-payment">
                            <input type="radio" name="payment_method" value="Cash on Delivery (COD)" checked>
                            <span class="po-icon"><i class="fa-solid fa-money-bill-wave"></i></span>
                            <span>
                                <b>Cash on Delivery (COD)</b>
                                <small>Pay in cash when your order arrives</small>
                            </span>
                        </label>

                        <label class="smiski-subcard pay-option">
                            <input type="radio" name="payment_method" value="E-Wallet / GCash">
                            <span class="po-icon"><i class="fa-solid fa-mobile-screen-button"></i></span>
                            <span>
                                <b>E-Wallet / GCash / Maya</b>
                                <small>Pay with your wallet, then upload the receipt screenshot</small>
                            </span>
                        </label>

                        <label class="smiski-subcard pay-option">
                            <input type="radio" name="payment_method" value="Credit / Debit Card">
                            <span class="po-icon"><i class="fa-solid fa-credit-card"></i></span>
                            <span>
                                <b>Credit / Debit Card</b>
                                <small>Pay securely with Visa or Mastercard</small>
                            </span>
                        </label>
                    </div>

                    <!-- GCash Upload Section -->
                    <div id="gcashUploadSection" class="pay-panel" style="display: none;">
                        <div class="gcash-card">
                            <i class="fa-solid fa-mobile-screen-button"></i>
                            <div>
                                <small>Send your GCash payment to</small>
                                <span class="gc-num">0917-123-4567</span>
                                <small>Official Store Account</small>
                            </div>
                        </div>
                        <p class="muted" style="font-size:.88rem; margin-bottom: .9rem;">
                            After paying, attach a screenshot of your transaction receipt so our admin can verify it.
                        </p>
                        <span class="label">Upload GCash receipt screenshot <span style="color: var(--bad-fg);">*</span></span>
                        <label class="dropzone" id="receiptDropzone" for="payment_receipt_input">
                            <i class="fa-solid fa-cloud-arrow-up dz-icon"></i>
                            <span class="dz-title" id="dzTitle">Drop your screenshot here, or click to browse</span>
                            <span class="dz-hint">PNG, JPG, WebP or HEIC, under 5 MB</span>
                            <img class="dz-preview" id="dzPreview" alt="Receipt preview">
                            <input type="file" name="payment_receipt" id="payment_receipt_input" accept="image/*">
                        </label>
                    </div>

                    <!-- Card Payment Section -->
                    <div id="cardPaymentSection" class="pay-panel" style="display: none;">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom: .9rem;">
                            <b><i class="fa-solid fa-credit-card" style="color: var(--glow-deep);"></i> Card details</b>
                            <span class="faint" style="display:flex; gap:.4rem; font-size:1.4rem;">
                                <i class="fa-brands fa-cc-visa"></i>
                                <i class="fa-brands fa-cc-mastercard"></i>
                                <i class="fa-brands fa-cc-jcb"></i>
                            </span>
                        </div>

                        <div class="field">
                            <label for="card_name_input">Cardholder name</label>
                            <input type="text" id="card_name_input" name="card_name" placeholder="e.g. Juan Dela Cruz" class="input">
                        </div>
                        <div class="field">
                            <label for="card_number_input">Card number</label>
                            <input type="text" name="card_number" id="card_number_input" maxlength="19" placeholder="4532 •••• •••• 8901" class="input" style="letter-spacing:1px;" inputmode="numeric" autocomplete="cc-number">
                        </div>
                        <div class="field-row">
                            <div class="field" style="margin-bottom:0;">
                                <label for="card_expiry_input">Expiry date</label>
                                <input type="text" name="card_expiry" id="card_expiry_input" maxlength="5" placeholder="MM/YY" class="input" inputmode="numeric" autocomplete="cc-exp">
                            </div>
                            <div class="field" style="margin-bottom:0;">
                                <label for="card_cvv_input">CVV / CVC</label>
                                <input type="password" id="card_cvv_input" name="card_cvv" maxlength="4" placeholder="123" class="input" autocomplete="cc-csc">
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Products Ordered -->
                <section class="card">
                    <h3 class="panel-title"><i class="fa-solid fa-boxes-packing"></i> Products ordered</h3>
                    <?php foreach ($cartItems as $item): ?>
                        <div class="item-row">
                            <div style="display:flex; align-items:center; gap:.85rem; min-width:0;">
                                <div class="ir-icon"><i class="fa-solid fa-box"></i></div>
                                <div style="min-width:0;">
                                    <div style="font-weight:600;"><?= htmlspecialchars($item['name']) ?></div>
                                    <div class="faint" style="font-size:.82rem;">Qty <?= $item['quantity'] ?> × ₱<?= number_format($item['price'], 2) ?></div>
                                </div>
                            </div>
                            <div style="font-weight:700; font-variant-numeric: tabular-nums;">₱<?= number_format($item['subtotal'], 2) ?></div>
                        </div>
                    <?php endforeach; ?>
                </section>

            </div>

            <!-- Right column: loyalty + summary -->
            <div class="stack sticky-col">

                <!-- Loyal Customer Discount -->
                <section class="card">
                    <h3 class="panel-title" style="font-size:1.05rem;"><i class="fa-solid fa-award"></i> Loyal customer discount</h3>

                    <?php if ($loyalty['eligible']): ?>
                        <input type="hidden" name="apply_loyalty_discount" id="applyLoyaltyInput" value="<?= $applyLoyaltyDiscount ? '1' : '0' ?>">

                        <div style="display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin-bottom: .85rem; flex-wrap: wrap;">
                            <span class="status-pill st-delivered"><i class="fa-solid fa-circle-check"></i> Eligible</span>
                            <span class="faint" style="font-size: .8rem;"><?= $loyalty['completed'] ?> completed purchase<?= $loyalty['completed'] === 1 ? '' : 's' ?></span>
                        </div>

                        <!-- Shown while the discount is applied -->
                        <div id="loyaltyAppliedBox" class="alert alert-success" style="flex-direction:column; gap:.2rem; <?= $applyLoyaltyDiscount ? '' : 'display: none;' ?>">
                            <div style="font-weight: 700;"><i class="fa-solid fa-tag"></i> Loyal Customer Discount applied!</div>
                            <div style="font-size: .84rem; font-weight:500;">
                                <?= $loyaltyRateLabel ?> off your ₱<?= number_format($subtotal, 2) ?> subtotal: <strong>-₱<?= number_format($loyaltyDiscountValue, 2) ?></strong>. You save <strong>₱<?= number_format($loyaltyDiscountValue, 2) ?></strong> on this order.
                            </div>
                        </div>

                        <!-- Shown after the customer removes the discount -->
                        <div id="loyaltyRemovedBox" class="alert alert-warning" style="flex-direction:column; gap:.2rem; <?= $applyLoyaltyDiscount ? 'display: none;' : '' ?>">
                            <div style="font-weight: 700;"><i class="fa-solid fa-circle-info"></i> Discount not applied to this order</div>
                            <div style="font-size: .84rem; font-weight:500;">
                                You are still a Loyal Customer. You can re-apply it now or use it on future orders.
                            </div>
                        </div>

                        <button type="button" id="removeLoyaltyBtn" class="btn btn-secondary btn-block" onclick="setLoyaltyDiscount(false)" style="<?= $applyLoyaltyDiscount ? '' : 'display: none;' ?>">
                            <i class="fa-solid fa-xmark"></i> Remove discount
                        </button>
                        <button type="button" id="applyLoyaltyBtn" class="btn btn-primary btn-block" onclick="setLoyaltyDiscount(true)" style="<?= $applyLoyaltyDiscount ? 'display: none;' : '' ?>">
                            <i class="fa-solid fa-tag"></i> Apply <?= $loyaltyRateLabel ?> discount
                        </button>

                        <p class="faint" style="font-size: .76rem; margin-top: .75rem;">
                            Applied automatically, once per order. Cannot be combined with other promotional discounts.
                        </p>
                    <?php else: ?>
                        <span class="status-pill st-pending" style="margin-bottom:.8rem;"><i class="fa-solid fa-hourglass-half"></i> Not yet eligible</span>
                        <p class="muted" style="font-size: .88rem;">
                            You have <strong><?= $loyalty['completed'] ?> of <?= $loyalty['required'] ?></strong> completed purchases.
                            Complete <strong><?= $loyalty['remaining'] ?> more</strong> to unlock <?= $loyaltyRateLabel ?> off every order.
                        </p>
                        <div class="loyalty-bar"><div style="width: <?= min(100, round($loyalty['completed'] / max(1, $loyalty['required']) * 100)) ?>%;"></div></div>
                        <p class="faint" style="font-size: .78rem;">A purchase counts once the order has been delivered.</p>
                    <?php endif; ?>
                </section>

                <!-- Payment Summary Box -->
                <section class="card">
                    <h3 class="panel-title" style="font-size:1.05rem;"><i class="fa-solid fa-receipt"></i> Payment summary</h3>

                    <div class="sum-line"><span>Product subtotal</span><b>₱<?= number_format($subtotal, 2) ?></b></div>

                    <div id="discountRow" class="sum-line discount" style="display: <?= $previewDiscount > 0 ? 'flex' : 'none' ?>;">
                        <span>Loyal Customer Discount (<?= $loyaltyRateLabel ?>)</span>
                        <b>-₱<span id="displayDiscount"><?= number_format($previewDiscount, 2) ?></span></b>
                    </div>

                    <div class="sum-line"><span>Shipping fee</span><b>₱<?= number_format($shippingCost, 2) ?></b></div>

                    <div class="sum-line"><span>VAT tax (12%)</span><b>₱<span id="displayTax"><?= number_format($previewTax, 2) ?></span></b></div>

                    <div class="sum-total">
                        <span>Total amount</span>
                        <span class="amt">₱<span id="displayGrandTotal"><?= number_format($previewTotal, 2) ?></span></span>
                    </div>

                    <div id="savingsNote" style="display: <?= $previewDiscount > 0 ? 'block' : 'none' ?>; text-align: right; font-size: .82rem; font-weight: 700; color: var(--ok-fg); margin-top: .4rem;">
                        <i class="fa-solid fa-piggy-bank"></i> You save ₱<span id="displaySavings"><?= number_format($previewDiscount, 2) ?></span>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block btn-lg" style="margin-top: 1.25rem;">
                        <i class="fa-solid fa-bag-shopping"></i> Confirm order / Place order
                    </button>
                    <a href="cart.php" class="btn btn-ghost btn-block" style="margin-top:.5rem;">
                        <i class="fa-solid fa-arrow-left"></i> Back to cart
                    </a>
                </section>

            </div>

        </div>
    </form>
</div>

<script>
const baseSubtotal = <?= json_encode($subtotal) ?>;
const shippingCost = <?= json_encode($shippingCost) ?>;
const taxRate = <?= json_encode($taxRate) ?>;
const loyaltyDiscountRate = <?= json_encode($loyaltyDiscountRate) ?>;
const isLoyalCustomer = <?= json_encode($loyalty['eligible']) ?>;

function formatPeso(value) {
    return value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function isLoyaltyApplied() {
    const input = document.getElementById('applyLoyaltyInput');
    return isLoyalCustomer && input !== null && input.value === '1';
}

function calculateTotal() {
    let discount = 0;
    if (isLoyaltyApplied()) {
        discount = Math.round(baseSubtotal * (loyaltyDiscountRate / 100) * 100) / 100;
    }
    const discountedSub = baseSubtotal - discount;
    const tax = discountedSub * (taxRate / 100);
    const grandTotal = discountedSub + tax + shippingCost;

    document.getElementById('displayDiscount').innerText = formatPeso(discount);
    document.getElementById('displayTax').innerText = formatPeso(tax);
    document.getElementById('displayGrandTotal').innerText = formatPeso(grandTotal);
    document.getElementById('displaySavings').innerText = formatPeso(discount);
    document.getElementById('discountRow').style.display = discount > 0 ? 'flex' : 'none';
    document.getElementById('savingsNote').style.display = discount > 0 ? 'block' : 'none';
}

// Apply / remove the Loyal Customer Discount for this order only (loyalty status is unaffected)
function setLoyaltyDiscount(apply) {
    const input = document.getElementById('applyLoyaltyInput');
    if (!isLoyalCustomer || !input) return;
    input.value = apply ? '1' : '0';
    document.getElementById('loyaltyAppliedBox').style.display = apply ? 'block' : 'none';
    document.getElementById('loyaltyRemovedBox').style.display = apply ? 'none' : 'block';
    document.getElementById('removeLoyaltyBtn').style.display = apply ? 'flex' : 'none';
    document.getElementById('applyLoyaltyBtn').style.display = apply ? 'none' : 'flex';
    calculateTotal();
}

function togglePaymentSections() {
    const paymentRadios = document.querySelectorAll('input[name="payment_method"]');
    const gcashSection = document.getElementById('gcashUploadSection');
    const cardSection = document.getElementById('cardPaymentSection');

    paymentRadios.forEach(radio => {
        const parentLabel = radio.closest('.smiski-subcard');
        
        if (radio.checked) {
            parentLabel.classList.add('active-payment');
            const val = radio.value.toLowerCase();

            if (val.includes('gcash') || val.includes('wallet')) {
                gcashSection.style.display = 'block';
                cardSection.style.display = 'none';
            } else if (val.includes('card') || val.includes('credit')) {
                gcashSection.style.display = 'none';
                cardSection.style.display = 'block';
            } else {
                gcashSection.style.display = 'none';
                cardSection.style.display = 'none';
            }
        } else {
            parentLabel.classList.remove('active-payment');
        }
    });
}

document.querySelectorAll('input[name="payment_method"]').forEach(radio => {
    radio.addEventListener('change', togglePaymentSections);
});

const cardNumInput = document.getElementById('card_number_input');
if (cardNumInput) {
    cardNumInput.addEventListener('input', function (e) {
        let val = e.target.value.replace(/\D/g, '');
        val = val.substring(0, 16);
        e.target.value = val.replace(/(.{4})/g, '$1 ').trim();
    });
}

const cardExpInput = document.getElementById('card_expiry_input');
if (cardExpInput) {
    cardExpInput.addEventListener('input', function (e) {
        let val = e.target.value.replace(/\D/g, '');
        if (val.length >= 2) {
            e.target.value = val.substring(0, 2) + '/' + val.substring(2, 4);
        } else {
            e.target.value = val;
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    togglePaymentSections();
    calculateTotal();
});
</script>

<script>
/* Receipt dropzone: visual layer only. The real <input type="file" name="payment_receipt"> is untouched. */
(function () {
    const input = document.getElementById('payment_receipt_input');
    const zone = document.getElementById('receiptDropzone');
    const title = document.getElementById('dzTitle');
    const preview = document.getElementById('dzPreview');
    if (!input || !zone) return;

    function render() {
        const f = input.files && input.files[0];
        if (!f) {
            zone.classList.remove('has-file');
            title.textContent = 'Drop your screenshot here, or click to browse';
            preview.removeAttribute('src');
            return;
        }
        zone.classList.add('has-file');
        title.textContent = f.name;
        if (f.type && f.type.indexOf('image/') === 0 && /^image\/(png|jpe?g|webp|gif|avif|bmp)$/.test(f.type)) {
            const r = new FileReader();
            r.onload = e => { preview.src = e.target.result; };
            r.readAsDataURL(f);
        } else {
            preview.removeAttribute('src');
            preview.style.display = 'none';
        }
    }
    input.addEventListener('change', function () { preview.style.display = ''; render(); });
    ['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, () => zone.classList.add('is-over')));
    ['dragleave', 'drop'].forEach(ev => zone.addEventListener(ev, () => zone.classList.remove('is-over')));
})();
</script>

<?php 
if (file_exists('includes/footer.php')) {
    include 'includes/footer.php';
}
?>
