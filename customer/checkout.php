<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/ph_address.php';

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

enforceActiveCustomerAccount();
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
}

$taxRate = 12.0; 
$settingsStmt = $db->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key = 'tax_rate'");
while ($row = $settingsStmt->fetch()) {
    if ($row['setting_key'] === 'tax_rate') $taxRate = floatval($row['setting_value']);
}

$productIds = array_keys($_SESSION['cart']);
$inClause = implode(',', array_fill(0, count($productIds), '?'));
$stmt = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id IN ($inClause)");
$stmt->execute($productIds);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

$cartItems = [];
$subtotal = 0;
$cartProblems = [];

foreach ($products as $p) {
    $qty = (int)$_SESSION['cart'][$p['id']];
    if ($qty < 1) {
        continue;
    }
    $itemSubtotal = round((float)$p['price'] * $qty, 2);
    $subtotal += $itemSubtotal;

    if (!smisProductIsPurchasable($p)) {
        $cartProblems[] = smisProductAvailabilityMessage($p);
    } elseif (($p['availability_override'] ?? null) === 'pre_order' && $qty > MAX_PRODUCT_ORDER_QUANTITY) {
        $cartProblems[] = '"' . $p['name'] . '": a maximum of ' . number_format(MAX_PRODUCT_ORDER_QUANTITY) . ' units may be ordered per product.';
    } elseif (($p['availability_override'] ?? null) !== 'pre_order' && $qty > (int)$p['stock_quantity']) {
        $cartProblems[] = '"' . $p['name'] . '": ' . msgInsufficientStock($p['stock_quantity']);
    }

    $cartItems[] = [
        'id' => $p['id'],
        'name' => $p['name'],
        'image' => $p['image'] ?? '',
        'price' => $p['price'],
        'category_name' => $p['category_name'] ?? '',
        'quantity' => $qty,
        'subtotal' => $itemSubtotal
    ];
}
$subtotal = round($subtotal, 2);
$cartPieceCount = getSmiskiCartPieceCount($cartItems);

if (empty($cartItems)) {
    setFlash('error', 'Your cart is empty or its items are no longer available.');
    header("Location: cart.php", true, 303);
    exit;
}
if ($cartProblems) {
    $_SESSION['cart_error'] = 'Please update your cart before checking out. ' . implode(' ', $cartProblems);
    header("Location: cart.php", true, 303);
    exit;
}

$accountStmt = $db->prepare("SELECT id, status, address, street_address, region_code, region_name, province_code, province_name, city_code, city_name, barangay_code, barangay_name FROM users WHERE id = ? AND role = 'customer'");
$accountStmt->execute([(int)$_SESSION['user_id']]);
$account = $accountStmt->fetch();
if (!$account || $account['status'] !== 'active') {
    $_SESSION = [];
    session_regenerate_id(true);
    setFlash('error', 'Your account is not available. Please log in again or contact support.');
    header("Location: login.php", true, 303);
    exit;
}

$shippingRegionCode = (string)($account['region_code'] ?? '');
$shippingCost = getSmiskiShippingCost($cartPieceCount, $shippingRegionCode);

$checkoutDiscounts = getCheckoutDiscounts((int)$account['id'], $subtotal);

$error = '';
$errors = [];
$old = [];

$allowedPaymentMethods = ['Cash on Delivery (COD)', 'E-Wallet / GCash', 'Credit / Debit Card'];

