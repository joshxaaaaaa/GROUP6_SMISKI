<?php

function smisZoneFromText(string $text): ?string {
    $t = ' ' . trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text))) . ' ';
    $places = [
        'mindanao' => ['mindanao', 'davao', 'cagayan de oro', 'cdo', 'zamboanga', 'general santos', 'gensan', 'bukidnon', 'misamis', 'lanao', 'iligan', 'marawi',
            'cotabato', 'sultan kudarat', 'sarangani', 'surigao', 'agusan', 'butuan', 'dinagat', 'basilan', 'sulu', 'tawi tawi', 'maguindanao', 'camiguin',
            'dipolog', 'dapitan', 'pagadian', 'koronadal', 'tagum', 'mati', 'digos', 'caraga', 'soccsksargen', 'barmm', 'bangsamoro', 'ozamiz', 'valencia', 'kidapawan', 'samal'],
        'visayas' => ['visayas', 'visaya', 'cebu', 'mandaue', 'lapu lapu', 'talisay', 'bohol', 'tagbilaran', 'negros', 'bacolod', 'dumaguete', 'iloilo', 'capiz', 'aklan',
            'boracay', 'kalibo', 'antique', 'guimaras', 'leyte', 'tacloban', 'ormoc', 'samar', 'catbalogan', 'borongan', 'catarman', 'biliran', 'siquijor', 'silay', 'toledo', 'danao'],
        'luzon' => ['luzon', 'ncr', 'metro manila', 'manila', 'quezon city', 'qc', 'makati', 'taguig', 'pasig', 'mandaluyong', 'pasay', 'paranaque', 'las pinas',
            'muntinlupa', 'marikina', 'caloocan', 'valenzuela', 'malabon', 'navotas', 'san juan', 'pateros', 'cavite', 'laguna', 'batangas', 'rizal', 'antipolo',
            'quezon', 'lucena', 'bulacan', 'pampanga', 'angeles', 'tarlac', 'nueva ecija', 'zambales', 'olongapo', 'bataan', 'aurora', 'pangasinan', 'dagupan',
            'la union', 'ilocos', 'vigan', 'laoag', 'abra', 'benguet', 'baguio', 'ifugao', 'kalinga', 'apayao', 'mountain province', 'cagayan', 'tuguegarao',
            'isabela', 'nueva vizcaya', 'quirino', 'batanes', 'albay', 'legazpi', 'camarines', 'naga', 'sorsogon', 'catanduanes', 'masbate', 'bicol', 'mindoro',
            'marinduque', 'romblon', 'palawan', 'puerto princesa', 'calabarzon', 'mimaropa', 'cordillera', 'car', 'central luzon', 'cagayan valley', 'calamba',
            'santa rosa', 'lipa', 'imus', 'bacoor', 'dasmarinas', 'san pablo', 'cabanatuan', 'malolos', 'meycauayan', 'san fernando'],
    ];
    foreach ($places as $zone => $names) {
        foreach ($names as $name) {
            if (strpos($t, ' ' . $name . ' ') !== false) {
                return $zone;
            }
        }
    }
    return null;
}

