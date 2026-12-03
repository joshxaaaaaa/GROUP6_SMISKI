<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/ph_address.php';
require_once __DIR__ . '/../config/payment.php';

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

syncCustomerCart();

if (empty($_SESSION['cart'])) {
    header("Location: cart.php");
    exit;
}

$db = getDB();


$shippingCost = 50.00;
$taxRate = 12.0; 

$settingsStmt = $db->query("SELECT setting_key, setting_value FROM system_settings");
while ($row = $settingsStmt->fetch()) {
    if ($row['setting_key'] === 'shipping_cost') $shippingCost = floatval($row['setting_value']);
    if ($row['setting_key'] === 'tax_rate') $taxRate = floatval($row['setting_value']);
}

$productIds = array_keys($_SESSION['cart']);
$inClause = implode(',', array_fill(0, count($productIds), '?'));
$stmt = $db->prepare("SELECT * FROM products WHERE id IN ($inClause)");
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

    if (($p['status'] ?? 'active') !== 'active') {
        $cartProblems[] = '"' . $p['name'] . '" is no longer available.';
    } elseif ($qty > (int)$p['stock_quantity']) {
        $cartProblems[] = '"' . $p['name'] . '": ' . msgInsufficientStock($p['stock_quantity']);
    }

    $cartItems[] = [
        'id' => $p['id'],
        'name' => $p['name'],
        'price' => $p['price'],
        'quantity' => $qty,
        'subtotal' => $itemSubtotal
    ];
}
$subtotal = round($subtotal, 2);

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

$accountStmt = $db->prepare("SELECT id, status, email, address, street_address, region_code, region_name, province_code, province_name, city_code, city_name, barangay_code, barangay_name FROM users WHERE id = ? AND role = 'customer'");
$accountStmt->execute([(int)$_SESSION['user_id']]);
$account = $accountStmt->fetch();
if (!$account || $account['status'] !== 'active') {
    $_SESSION = [];
    session_regenerate_id(true);
    setFlash('error', 'Your account is not available. Please log in again or contact support.');
    header("Location: login.php", true, 303);
    exit;
}

$checkoutDiscounts = getCheckoutDiscounts((int)$account['id'], $subtotal);

$error = getFlash('error');
$errors = [];
$old = [];

