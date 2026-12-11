<?php

function smisPeso($amount): string {
    return '₱' . number_format((float)$amount, 2);
}

function smisStockLabel(array $p): string {
    switch (smisProductAvailabilityState($p)) {
        case 'pre_order':
            return 'available for pre-order';
        case 'restocking':
            return 'restocking (cannot be ordered yet)';
        case 'out_of_stock':
            return 'out of stock';
        case 'low_stock':
            return 'low stock (only ' . (int)$p['stock_quantity'] . ' left)';
    }
    return 'in stock';
}

function smisPurchasableSql(): string {
    return "(p.availability_override = 'pre_order' OR (p.availability_override IS NULL AND p.stock_quantity > 0))";
}

function smisSafeImagePath($path): ?string {
    $path = (string)$path;
    return ($path !== '' && strpos($path, '..') === false && preg_match('#^[A-Za-z0-9_\-./ ]{1,255}$#', $path)) ? $path : null;
}

function smisProductCard(array $p): array {
    $preOrder = smisProductAvailabilityState($p) === 'pre_order';
    return [
        'id' => (int)$p['id'],
        'name' => (string)$p['name'],
        'price' => smisPeso($p['price']),
        'image' => smisSafeImagePath($p['image'] ?? ''),
        'in_stock' => smisProductIsPurchasable($p),
        'pre_order' => $preOrder,
        'stock' => $preOrder ? 'Pre-order' : ucfirst(smisStockLabel($p)),
    ];
}

function smisProductSummary(array $p, int $descLength): array {
    $desc = trim((string)($p['description'] ?? ''));
    $out = [
        'product_id' => (int)$p['id'],
        'name' => (string)$p['name'],
        'series' => (string)($p['category_name'] ?? ''),
        'price' => smisPeso($p['price']),
        'stock' => smisStockLabel($p),
        'description' => mb_strlen($desc) > $descLength ? mb_substr($desc, 0, $descLength) . '…' : $desc,
    ];
    if ((int)($p['review_count'] ?? 0) > 0) {
        $out['rating'] = round((float)$p['avg_rating'], 1) . ' out of 5 from ' . (int)$p['review_count'] . ' review(s)';
    }
    return $out;
}

function smisProductSelect(): string {
    return "SELECT p.id, p.name, p.description, p.price, p.stock_quantity, p.availability_override, p.status, p.image, p.created_at, c.name AS category_name,
                   COALESCE(r.review_count, 0) AS review_count, r.avg_rating
            FROM products p
            LEFT JOIN categories c ON c.id = p.category_id
            LEFT JOIN (SELECT product_id, COUNT(*) AS review_count, AVG(rating) AS avg_rating
                       FROM product_reviews WHERE status = 'approved' AND deleted_at IS NULL GROUP BY product_id) r
                   ON r.product_id = p.id
            WHERE p.status = 'active'";
}

function smisToolSearchProducts(PDO $db, array $args): array {
    $limit = max(1, min(8, (int)($args['limit'] ?? 5)));
    $where = [];
    $params = [];

    $words = [];
    $query = mb_strtolower(trim((string)($args['query'] ?? '')));
    if ($query !== '') {
        $stop = ['smiski', 'the', 'and', 'for', 'with', 'figure', 'figures', 'product', 'products', 'series', 'ng', 'mga', 'yung', 'na'];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $query) as $w) {
            if (mb_strlen($w) >= 2 && !in_array($w, $stop, true)) {
                $words[] = $w;
            }
        }
        $words = array_slice(array_unique($words), 0, 5);
    }
    $category = trim((string)($args['category'] ?? ''));
    if ($category !== '') {
        $where[] = 'c.name LIKE ?';
        $params[] = '%' . addcslashes(mb_substr($category, 0, 100), '%_\\') . '%';
    }
    if (isset($args['min_price']) && is_numeric($args['min_price'])) {
        $where[] = 'p.price >= ?';
        $params[] = (float)$args['min_price'];
    }
    if (isset($args['max_price']) && is_numeric($args['max_price']) && (float)$args['max_price'] > 0) {
        $where[] = 'p.price <= ?';
        $params[] = (float)$args['max_price'];
    }
    if (!empty($args['in_stock_only'])) {
        $where[] = smisPurchasableSql();
    }
    $orderBy = [
        'price_low_high' => 'p.price ASC, p.id ASC',
        'price_high_low' => 'p.price DESC, p.id ASC',
        'newest' => 'p.created_at DESC, p.id DESC',
        'top_rated' => 'r.avg_rating IS NULL, r.avg_rating DESC, review_count DESC, p.id ASC',
    ][(string)($args['sort'] ?? '')] ?? smisPurchasableSql() . ' DESC, p.id ASC';

    $run = function (string $joiner) use ($db, $words, $where, $params, $orderBy, $limit) {
        $w = $where;
        $p = $params;
        if ($words) {
            $wordSql = [];
            foreach ($words as $word) {
                $wordSql[] = '(p.name LIKE ? OR p.description LIKE ? OR c.name LIKE ?)';
                $like = '%' . addcslashes($word, '%_\\') . '%';
                array_push($p, $like, $like, $like);
            }
            $w[] = '(' . implode(' ' . $joiner . ' ', $wordSql) . ')';
        }
        $sql = smisProductSelect() . ($w ? ' AND ' . implode(' AND ', $w) : '');
        $count = $db->prepare('SELECT COUNT(*) FROM (' . $sql . ') x');
        $count->execute($p);
        $stmt = $db->prepare($sql . ' ORDER BY ' . $orderBy . ' LIMIT ' . $limit);
        $stmt->execute($p);
        return [(int)$count->fetchColumn(), $stmt->fetchAll(PDO::FETCH_ASSOC)];
    };

    [$total, $rows] = $run('AND');
    $loose = false;
    if (!$rows && count($words) > 1) {
        [$total, $rows] = $run('OR');
        $loose = true;
    }

    $result = [
        'total_matches' => $total,
        'showing' => count($rows),
        'products' => array_map(function ($r) { return smisProductSummary($r, 160); }, $rows),
    ];
    if ($loose) {
        $result['note'] = 'No product matched all keywords; these match some of them.';
    }
    if (!$rows) {
        $result['note'] = 'No matching products. Try other keywords, or list_categories.';
    }
    return [$result, array_map('smisProductCard', $rows)];
}