function smisToolEstimateShipping(PDO $db, array $args, ?int $userId): array {
    $rates = getSmiskiShippingRates();
    $pieces = max(0, min(10000, (int)($args['single_figures'] ?? 0))) + 6 * max(0, min(1000, (int)($args['bundles'] ?? 0)));
    $source = 'the numbers given';
    if (!empty($args['use_my_cart']) || $pieces === 0) {
        $cart = is_array($_SESSION['cart'] ?? null) ? $_SESSION['cart'] : [];
        $ids = array_values(array_filter(array_map('intval', array_keys($cart))));
        if ($ids) {
            $stmt = $db->prepare('SELECT p.id, p.name, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            $items = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $items[] = $row + ['quantity' => (int)$cart[(int)$row['id']]];
            }
            $cartPieces = getSmiskiCartPieceCount($items);
            if ($cartPieces > 0 && (!empty($args['use_my_cart']) || $pieces === 0)) {
                $pieces = $cartPieces;
                $source = 'the items in the cart';
            }
        } elseif (!empty($args['use_my_cart'])) {
            $source = 'the cart, which is empty';
        }
    }

    $zone = null;
    $where = trim((string)($args['location'] ?? ''));
    if ($where !== '') {
        $zone = smisZoneFromText(mb_substr($where, 0, 120));
    }
    if ($zone === null && $userId !== null && (!empty($args['use_my_address']) || $where === '')) {
        $stmt = $db->prepare('SELECT region_code FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $zone = getSmiskiShippingZone((string)$stmt->fetchColumn());
        if ($zone !== null) {
            $where = 'the region saved in the profile';
        }
    }

    $delivery = 'Delivery time depends on the location, courier and weather. The store has no live courier tracking or guaranteed delivery date; follow the order status in Track Orders.';
    $payments = 'Payment: Cash on Delivery, e-wallet (GCash or Maya, with a receipt screenshot uploaded at checkout), or credit/debit card.';
    $tierName = ['base' => '1-3 pieces', 'medium' => '4-8 pieces', 'bulk' => '9 or more pieces'];

    if ($pieces < 1) {
        return [[
            'note' => 'No piece count was given and the cart is empty, so here is the full fee table.',
            'rates' => smisShippingRateText(),
            'counting' => 'Each single figure is 1 piece; each Bundle Series is 6 pieces.',
            'delivery' => $delivery,
            'payment' => $payments,
        ], null];
    }
    $tier = $pieces <= 3 ? 'base' : ($pieces <= 8 ? 'medium' : 'bulk');
    $result = [
        'pieces' => $pieces,
        'counted_from' => $source,
        'fee_bracket' => $tierName[$tier],
    ];
    if ($zone !== null) {
        $result['island_group'] = ucfirst($zone) . ($where !== '' ? ' (from ' . mb_substr($where, 0, 80) . ')' : '');
        $result['shipping_fee'] = smisPeso($rates[$tier][$zone]);
    } else {
        $result['location'] = $where === '' ? 'not given' : 'could not tell which island group "' . mb_substr($where, 0, 60) . '" is in';
        $result['shipping_fee_by_island_group'] = ['Luzon (including NCR)' => smisPeso($rates[$tier]['luzon']), 'Visayas' => smisPeso($rates[$tier]['visayas']), 'Mindanao' => smisPeso($rates[$tier]['mindanao'])];
    }
    $result['note'] = 'Shipping is added after VAT. Checkout shows the exact fee for the chosen address.';
    $result['delivery'] = $delivery;
    $result['payment'] = $payments;
    return [$result, null];
}

function smisToolMyCollection(PDO $db, int $userId): array {
    $mine = smisOwnedProducts($db, $userId);
    $index = smisSeriesIndex($db);
    $progress = [];
    $missingCards = [];
    foreach ($mine['series'] as $key => $_) {
        if (!isset($index[$key]) || !$index[$key]['singles']) {
            continue;
        }
        $have = [];
        $missing = [];
        foreach ($index[$key]['singles'] as $r) {
            if (isset($mine['owned'][(int)$r['id']])) {
                $have[] = (string)$r['name'];
            } else {
                $missing[] = (string)$r['name'] . ($r['purchasable'] ? '' : ' (' . smisStockLabel($r) . ')');
                if ($r['purchasable']) {
                    $missingCards[] = $r;
                }
            }
        }
        $progress[] = [
            'series' => $index[$key]['name'],
            'have' => count($have) . ' of ' . count($index[$key]['singles']),
            'missing' => $missing ?: 'complete',
        ];
    }

    $byId = [];
    foreach (smisCatalogue($db) as $r) {
        $byId[(int)$r['id']] = $r;
    }
    $dupes = [];
    foreach ($mine['owned'] as $id => $qty) {
        if ($qty > 1 && isset($byId[$id]) && !$byId[$id]['is_bundle']) {
            $dupes[] = (string)$byId[$id]['name'] . ' x' . $qty;
        }
    }

    $saved = [];
    $savedCards = [];
    foreach (getSavedProducts($userId) as $p) {
        $item = ['name' => (string)$p['name'], 'price' => smisPeso($p['price']), 'availability' => smisStockLabel($p)];
        if (isset($mine['owned'][(int)$p['id']])) {
            $item['already_ordered'] = true;
        } elseif (smisProductIsPurchasable($p) && isset($byId[(int)$p['id']])) {
            $savedCards[] = $byId[(int)$p['id']];
        }
        $saved[] = $item;
    }

    $result = [
        'series_progress' => $progress ?: 'No orders yet (cancelled orders are not counted).',
        'ordered_more_than_once' => $dupes ?: 'none',
        'saved_list' => $saved ? array_slice($saved, 0, 12) : 'The Saved List is empty. Products can be saved with the heart button.',
        'note' => 'Counts orders that are not cancelled, including ones still on the way. Figures bought elsewhere are not known.',
    ];
    $cards = array_slice(array_merge($missingCards, $savedCards), 0, SMIS_MAX_CARDS);
    return [$result, $cards ? array_map('smisProductCard', $cards) : null];
}

/** Safety net for the hand-off button when the model talks about the team but does not call offer_human_support. */