$onlinePaymentAvailable = paymongoEnabled();
$allowedPaymentMethods = [PAYMENT_METHOD_COD];
if ($onlinePaymentAvailable) {
    $allowedPaymentMethods[] = PAYMENT_METHOD_ONLINE;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = new Validator($_POST);
    $customerName = $v->personName('customer_name');
    $phone = $v->phone('phone');
    $phAddress = validatePhAddress($v, $_POST);
    $address = $phAddress['full'];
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

    $isOnline = $paymentChoice === PAYMENT_METHOD_ONLINE;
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
        $customerId = (int)$account['id'];

        // Works out discount, tax and total. $lock re-reads the discount FOR UPDATE inside a transaction.
        $priceOrder = function ($lock) use ($selectedDiscount, $customerId, $subtotal, $taxRate, $shippingCost) {
            $pricing = ['discount_amount' => 0, 'discount_type' => 'None', 'discount_id' => null];
            if ($selectedDiscount !== null) {
                $current = fetchDiscountWithStatus($selectedDiscount['id'], $lock);
                $discountError = $current ? discountEligibilityError($current, countCompletedOrders($customerId), $subtotal) : MSG_DISCOUNT_UNAVAILABLE;
                if ($discountError !== '') {
                    throw new UserFacingException($discountError . ' Please review your discount and try again.', 409);
                }
                $pricing = [
                    'discount_amount' => calculateDiscountAmount($current, $subtotal),
                    'discount_type' => discountOrderLabel($current),
                    'discount_id' => (int)$current['id'],
                ];
            }
            $discountedSubtotal = $subtotal - $pricing['discount_amount'];
            $pricing['tax_amount'] = round($discountedSubtotal * ($taxRate / 100), 2);
            $pricing['total_amount'] = round($discountedSubtotal + $pricing['tax_amount'] + $shippingCost, 2);
            return $pricing;
        };

        try {
            if ($isOnline) {
                // No order yet: it is created only after PayMongo confirms the payment
                // (customer/payment_return.php or webhooks/paymongo.php).
                $pricing = $priceOrder(false);
                $checkoutUrl = paymongoStartCheckout($db, [
                    'customer_id' => $customerId,
                    'customer_name' => $customerName,
                    'email' => $account['email'],
                    'phone' => $phone,
                    'address' => $phAddress,
                    'items' => $cartItems,
                    'subtotal' => $subtotal,
                    'discount_id' => $pricing['discount_id'],
                    'discount_type' => $pricing['discount_type'],
                    'discount_amount' => $pricing['discount_amount'],
                    'shipping_cost' => $shippingCost,
                    'tax_amount' => $pricing['tax_amount'],
                    'total_amount' => $pricing['total_amount'],
                ]);
                logActivity($customerId, 'PAYMENT_STARTED', 'Started PayMongo payment of ₱' . number_format($pricing['total_amount'], 2));
                header('Location: ' . $checkoutUrl, true, 303);
                exit;
            }

            $db->beginTransaction();
            $pricing = $priceOrder(true);
            $created = createOrderRecord($db, [
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'phone' => $phone,
                'address' => $phAddress,
                'payment_method' => PAYMENT_METHOD_COD,
                'payment_status' => 'unpaid',
                'subtotal' => $subtotal,
                'discount_type' => $pricing['discount_type'],
                'discount_amount' => $pricing['discount_amount'],
                'discount_id' => $pricing['discount_id'],
                'shipping_cost' => $shippingCost,
                'tax_amount' => $pricing['tax_amount'],
                'total_amount' => $pricing['total_amount'],
                'status' => 'pending',
            ], $cartItems, true);
            $db->commit();
            $orderNum = $created['order_number'];

            $receiptEmailSent = false;
            try {
                require_once __DIR__ . '/../config/receipt_email.php';
                $receiptEmailSent = sendOrderReceiptEmail($orderNum, $customerId);
            } catch (Throwable $emailException) {
                error_log('Project Smiski receipt email failed for order ' . $orderNum . ' (' . get_class($emailException) . ').');
            }

            $discountNote = $pricing['discount_id'] !== null ? " with " . $pricing['discount_type'] . " (-₱" . number_format($pricing['discount_amount'], 2) . ")" : "";
            logActivity($customerId, 'ORDER_PLACED', "Order $orderNum placed for total amount ₱" . number_format($pricing['total_amount'], 2) . $discountNote);

            $_SESSION['cart'] = [];
            persistCart();
            $_SESSION['latest_order'] = [
                'order_number' => $orderNum,
                'total_amount' => $pricing['total_amount'],
                'payment_method' => PAYMENT_METHOD_COD,
                'receipt_email_sent' => $receiptEmailSent
            ];

            header("Location: success.php", true, 303);
            exit;

        } catch (PaymentGatewayException $e) {
            logAppError('PayMongo checkout could not start', $e);
            $error = "We couldn't start the online payment right now, so no order was placed. Please try again or choose Cash on Delivery.";
            http_response_code(502);
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $error = 'Your order was not placed. ' . safeErrorMessage($e, 'Order placement failed');
            http_response_code($e instanceof UserFacingException ? $e->getHttpStatus() : 500);
        }
    }
}