function isValidCardNumber($digits) {
    if (!preg_match('/^\d{13,19}$/', $digits)) {
        return false;
    }
    $sum = 0;
    $double = false;
    for ($i = strlen($digits) - 1; $i >= 0; $i--) {
        $n = (int)$digits[$i];
        if ($double) {
            $n *= 2;
            if ($n > 9) $n -= 9;
        }
        $sum += $n;
        $double = !$double;
    }
    return $sum % 10 === 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $customerName = $v->personName('customer_name');
    $phone = $v->phone('phone');
    $phAddress = validatePhAddress($v, $_POST);
    $address = $phAddress['full'];
    $shippingRegionCode = $phAddress['region_code'];
    $shippingCost = getSmiskiShippingCost($cartPieceCount, $shippingRegionCode);
    if ($shippingCost === null && !$v->hasError('region_code')) {
        $v->addError('region_code', 'Shipping is not available for the selected region. Please select another region.');
    }
    $paymentChoice = $v->choice('payment_method', $allowedPaymentMethods, ['requiredMessage' => 'Please choose a payment method.']);
    $rawDiscount = $_POST['discount_id'] ?? null;
    $discountChoice = null;
    if ($rawDiscount !== null) {
        if (!is_string($rawDiscount) || ($rawDiscount !== 'none' && !ctype_digit($rawDiscount))) {
            $v->addError('discount_id', MSG_INVALID_OPERATION);
        } else {
            $discountChoice = $rawDiscount === 'none' ? 'none' : (int)$rawDiscount;
        }
    }
    $old = ['customer_name' => $customerName, 'phone' => $phone, 'payment_method' => $paymentChoice, 'discount_id' => is_string($rawDiscount) ? $rawDiscount : null] + array_intersect_key($phAddress, phAddressBlank());

    $selectedDiscount = null;
    if ($discountChoice === null && !$v->hasError('discount_id')) {
        $selectedDiscount = $checkoutDiscounts['available'][0] ?? null;
    } elseif (is_int($discountChoice)) {
        foreach ($checkoutDiscounts['available'] as $candidate) {
            if ((int)$candidate['id'] === $discountChoice) {
                $selectedDiscount = $candidate;
                break;
            }
        }
        if ($selectedDiscount === null) {
            $chosen = fetchDiscountWithStatus($discountChoice);
            $v->addError('discount_id', $chosen ? (discountEligibilityError($chosen, $checkoutDiscounts['completed'], $subtotal) ?: MSG_DISCOUNT_UNAVAILABLE) : MSG_DISCOUNT_UNAVAILABLE);
        }
    }

    $paymentMethod = (string)$paymentChoice;
    $paymentReceipt = null;
    $paymentStatus = 'unpaid';
    $isGcash = $paymentChoice === 'E-Wallet / GCash';
    $isCard = $paymentChoice === 'Credit / Debit Card';
    $receiptCheck = null;

    if ($isGcash) {
        $paymentStatus = 'pending_verification';
        $receiptCheck = checkImageUpload('payment_receipt', allowedImageTypes(false), UPLOAD_MAX_BYTES, true);
        if ($receiptCheck['error'] !== null) {
            $v->addError('payment_receipt', $receiptCheck['error'] === MSG_REQUIRED
                ? 'Please upload a screenshot of your GCash payment receipt.'
                : $receiptCheck['error']);
        }
    } elseif ($isCard) {
        $cardName = $v->personName('card_name', ['patternMessage' => 'Please enter the cardholder name as shown on the card.']);
        $cardNumber = preg_replace('/[\s-]+/', '', $v->text('card_number', ['required' => true, 'max' => 23]));
        if (!$v->hasError('card_number') && !isValidCardNumber($cardNumber)) {
            $v->addError('card_number', 'Please enter a valid card number (13 to 19 digits).');
        }
        $cardExpiry = $v->text('card_expiry', ['required' => true, 'max' => 5]);
        if (!$v->hasError('card_expiry')) {
            if (!preg_match('/^(0[1-9]|1[0-2])\/(\d{2})$/', $cardExpiry, $m)) {
                $v->addError('card_expiry', 'Please enter a valid expiry date in MM/YY format.');
            } elseif (mktime(0, 0, 0, (int)$m[1] + 1, 1, 2000 + (int)$m[2]) <= time()) {
                $v->addError('card_expiry', 'This card has expired. Please use a different card.');
            }
        }
        $cardCvv = $v->text('card_cvv', ['required' => true, 'max' => 4]);
        if (!$v->hasError('card_cvv') && !preg_match('/^\d{3,4}$/', $cardCvv)) {
            $v->addError('card_cvv', 'Please enter the 3- or 4-digit security code (CVV).');
        }
        $old['card_name'] = $cardName;
        if (!$v->fails()) {
            $paymentStatus = 'paid';
            $paymentMethod = 'Card (ending in ' . substr($cardNumber, -4) . ')';
        }
    }

    $errors = $v->errors();

    if ($errors) {
        $error = MSG_FORM_ERRORS;
        http_response_code(422);
    } elseif (!consumeFormToken('checkout', $_POST['form_token'] ?? '')) {
        if (!empty($_SESSION['latest_order'])) {
            header("Location: success.php", true, 303);
            exit;
        }
        setFlash('error', MSG_DUPLICATE . ' Please check Track Orders before trying again.');
        header("Location: orders.php", true, 303);
        exit;
    }

    if (empty($errors)) {
        $discountAmount = 0;
        $discountType = 'None';
        $discountId = null;

        try {
            if ($isGcash) {
                $paymentReceipt = storeCheckedUpload($receiptCheck, 'receipts', 'gcash');
            }

            $db->beginTransaction();
            $customerId = (int)$account['id'];

            if ($selectedDiscount !== null) {
                $lockedDiscount = fetchDiscountWithStatus($selectedDiscount['id'], true);
                $discountError = $lockedDiscount ? discountEligibilityError($lockedDiscount, countCompletedOrders($customerId), $subtotal) : MSG_DISCOUNT_UNAVAILABLE;
                if ($discountError !== '') {
                    throw new UserFacingException($discountError . ' Please review your discount and try again.', 409);
                }
                $discountAmount = calculateDiscountAmount($lockedDiscount, $subtotal);
                $discountType = discountOrderLabel($lockedDiscount);
                $discountId = (int)$lockedDiscount['id'];
            }
            $discountedSubtotal = $subtotal - $discountAmount;
            $taxAmount = round($discountedSubtotal * ($taxRate / 100), 2);
            $totalAmount = round($discountedSubtotal + $taxAmount + $shippingCost, 2);

            $deliveryColumns = phAddressColumns($phAddress, 'delivery_');
            $orderColumns = "customer_id, customer_name, phone, delivery_address, " . implode(', ', array_keys($deliveryColumns)) . ", payment_method, payment_receipt, payment_status, subtotal, discount_type, discount_amount, shipping_cost, tax_amount, total_amount, status";
            $orderValues = [
                $customerId,
                $customerName,
                $phone,
                $address,
                ...array_values($deliveryColumns),
                $paymentMethod,
                $paymentReceipt,
                $paymentStatus,
                $subtotal,
                $discountType,
                $discountAmount,
                $shippingCost,
                $taxAmount,
                $totalAmount,
                'pending'
            ];
            if (ordersHaveDiscountColumn()) {
                $orderColumns .= ", discount_id";
                $orderValues[] = $discountId;
            }
            $orderDate = $db->query("SELECT DATE_FORMAT(CURRENT_TIMESTAMP(), '%Y%m%d')")->fetchColumn();
            if (!is_string($orderDate) || !preg_match('/^\d{8}$/', $orderDate)) {
                throw new RuntimeException('Unable to determine the order date.');
            }
            $orderNumberStart = random_int(0, 9999);
            $orderNum = null;
            $orderStmt = $db->prepare("INSERT INTO orders (order_number, $orderColumns) VALUES (?, " . implode(', ', array_fill(0, count($orderValues), '?')) . ")");
            for ($attempt = 0; $attempt < 10000; $attempt++) {
                $candidateOrderNumber = sprintf(
                    'ORD-%s-%04d',
                    $orderDate,
                    ($orderNumberStart + $attempt) % 10000
                );
                try {
                    $orderStmt->execute([$candidateOrderNumber, ...$orderValues]);
                    $orderNum = $candidateOrderNumber;
                    break;
                } catch (PDOException $e) {
                    if ($e->getCode() !== '23000' || (int)($e->errorInfo[1] ?? 0) !== 1062) {
                        throw $e;
                    }
                }
            }
            if ($orderNum === null) {
                throw new RuntimeException('No unique order numbers remain for today.');
            }

            $orderId = $db->lastInsertId();

            $itemStmt = $db->prepare("INSERT INTO order_items (order_id, product_id, product_name, quantity, stock_deducted_quantity, price, subtotal) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $availabilityStmt = $db->prepare("SELECT name, status, stock_quantity, availability_override FROM products WHERE id = ? FOR UPDATE");
            $stockStmt = $db->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ? AND status = 'active' AND availability_override IS NULL AND stock_quantity >= ?");
            $preOrderStockStmt = $db->prepare("UPDATE products SET stock_quantity = GREATEST(0, stock_quantity - ?) WHERE id = ? AND status = 'active' AND availability_override = 'pre_order'");

            foreach ($cartItems as $item) {
                $availabilityStmt->execute([$item['id']]);
                $currentProduct = $availabilityStmt->fetch(PDO::FETCH_ASSOC);
                if (!$currentProduct || !smisProductIsPurchasable($currentProduct)) {
                    $message = $currentProduct
                        ? smisProductAvailabilityMessage($currentProduct)
                        : '"' . $item['name'] . '" is no longer available.';
                    throw new UserFacingException($message . ' Please update your cart and try again.', 409);
                }

                $currentStock = (int)$currentProduct['stock_quantity'];
                $isPreOrder = ($currentProduct['availability_override'] ?? null) === 'pre_order';
                if ($isPreOrder && $item['quantity'] > MAX_PRODUCT_ORDER_QUANTITY) {
                    throw new UserFacingException('A maximum of ' . number_format(MAX_PRODUCT_ORDER_QUANTITY) . ' units may be ordered per product.', 409);
                }
                $stockDeductedQuantity = (int)$item['quantity'];
                if (!$isPreOrder && $item['quantity'] > $currentStock) {
                    throw new UserFacingException('"' . $currentProduct['name'] . '": ' . msgInsufficientStock($currentStock) . ' Please update the quantity in your cart.', 409);
                }
                if ($isPreOrder) {
                    $stockDeductedQuantity = min((int)$item['quantity'], $currentStock);
                    if ($stockDeductedQuantity > 0) {
                        $preOrderStockStmt->execute([$stockDeductedQuantity, $item['id']]);
                    }
                } else {
                    $stockStmt->execute([$item['quantity'], $item['id'], $item['quantity']]);
                    if ($stockStmt->rowCount() === 0) {
                        throw new UserFacingException('"' . $currentProduct['name'] . '": ' . msgInsufficientStock($currentStock) . ' Please update the quantity in your cart.', 409);
                    }
                }
                $itemStmt->execute([$orderId, $item['id'], $item['name'], $item['quantity'], $stockDeductedQuantity, $item['price'], $item['subtotal']]);
            }

            $db->commit();

            $receiptEmailSent = false;

            try {
                require_once __DIR__ . '/../config/receipt_email.php';

                $receiptEmailSent = sendOrderReceiptEmail(
                    $orderNum,
                    $customerId
                );

            } catch (Throwable $emailException) {
                error_log(
                    'Project Smiski receipt email failed for order '
                    . $orderNum . ' (' . get_class($emailException) . ').'
                );
            }

            if (function_exists('logActivity')) {
                $discountNote = $discountId !== null ? " with " . $discountType . " (-₱" . number_format($discountAmount, 2) . ")" : "";
                logActivity($_SESSION['user_id'], 'ORDER_PLACED', "Order $orderNum placed for total amount ₱" . number_format($totalAmount, 2) . $discountNote);
            }

            $_SESSION['cart'] = [];
            persistCart();
            $_SESSION['latest_order'] = [
                'order_number' => $orderNum,
                'total_amount' => $totalAmount,
                'payment_method' => $paymentMethod,
                'receipt_email_sent' => $receiptEmailSent
            ];

            header("Location: success.php", true, 303);
            exit;

        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            deleteStoredUpload($paymentReceipt);
            $error = 'Your order was not placed. ' . safeErrorMessage($e, 'Order placement failed');
            http_response_code($e instanceof UserFacingException ? $e->getHttpStatus() : 500);
        }
    }
}

$selectedPayment = in_array($old['payment_method'] ?? '', $allowedPaymentMethods, true) ? $old['payment_method'] : 'Cash on Delivery (COD)';

$checkoutToken = generateFormToken('checkout');

$checkoutDiscounts = getCheckoutDiscounts((int)$account['id'], $subtotal);
$availableDiscounts = $checkoutDiscounts['available'];
$defaultDiscountId = $availableDiscounts ? (string)$availableDiscounts[0]['id'] : 'none';
$selectedDiscountId = isset($old['discount_id']) && is_string($old['discount_id']) ? $old['discount_id'] : $defaultDiscountId;
$previewDiscount = 0;
$previewLabel = '';
$previewName = '';
$selectionFound = $selectedDiscountId === 'none';
foreach ($availableDiscounts as $d) {
    if ((string)$d['id'] === $selectedDiscountId) {
        $previewDiscount = $d['amount'];
        $previewLabel = $d['label'];
        $previewName = $d['name'];
        $selectionFound = true;
    }
}
if (!$selectionFound) {
    $selectedDiscountId = $defaultDiscountId;
    if ($availableDiscounts) {
        $previewDiscount = $availableDiscounts[0]['amount'];
        $previewLabel = $availableDiscounts[0]['label'];
        $previewName = $availableDiscounts[0]['name'];
    }
}
$loyalDiscountAvailable = false;
foreach ($availableDiscounts as $d) {
    if ((int)$d['min_completed_orders'] > 0) {
        $loyalDiscountAvailable = true;
    }
}
$previewTax = ($subtotal - $previewDiscount) * ($taxRate / 100);
$previewTotal = ($subtotal - $previewDiscount) + $previewTax + ($shippingCost ?? 0);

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
        <?= csrfField() ?>
        <input type="hidden" name="form_token" value="<?= htmlspecialchars($checkoutToken) ?>">
        <div class="two-col">

            <div class="stack">

                <section class="card">
                    <h3 class="panel-title"><i class="fa-solid fa-user-gear"></i> Customer &amp; delivery details</h3>

                    <div class="field-row">
                        <div class="field">
                            <label for="co_name">Full name</label>
                            <input type="text" id="co_name" name="customer_name" required minlength="2" maxlength="100" autocomplete="name" value="<?= oldValue($old, 'customer_name', $_SESSION['user_name'] ?? '') ?>" class="input<?= invalidClass($errors, 'customer_name') ?>"<?= invalidAttr($errors, 'customer_name') ?>>
                            <?= fieldError($errors, 'customer_name') ?>
                        </div>
                        <div class="field">
                            <label for="co_phone">Phone number</label>
                            <input type="tel" id="co_phone" name="phone" required data-phone-input inputmode="numeric" pattern="[0-9]{7,15}" maxlength="15" placeholder="09123456789" title="Numbers only (7 to 15 digits)" autocomplete="tel" value="<?= oldValue($old, 'phone', $_SESSION['user_phone'] ?? '') ?>" class="input<?= invalidClass($errors, 'phone') ?>"<?= invalidAttr($errors, 'phone') ?>>
                            <?= fieldError($errors, 'phone') ?>
                        </div>
                    </div>

                    <span class="label">Delivery address</span>
                    <?= renderPhAddressFields($old ? array_intersect_key($old, phAddressBlank()) : phAddressFromRow($account), $errors, ['idPrefix' => 'co_addr_', 'legacy' => $old ? '' : ($account['address'] ?? '')]) ?>
                </section>

                <section class="card">
                    <h3 class="panel-title"><i class="fa-solid fa-wallet"></i> Payment method</h3>

                    <div style="display: flex; flex-direction: column; gap: .75rem;">
                        <label class="smiski-subcard pay-option">
                            <input type="radio" name="payment_method" value="Cash on Delivery (COD)" required <?= $selectedPayment === 'Cash on Delivery (COD)' ? 'checked' : '' ?>>
                            <span class="po-icon"><i class="fa-solid fa-money-bill-wave"></i></span>
                            <span>
                                <b>Cash on Delivery (COD)</b>
                                <small>Pay in cash when your order arrives</small>
                            </span>
                        </label>

                        <label class="smiski-subcard pay-option">
                            <input type="radio" name="payment_method" value="E-Wallet / GCash" <?= $selectedPayment === 'E-Wallet / GCash' ? 'checked' : '' ?>>
                            <span class="po-icon"><i class="fa-solid fa-mobile-screen-button"></i></span>
                            <span>
                                <b>E-Wallet / GCash / Maya</b>
                                <small>Pay with your wallet, then upload the receipt screenshot</small>
                            </span>
                        </label>

                        <label class="smiski-subcard pay-option">
                            <input type="radio" name="payment_method" value="Credit / Debit Card" <?= $selectedPayment === 'Credit / Debit Card' ? 'checked' : '' ?>>
                            <span class="po-icon"><i class="fa-solid fa-credit-card"></i></span>
                            <span>
                                <b>Credit / Debit Card</b>
                                <small>Pay securely with Visa or Mastercard</small>
                            </span>
                        </label>
                    </div>
                    <?= fieldError($errors, 'payment_method') ?>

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
                            <input type="file" name="payment_receipt" id="payment_receipt_input" data-required-when-shown accept="image/jpeg,image/png,image/webp,image/heic,image/heif,image/avif,image/bmp,image/tiff,.heic,.heif" data-max-size="5242880" data-error-target="#receiptDropzone" class="<?= trim(invalidClass($errors, 'payment_receipt')) ?>"<?= invalidAttr($errors, 'payment_receipt') ?>>
                        </label>
                        <?= fieldError($errors, 'payment_receipt') ?>
                    </div>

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
                            <input type="text" id="card_name_input" name="card_name" data-required-when-shown minlength="2" maxlength="100" autocomplete="cc-name" placeholder="e.g. Juan Dela Cruz" value="<?= oldValue($old, 'card_name') ?>" class="input<?= invalidClass($errors, 'card_name') ?>"<?= invalidAttr($errors, 'card_name') ?>>
                            <?= fieldError($errors, 'card_name') ?>
                        </div>
                        <div class="field">
                            <label for="card_number_input">Card number</label>
                            <input type="text" name="card_number" id="card_number_input" data-required-when-shown maxlength="19" pattern="(?:[0-9] ?){12,18}[0-9]" data-msg-pattern="Please enter a valid card number (13 to 19 digits)." placeholder="4532 •••• •••• 8901" class="input<?= invalidClass($errors, 'card_number') ?>"<?= invalidAttr($errors, 'card_number') ?> style="letter-spacing:1px;" inputmode="numeric" autocomplete="cc-number">
                            <?= fieldError($errors, 'card_number') ?>
                        </div>
                        <div class="field-row">
                            <div class="field" style="margin-bottom:0;">
                                <label for="card_expiry_input">Expiry date</label>
                                <input type="text" name="card_expiry" id="card_expiry_input" data-required-when-shown maxlength="5" pattern="(0[1-9]|1[0-2])/[0-9]{2}" data-msg-pattern="Please enter a valid expiry date in MM/YY format." placeholder="MM/YY" class="input<?= invalidClass($errors, 'card_expiry') ?>"<?= invalidAttr($errors, 'card_expiry') ?> inputmode="numeric" autocomplete="cc-exp">
                                <?= fieldError($errors, 'card_expiry') ?>
                            </div>
                            <div class="field" style="margin-bottom:0;">
                                <label for="card_cvv_input">CVV / CVC</label>
                                <div class="input-wrap">
                                    <input type="password" id="card_cvv_input" name="card_cvv" data-required-when-shown inputmode="numeric" maxlength="4" pattern="[0-9]{3,4}" data-msg-pattern="Please enter the 3- or 4-digit security code (CVV)." placeholder="123" class="input<?= invalidClass($errors, 'card_cvv') ?>"<?= invalidAttr($errors, 'card_cvv') ?> autocomplete="cc-csc">
                                    <button type="button" class="input-eye" title="Show password" aria-label="Show password" aria-controls="card_cvv_input" aria-pressed="false">
                                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <?= fieldError($errors, 'card_cvv') ?>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="card">
                    <h3 class="panel-title"><i class="fa-solid fa-boxes-packing"></i> Products ordered</h3>
                    <?php foreach ($cartItems as $item): ?>
                        <div class="item-row">
                            <div style="display:flex; align-items:center; gap:.85rem; min-width:0;">
                                <div class="ir-icon">
                                    <?php if (!empty($item['image'])): ?>
                                        <img src="../<?= htmlspecialchars($item['image']) ?>" alt="" loading="lazy">
                                    <?php else: ?>
                                        <i class="fa-solid fa-box" aria-hidden="true"></i>
                                    <?php endif; ?>
                                </div>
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

            <div class="stack sticky-col">

                <section class="card">
                    <h3 class="panel-title" style="font-size:1.05rem;"><i class="fa-solid fa-tags"></i> Discounts</h3>

                    <?php if ($loyalDiscountAvailable): ?>
                        <div style="display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin-bottom: .85rem; flex-wrap: wrap;">
                            <span class="status-pill st-delivered"><i class="fa-solid fa-circle-check"></i> Eligible - Loyal Customer</span>
                            <span class="faint" style="font-size: .8rem;"><?= (int)$checkoutDiscounts['completed'] ?> completed purchase<?= (int)$checkoutDiscounts['completed'] === 1 ? '' : 's' ?></span>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($availableDiscounts)): ?>
                        <div id="discountOptions" role="radiogroup" aria-label="Choose a discount" style="display: flex; flex-direction: column; gap: .6rem; margin-bottom: .85rem;">
                            <?php foreach ($availableDiscounts as $d): ?>
                                <label class="pay-option discount-option">
                                    <input type="radio" name="discount_id" value="<?= (int)$d['id'] ?>" data-amount="<?= htmlspecialchars(number_format($d['amount'], 2, '.', '')) ?>" data-label="<?= htmlspecialchars($d['label']) ?>" data-name="<?= htmlspecialchars($d['name']) ?>" <?= $selectedDiscountId === (string)$d['id'] ? 'checked' : '' ?>>
                                    <span>
                                        <b><?= htmlspecialchars($d['name']) ?> <span class="tag"><?= htmlspecialchars($d['value_label']) ?></span></b>
                                        <?php if (!empty($d['description'])): ?>
                                            <small><?= htmlspecialchars($d['description']) ?></small>
                                        <?php endif; ?>
                                        <small style="color: var(--ok-fg); font-weight: 700;">You save ₱<?= number_format($d['amount'], 2) ?></small>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                            <label class="pay-option discount-option">
                                <input type="radio" name="discount_id" value="none" data-amount="0" data-label="" data-name="" <?= $selectedDiscountId === 'none' ? 'checked' : '' ?>>
                                <span><b>Don't use a discount</b></span>
                            </label>
                        </div>
                        <?= fieldError($errors, 'discount_id') ?>

                        <div id="discountAppliedBox" class="alert alert-success" style="flex-direction:column; gap:.2rem; <?= $previewDiscount > 0 ? '' : 'display: none;' ?>">
                            <div style="font-weight: 700;"><i class="fa-solid fa-tag"></i> <span id="discountAppliedName"><?= htmlspecialchars($previewName) ?></span> applied!</div>
                            <div style="font-size: .84rem; font-weight:500;">
                                <strong>-₱<span id="discountAppliedAmount"><?= number_format($previewDiscount, 2) ?></span></strong> off your ₱<?= number_format($subtotal, 2) ?> subtotal. You save <strong>₱<span id="discountAppliedSavings"><?= number_format($previewDiscount, 2) ?></span></strong> on this order.
                            </div>
                        </div>
                        <div id="discountRemovedBox" class="alert alert-warning" style="flex-direction:column; gap:.2rem; <?= $previewDiscount > 0 ? 'display: none;' : '' ?>">
                            <div style="font-weight: 700;"><i class="fa-solid fa-circle-info"></i> Discount not applied to this order</div>
                            <div style="font-size: .84rem; font-weight:500;">
                                Your eligibility is not affected. You can choose a discount above or use it on future orders.
                            </div>
                        </div>

                        <p class="faint" style="font-size: .76rem;">
                            The best available discount is applied automatically. Only one discount can be used per order.
                        </p>
                    <?php else: ?>
                        <p class="muted" style="font-size: .88rem; margin-bottom: .75rem;">No discounts are available for this order.</p>
                        <?= fieldError($errors, 'discount_id') ?>
                    <?php endif; ?>

                    <?php foreach ($checkoutDiscounts['locked'] as $locked): ?>
                        <div style="border-top: 1px dashed var(--line); padding-top: .85rem; margin-top: .85rem;">
                            <span class="status-pill st-pending" style="margin-bottom:.6rem;"><i class="fa-solid fa-hourglass-half"></i> Not yet eligible</span>
                            <?php if (isset($locked['remaining_orders'])): ?>
                                <p class="muted" style="font-size: .88rem;">
                                    You have <strong><?= (int)$checkoutDiscounts['completed'] ?> of <?= (int)$locked['min_completed_orders'] ?></strong> completed purchases.
                                    Complete <strong><?= (int)$locked['remaining_orders'] ?> more</strong> to unlock <?= htmlspecialchars($locked['name']) ?> (<?= htmlspecialchars($locked['value_label']) ?>).
                                </p>
                                <div class="loyalty-bar"><div style="width: <?= min(100, round($checkoutDiscounts['completed'] / max(1, (int)$locked['min_completed_orders']) * 100)) ?>%;"></div></div>
                                <p class="faint" style="font-size: .78rem;">A purchase counts once the order has been delivered.</p>
                            <?php else: ?>
                                <p class="muted" style="font-size: .88rem;">
                                    Spend <strong>₱<?= number_format($locked['remaining_amount'], 2) ?> more</strong> to unlock <?= htmlspecialchars($locked['name']) ?> (<?= htmlspecialchars($locked['value_label']) ?>).
                                </p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </section>

                <section class="card">
                    <h3 class="panel-title" style="font-size:1.05rem;"><i class="fa-solid fa-receipt"></i> Payment summary</h3>

                    <div class="sum-line"><span>Product subtotal</span><b>₱<?= number_format($subtotal, 2) ?></b></div>

                    <div id="discountRow" class="sum-line discount" style="display: <?= $previewDiscount > 0 ? 'flex' : 'none' ?>;">
                        <span id="discountLabel"><?= htmlspecialchars($previewLabel) ?></span>
                        <b>-₱<span id="displayDiscount"><?= number_format($previewDiscount, 2) ?></span></b>
                    </div>

                    <div class="sum-line">
                        <span>Shipping fee (<span id="displayPieceCount"><?= $cartPieceCount ?> pc<?= $cartPieceCount === 1 ? '' : 's' ?></span>)</span>
                        <b id="displayShippingFee"><?= $shippingCost === null ? 'Select region' : '₱' . number_format($shippingCost, 2) ?></b>
                    </div>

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
const initialShippingRegionCode = <?= json_encode($shippingRegionCode) ?>;
const cartPieceCount = <?= json_encode($cartPieceCount) ?>;
const shippingRates = <?= json_encode(getSmiskiShippingRates()) ?>;
const shippingZones = <?= json_encode(getSmiskiShippingZones()) ?>;
const taxRate = <?= json_encode($taxRate) ?>;
function formatPeso(value) {
    return value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function selectedShippingCost() {
    const regionSelect = document.querySelector('select[data-ph-level="region"]');
    let regionCode = regionSelect ? regionSelect.value : '';
    if (!regionCode && (!regionSelect || regionSelect.options.length <= 1)) {
        regionCode = initialShippingRegionCode;
    }
    const prefix = String(regionCode).slice(0, 2);
    const zone = Object.keys(shippingZones).find(key => shippingZones[key].includes(prefix));
    if (!zone) return null;

    const tier = cartPieceCount <= 3 ? 'base' : (cartPieceCount <= 8 ? 'medium' : 'bulk');
    return shippingRates[tier][zone];
}

function selectedDiscount() {
    const radio = document.querySelector('input[name="discount_id"]:checked');
    if (!radio) return { amount: 0, label: '', name: '' };
    return { amount: parseFloat(radio.dataset.amount) || 0, label: radio.dataset.label || '', name: radio.dataset.name || '' };
}

function calculateTotal() {
    const selected = selectedDiscount();
    const discount = Math.min(selected.amount, baseSubtotal);
    const discountedSub = baseSubtotal - discount;
    const tax = discountedSub * (taxRate / 100);
    const shippingCost = selectedShippingCost();
    const grandTotal = discountedSub + tax + (shippingCost || 0);

    document.getElementById('displayDiscount').innerText = formatPeso(discount);
    document.getElementById('displayTax').innerText = formatPeso(tax);
    document.getElementById('displayShippingFee').innerText = shippingCost === null ? 'Select region' : '₱' + formatPeso(shippingCost);
    document.getElementById('displayGrandTotal').innerText = formatPeso(grandTotal);
    document.getElementById('displaySavings').innerText = formatPeso(discount);
    document.getElementById('discountLabel').innerText = selected.label;
    document.getElementById('discountRow').style.display = discount > 0 ? 'flex' : 'none';
    document.getElementById('savingsNote').style.display = discount > 0 ? 'block' : 'none';

    const applied = document.getElementById('discountAppliedBox');
    const removed = document.getElementById('discountRemovedBox');
    if (applied && removed) {
        applied.style.display = discount > 0 ? 'flex' : 'none';
        removed.style.display = discount > 0 ? 'none' : 'flex';
        document.getElementById('discountAppliedName').innerText = selected.name;
        document.getElementById('discountAppliedAmount').innerText = formatPeso(discount);
        document.getElementById('discountAppliedSavings').innerText = formatPeso(discount);
    }
    document.querySelectorAll('.discount-option').forEach(label => {
        const r = label.querySelector('input');
        label.classList.toggle('active-payment', !!(r && r.checked));
    });
}

document.querySelectorAll('input[name="discount_id"]').forEach(radio => {
    radio.addEventListener('change', calculateTotal);
});
const shippingRegionSelect = document.querySelector('select[data-ph-level="region"]');
if (shippingRegionSelect) shippingRegionSelect.addEventListener('change', calculateTotal);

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
            gcashSection.querySelectorAll('[data-required-when-shown]').forEach(el => { el.required = gcashSection.style.display === 'block'; });
            cardSection.querySelectorAll('[data-required-when-shown]').forEach(el => { el.required = cardSection.style.display === 'block'; });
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

<script src="../assets/js/ph-address.js"></script>
<?php 
if (file_exists('includes/footer.php')) {
    include 'includes/footer.php';
}
?>