function smisToolGetProductDetails(PDO $db, array $args): array {
    $row = false;
    if (!empty($args['product_id']) && (int)$args['product_id'] > 0) {
        $stmt = $db->prepare(smisProductSelect() . ' AND p.id = ?');
        $stmt->execute([(int)$args['product_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row && trim((string)($args['name'] ?? '')) !== '') {
        $stmt = $db->prepare(smisProductSelect() . ' AND p.name LIKE ? ORDER BY CHAR_LENGTH(p.name) ASC LIMIT 1');
        $stmt->execute(['%' . addcslashes(mb_substr(trim((string)$args['name']), 0, 150), '%_\\') . '%']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row) {
        return [['error' => 'Product not found or no longer available.'], []];
    }
    return [['product' => smisProductSummary($row, 600)], [smisProductCard($row)]];
}

function smisToolListCategories(PDO $db): array {
    $rows = $db->query("SELECT c.name, COUNT(p.id) AS product_count, SUM(p.stock_quantity > 0) AS in_stock
                        FROM categories c
                        INNER JOIN products p ON p.category_id = c.id AND p.status = 'active'
                        WHERE c.status = 'active'
                        GROUP BY c.id, c.name ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC);
    $list = array_map(function ($r) {
        return ['series' => $r['name'], 'products' => (int)$r['product_count'], 'in_stock' => (int)$r['in_stock']];
    }, $rows);
    return [['categories' => $list ?: 'No categories found.'], null];
}

function smisStoreSettings(PDO $db): array {
    $settings = ['tax_rate' => 12.0];
    foreach ($db->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key = 'tax_rate'") as $row) {
        $settings[$row['setting_key']] = (float)$row['setting_value'];
    }
    return $settings;
}

function smisToolStoreInfo(PDO $db, array $args): array {
    $topic = (string)($args['topic'] ?? 'all');
    $s = smisStoreSettings($db);
    $info = [];

    if (in_array($topic, ['shipping', 'all'], true)) {
        $info['shipping'] = 'Shipping is based on the number of individual figures; each Bundle Series item counts as 6 pieces. ' . smisShippingRateText() . ' Shipping is added after VAT and is not taxed. The checkout fee updates for the selected delivery region and cart quantity. Delivery time depends on location, courier and weather; the store has no live courier tracking or guaranteed delivery dates. Order status can be followed in My Profile > Track Orders: Placed (received), Processing (being prepared), Shipped (on the way), Delivered, or Cancelled.';
    }
    if (in_array($topic, ['payment', 'all'], true)) {
        $info['payment'] = [
            'methods' => [
                'Cash on Delivery (COD): pay the courier in cash when the order arrives. Afterwards press "Received and Paid" on the order in Track Orders; the store then verifies the COD payment.',
                'E-Wallet / GCash / Maya: send the exact total to the store account shown at checkout, then upload a screenshot of the transaction receipt before placing the order (JPG, PNG, WEBP, HEIC and similar images, up to 5 MB). The order is created right away and the payment shows "Awaiting approval" until the team checks the receipt by hand.',
                'Credit / Debit Card (Visa or Mastercard): the card details are entered on the checkout page and the payment is marked Paid when the order is placed.',
            ],
            'receipt_tips' => 'Use a clear screenshot that shows the amount, date and reference number. Once uploaded there is no need to send it again; the receipt cannot be replaced from the site, so for a wrong upload contact the team with the order number.',
            'verification' => 'When the team approves an e-wallet receipt, the payment becomes Paid and the order moves to Processing. If the receipt cannot be verified, the payment is Rejected and the order is cancelled (the items go back to stock); the customer can place a new order or contact the team. A rejected COD payment report can be reported again from Track Orders.',
            'changing_method' => 'The payment method cannot be changed after the order is placed. While the order is still Placed, the customer can cancel it and order again with another method.',
            'note' => 'Payment details are entered only on the checkout page, never in this chat.',
        ];
    }
    if (in_array($topic, ['tax', 'all'], true)) {
        $info['tax'] = rtrim(rtrim(number_format($s['tax_rate'], 2), '0'), '.') . '% VAT is added to the subtotal after any discount. Total = subtotal - discount + VAT + shipping fee.';
    }
    if (in_array($topic, ['discounts', 'all'], true)) {
        $today = todayDate();
        $stmt = $db->prepare("SELECT name, description, discount_type, discount_value, min_purchase, min_completed_orders
                              FROM discounts WHERE is_active = 1 AND (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?)
                              ORDER BY name LIMIT 10");
        $stmt->execute([$today, $today]);
        $list = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $item = ['name' => $d['name'], 'value' => discountValueLabel($d)];
            if (trim((string)$d['description']) !== '') {
                $item['details'] = mb_substr((string)$d['description'], 0, 200);
            }
            if ((float)$d['min_purchase'] > 0) {
                $item['minimum_purchase'] = smisPeso($d['min_purchase']);
            }
            if ((int)$d['min_completed_orders'] > 0) {
                $item['needs_completed_orders'] = (int)$d['min_completed_orders'];
            }
            $list[] = $item;
        }
        $info['discounts'] = [
            'current' => $list ?: 'No discounts are running right now.',
            'how_it_works' => 'Discounts the customer qualifies for are listed at checkout, where they can pick one per order. Some need a minimum purchase or a number of completed (delivered) orders. The discount comes off the subtotal before VAT. Discounts cannot be added after an order is placed. SMIS cannot apply or promise discounts.',
        ];
    }
    if (in_array($topic, ['cancellation', 'all'], true)) {
        $info['cancellation'] = [
            'self_service' => 'An order can be cancelled by the customer only while its status is Placed: open it in Track Orders and press "Cancel order". This cannot be undone.',
            'after_placed' => 'Once an order is Processing, Shipped or Delivered it cannot be cancelled on the site. The customer can ask the team (Talk to a person or Contact Us) with the order number; the team decides case by case.',
            'changing_details' => 'Items, delivery address, phone and payment method cannot be edited on a placed order. Changing the address in Profile Settings only affects future orders. For a change, contact the team quickly with the order number, before the order ships; if it is still Placed, cancelling and ordering again is fastest.',
            'follow_ups' => 'For a follow-up on an order, use Talk to a person (signed in) or Contact Us with the order number. Replies appear in My Profile > My Messages.',
            'refunds' => 'Refunds are not automatic. The team reviews each request; SMIS cannot promise or issue refunds.',
        ];
    }
    if (in_array($topic, ['returns', 'all'], true)) {
        $info['returns'] = 'There is no automatic return or refund process. For a wrong, missing or damaged item, contact the team (Contact Us or the "Talk to a person" button) with the order number, photos and details; the team reviews requests under Philippine consumer-protection rules. Do not promise a refund.';
    }
    if (in_array($topic, ['care', 'all'], true)) {
        $info['care'] = [
            'charging_the_glow' => 'SMISKI figures glow after soaking up light. Leave them under a bright lamp, LED light or indirect daylight for about 10 to 30 minutes, then turn the lights off. The glow is brightest at first and fades gradually; charge again anytime. Brighter light charges faster.',
            'sun_and_heat' => 'Avoid leaving figures in direct sunlight for long or near heat (car dashboards, windows, appliances): it can fade or yellow the colour and warp the vinyl.',
            'moisture' => 'Keep them dry. They are display figures, not bath toys, even the Bath Series: avoid wet shelves and steam.',
            'cleaning' => 'Dust with a soft dry brush or microfibre cloth. For marks, use a cloth slightly damp with plain water and dry right away. Do not use alcohol, solvents or harsh cleaners, and do not soak them.',
            'handling' => 'Small figures and parts are not suitable for young children. Smiski Hippers are made to hang on edges; place them gently so they do not fall.',
        ];
    }
    if (in_array($topic, ['ordering', 'all'], true)) {
        $info['ordering'] = 'Add products to the cart, then check out. Checkout needs a customer account with a verified email. At checkout the customer confirms the delivery address, picks a discount if eligible, and chooses a payment method. A confirmation and receipt are emailed, and the order appears in Track Orders. Products can also be saved to a Saved List with the heart button.';
    }
    if (in_array($topic, ['account', 'all'], true)) {
        $info['account'] = 'Sign up with name, email and password; a code is emailed to verify the account. Forgot password? Use "Forgot password" on the login page to get a reset code by email. Delivery address and phone can be updated in My Profile > Profile Settings.';
    }
    if (in_array($topic, ['contact', 'all'], true)) {
        $info['contact'] = 'Use the Contact Us button at the top of the site, or the "Talk to a person" button in this chat (for signed-in customers). Replies from the team appear in My Profile > My Messages.';
    }
    if (!$info) {
        $info['error'] = 'Unknown topic.';
    }
    return [$info, null];
}