$selectedPayment = in_array($old['payment_method'] ?? '', $allowedPaymentMethods, true) ? $old['payment_method'] : PAYMENT_METHOD_COD;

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

    <form method="POST" action="checkout.php" id="checkoutForm">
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
                            <input type="radio" name="payment_method" value="<?= htmlspecialchars(PAYMENT_METHOD_COD) ?>" required <?= $selectedPayment === PAYMENT_METHOD_COD ? 'checked' : '' ?>>
                            <span class="po-icon"><i class="fa-solid fa-money-bill-wave"></i></span>
                            <span>
                                <b>Cash on Delivery (COD)</b>
                                <small>Pay in cash when your order arrives</small>
                            </span>
                        </label>

                        <?php if ($onlinePaymentAvailable): ?>
                            <?php
                            $onlineMethodNames = ['card' => 'card', 'gcash' => 'GCash', 'paymaya' => 'Maya', 'grab_pay' => 'GrabPay', 'qrph' => 'QR Ph', 'shopee_pay' => 'ShopeePay', 'billease' => 'BillEase'];
                            $onlineMethodList = array_values(array_filter(array_map(function ($type) use ($onlineMethodNames) {
                                return $onlineMethodNames[$type] ?? null;
                            }, paymongoConfig()['payment_method_types'])));
                            usort($onlineMethodList, function ($a, $b) { return ($a === 'card') <=> ($b === 'card'); });
                            $onlineMethodText = count($onlineMethodList) > 1
                                ? implode(', ', array_slice($onlineMethodList, 0, -1)) . ' or ' . end($onlineMethodList)
                                : ($onlineMethodList[0] ?? 'online');
                            ?>
                            <label class="smiski-subcard pay-option">
                                <input type="radio" name="payment_method" value="<?= htmlspecialchars(PAYMENT_METHOD_ONLINE) ?>" <?= $selectedPayment === PAYMENT_METHOD_ONLINE ? 'checked' : '' ?>>
                                <span class="po-icon"><i class="fa-solid fa-shield-halved"></i></span>
                                <span>
                                    <b>Pay online</b>
                                    <small>Pay with <?= htmlspecialchars($onlineMethodText) ?> through PayMongo's secure checkout</small>
                                </span>
                            </label>
                        <?php endif; ?>
                    </div>
                    <?= fieldError($errors, 'payment_method') ?>

                    <?php if ($onlinePaymentAvailable): ?>
                        <div id="onlinePaymentSection" class="pay-panel" style="display: none;">
                            <p class="muted" style="font-size:.88rem; margin: 0;">
                                <i class="fa-solid fa-lock" style="color: var(--glow-deep);"></i>
                                After you continue, you'll pay on PayMongo's secure page. Card details are entered there, never on this site.
                                Your order is placed only after the payment succeeds. If you cancel or the payment fails, no order is placed.
                            </p>
                            <?php if (!paymongoIsLive()): ?>
                                <small class="field-hint"><i class="fa-solid fa-flask"></i> Test mode: no real money is charged.</small>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </section>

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
                        <i class="fa-solid fa-bag-shopping"></i> <span id="placeOrderLabel">Confirm order / Place order</span>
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
function formatPeso(value) {
    return value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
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
    const grandTotal = discountedSub + tax + shippingCost;

    document.getElementById('displayDiscount').innerText = formatPeso(discount);
    document.getElementById('displayTax').innerText = formatPeso(tax);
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

function togglePaymentSections() {
    const online = document.getElementById('onlinePaymentSection');
    const submitLabel = document.getElementById('placeOrderLabel');
    let onlineChosen = false;
    document.querySelectorAll('input[name="payment_method"]').forEach(radio => {
        const parentLabel = radio.closest('.smiski-subcard');
        parentLabel.classList.toggle('active-payment', radio.checked);
        if (radio.checked && radio.value === <?= json_encode(PAYMENT_METHOD_ONLINE) ?>) onlineChosen = true;
    });
    if (online) online.style.display = onlineChosen ? 'block' : 'none';
    if (submitLabel) submitLabel.textContent = onlineChosen ? 'Continue to secure payment' : 'Confirm order / Place order';
}

document.querySelectorAll('input[name="payment_method"]').forEach(radio => {
    radio.addEventListener('change', togglePaymentSections);
});

document.addEventListener('DOMContentLoaded', () => {
    togglePaymentSections();
    calculateTotal();
});
</script>


<script src="../assets/js/ph-address.js"></script>
<?php 
if (file_exists('includes/footer.php')) {
    include 'includes/footer.php';
}
?>
