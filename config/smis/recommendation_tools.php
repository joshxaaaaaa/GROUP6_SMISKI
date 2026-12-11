<?php

function smisShippingRateText(): string {
    $r = getSmiskiShippingRates();
    $line = function (array $t) {
        return 'Luzon (including NCR) ' . smisPeso($t['luzon']) . ', Visayas ' . smisPeso($t['visayas']) . ', Mindanao ' . smisPeso($t['mindanao']);
    };
    return 'For 1-3 pieces: ' . $line($r['base']) . '. For 4-8 pieces: ' . $line($r['medium']) . '. For 9 or more pieces: ' . $line($r['bulk']) . '.';
}

/** Vibe => [label, series keys in priority order]. Series keys come from smisSeriesKey(). */
function smisVibes(): array {
    return [
        'study_desk' => ['study or work desk', ['work', 'museum', '1', '2', 'living']],
        'work_office' => ['office', ['work', 'construction', 'museum']],
        'gift' => ['gift', ['birthday', 'sunday', 'living', 'hippers', 'bed']],
        'birthday' => ['birthday', ['birthday']],
        'relaxing' => ['relaxing, cosy mood', ['sunday', 'bed', 'living', 'bath']],
        'bedroom_night_glow' => ['bedroom or night-time glow', ['bed', '1', '4', 'dressing']],
        'bathroom' => ['bathroom shelf', ['bath', 'toilet']],
        'funny' => ['funny or gag gift', ['toilet', 'dressing', 'construction', '4']],
        'fitness' => ['gym or fitness', ['exercising']],
        'art' => ['art lover or bookshelf', ['museum']],
        'new_home' => ['new home or housewarming', ['moving', 'living']],
        'phone_or_wall' => ['hanging on a phone, wall or ledge', ['hippers']],
        'builder' => ['builders and engineers', ['construction']],
        'classic' => ['classic first SMISKI', ['1', '2', '3', '4']],
        'any' => ['anything', []],
    ];
}

function smisSeriesBlurbs(): array {
    return [
        'construction' => 'digging, bolts and site work',
        'birthday' => 'bouquets, presents and party poses',
        'sunday' => 'bubbles, paper airplanes and sunbathing for a lazy-weekend mood',
        'hippers' => 'made to hang onto phones, walls and small ledges',
        'moving' => 'boxes, ladders and room decor, fun for a new home',
        'exercising' => 'crunches, weights and aerobics',
        'dressing' => 'funny poses struggling with sweaters, pants and socks',
        'work' => 'computers, presentations and office tasks, a natural desk buddy',
        'museum' => 'poses inspired by classical art',
        'bed' => 'sleeping and reading, cosy on a nightstand where the glow shows at night',
        'living' => 'daydreaming, playing and relaxing at home',
        'bath' => 'shampooing, scrubbing and bathtub fun (display only, keep dry)',
        'toilet' => 'peek-a-boo restroom antics, a funny gag gift',
        '1' => 'the original hugging-knees and hiding poses',
        '2' => 'kneeling, daydreaming and pushing poses',
        '3' => 'handstands and bridging poses',
        '4' => 'sneaking and lazy poses',
    ];
}

function smisSeriesKey(string $name): string {
    $s = mb_strtolower($name);
    $s = preg_replace('/\b(smiski|bundle|series|set|the)\b/u', ' ', $s);
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function smisSeriesMatches(string $key, string $query): bool {
    $q = smisSeriesKey($query);
    if ($q === '') {
        return false;
    }
    return $key === $q || (mb_strlen($q) >= 3 && (strpos($key, $q) !== false || strpos($q, $key) !== false && mb_strlen($key) >= 3));
}

function smisIsSecretFigure(array $p): bool {
    return (bool)preg_match('/\bsecret\b/i', (string)$p['name'])
        || (bool)preg_match('/\bsecret\s+(figure|pose)\b/i', (string)($p['description'] ?? ''));
}

/** Every active product, with is_bundle, series_key and purchasable added. */
function smisCatalogue(PDO $db): array {
    static $rows = null;
    if ($rows === null) {
        $rows = $db->query(smisProductSelect() . ' ORDER BY p.id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $category = mb_strtolower(trim((string)($r['category_name'] ?? '')));
            $r['is_bundle'] = $category === 'bundle series' || stripos((string)$r['name'], 'bundle series') !== false;
            $r['series_key'] = smisSeriesKey($r['is_bundle'] ? (string)$r['name'] : (string)($r['category_name'] ?? ''));
            $r['purchasable'] = smisProductIsPurchasable($r);
        }
        unset($r);
    }
    return $rows;
}

/** Series key => ['name', 'singles' => rows, 'bundles' => rows]. */
function smisSeriesIndex(PDO $db): array {
    $series = [];
    foreach (smisCatalogue($db) as $r) {
        $key = $r['series_key'];
        if ($key === '') {
            continue;
        }
        if (!isset($series[$key])) {
            $series[$key] = ['name' => '', 'singles' => [], 'bundles' => []];
        }
        if ($r['is_bundle']) {
            $series[$key]['bundles'][] = $r;
        } else {
            $series[$key]['singles'][] = $r;
            $series[$key]['name'] = (string)$r['category_name'];
        }
    }
    foreach ($series as $key => &$s) {
        if ($s['name'] === '') {
            $s['name'] = trim(preg_replace('/\s*bundle\s+series\s*$/i', '', (string)$s['bundles'][0]['name']));
        }
    }
    unset($s);
    return $series;
}

/** Product ids the customer has in orders that are not cancelled, with bundles expanded to their poses. */
function smisOwnedProducts(PDO $db, int $userId): array {
    $stmt = $db->prepare("SELECT oi.product_id, SUM(oi.quantity) AS qty, MAX(o.status = 'delivered') AS delivered
                          FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id
                          WHERE o.customer_id = ? AND o.status <> 'cancelled'
                          GROUP BY oi.product_id");
    $stmt->execute([$userId]);
    $ordered = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ordered[(int)$row['product_id']] = ['qty' => (int)$row['qty'], 'delivered' => (bool)$row['delivered']];
    }
    $owned = [];
    $ownedSeries = [];
    $bySeries = smisSeriesIndex($db);
    foreach (smisCatalogue($db) as $r) {
        $id = (int)$r['id'];
        if (!isset($ordered[$id])) {
            continue;
        }
        $owned[$id] = ($owned[$id] ?? 0) + $ordered[$id]['qty'];
        if ($r['series_key'] !== '') {
            $ownedSeries[$r['series_key']] = true;
        }
        if ($r['is_bundle'] && isset($bySeries[$r['series_key']])) {
            foreach ($bySeries[$r['series_key']]['singles'] as $single) {
                $owned[(int)$single['id']] = ($owned[(int)$single['id']] ?? 0) + $ordered[$id]['qty'];
            }
        }
    }
    return ['ordered' => $ordered, 'owned' => $owned, 'series' => $ownedSeries];
}

function smisToolRecommend(PDO $db, array $args, ?int $userId): array {
    $vibes = smisVibes();
    $vibe = isset($vibes[(string)($args['vibe'] ?? '')]) ? (string)$args['vibe'] : 'any';
    [$vibeLabel, $vibeSeries] = $vibes[$vibe];
    $series = trim((string)($args['series'] ?? ''));
    $format = in_array($args['format'] ?? '', ['single', 'bundle'], true) ? $args['format'] : 'any';
    $min = isset($args['budget_min']) && is_numeric($args['budget_min']) ? max(0, (float)$args['budget_min']) : 0.0;
    $max = isset($args['budget_max']) && is_numeric($args['budget_max']) && (float)$args['budget_max'] > 0 ? (float)$args['budget_max'] : null;
    $limit = max(1, min(6, (int)($args['limit'] ?? 4)));
    $owned = (!empty($args['exclude_owned']) && $userId !== null) ? smisOwnedProducts($db, $userId) : null;
    $blurbs = smisSeriesBlurbs();

    $priority = array_flip($vibeSeries);
    $groups = [];
    $unavailable = 0;
    $skippedOwned = 0;
    foreach (smisCatalogue($db) as $r) {
        if ($series !== '' && !smisSeriesMatches($r['series_key'], $series)) {
            continue;
        }
        if ($series === '' && $vibeSeries && !isset($priority[$r['series_key']])) {
            continue;
        }
        if (($format === 'single' && $r['is_bundle']) || ($format === 'bundle' && !$r['is_bundle'])) {
            continue;
        }
        if ($format === 'any' && $r['is_bundle'] && $max === null && $series === '' && $vibe !== 'gift') {
            continue;
        }
        $price = (float)$r['price'];
        if ($price < $min || ($max !== null && $price > $max)) {
            continue;
        }
        if ($owned !== null && (isset($owned['owned'][(int)$r['id']]) || ($r['is_bundle'] && isset($owned['series'][$r['series_key']])))) {
            $skippedOwned++;
            continue;
        }
        if (!$r['purchasable']) {
            $unavailable++;
            continue;
        }
        $groups[($r['is_bundle'] ? 'b:' : 's:') . $r['series_key']][] = $r;
    }

    uksort($groups, function ($a, $b) use ($priority) {
        $bundleA = $a[0] === 'b';
        $bundleB = $b[0] === 'b';
        if ($bundleA !== $bundleB) {
            return $bundleA ? 1 : -1;
        }
        $pa = $priority[substr($a, 2)] ?? 99;
        $pb = $priority[substr($b, 2)] ?? 99;
        return $pa === $pb ? strcmp($a, $b) : $pa <=> $pb;
    });
    foreach ($groups as &$g) {
        usort($g, function ($x, $y) {
            $rx = (float)($x['avg_rating'] ?? 0);
            $ry = (float)($y['avg_rating'] ?? 0);
            return $rx === $ry ? ((int)$x['id'] <=> (int)$y['id']) : ($ry <=> $rx);
        });
    }
    unset($g);

    $picks = [];
    while (count($picks) < $limit && $groups) {
        foreach (array_keys($groups) as $k) {
            if (count($picks) >= $limit) {
                break;
            }
            $picks[] = array_shift($groups[$k]);
            if (!$groups[$k]) {
                unset($groups[$k]);
            }
        }
    }

    $out = [];
    foreach ($picks as $p) {
        $item = smisProductSummary($p, 120);
        $item['type'] = $p['is_bundle'] ? 'Bundle Series (complete set, counts as 6 pieces for shipping)' : 'single figure';
        if (isset($blurbs[$p['series_key']])) {
            $item['why'] = $blurbs[$p['series_key']];
        }
        $out[] = $item;
    }

    $result = [
        'looking_for' => $vibeLabel,
        'recommendations' => $out,
        'glow' => 'Every SMISKI figure glows in the dark after being charged by light.',
    ];
    if ($max !== null) {
        $cheapest = null;
        foreach (smisCatalogue($db) as $r) {
            if (!$r['is_bundle'] && $r['purchasable'] && ($cheapest === null || (float)$r['price'] < $cheapest)) {
                $cheapest = (float)$r['price'];
            }
        }
        if ($cheapest !== null && $cheapest > 0) {
            $result['budget_note'] = 'Single figures start at ' . smisPeso($cheapest) . ', so ' . smisPeso($max) . ' covers up to ' . (int)floor($max / $cheapest) . ' single figure(s). Prices exclude shipping (from ' . smisPeso(min(getSmiskiShippingRates()['base'])) . ') and VAT.';
        }
    }
    if ($skippedOwned) {
        $result['left_out_already_ordered'] = $skippedOwned;
    }
    if ($unavailable) {
        $result['left_out_unavailable'] = $unavailable;
    }
    if (!$out) {
        $result['note'] = 'Nothing available matches. Suggest a higher budget, another vibe or series, or list_categories.';
    }
    return [$result, array_map('smisProductCard', $picks)];
}

function smisToolSeriesGuide(PDO $db, array $args): array {
    $index = smisSeriesIndex($db);
    $query = trim((string)($args['series'] ?? ''));
    $blurbs = smisSeriesBlurbs();
    $about = [
        'single_vs_bundle' => 'A single figure is one pose you choose by name (no random blind box, so no surprise duplicates) and counts as 1 piece for shipping. A Bundle Series is the complete set of a series in one item and counts as 6 pieces for shipping.',
        'secret_figures' => 'Some SMISKI releases have a rare secret figure. Only poses marked as secret in this store\'s catalogue are listed here; for a secret figure that is not listed, ask the team.',
    ];

    $bundleInfo = function (array $s) {
        if (!$s['bundles']) {
            return null;
        }
        $b = $s['bundles'][0];
        $singlesTotal = array_sum(array_map(function ($r) { return (float)$r['price']; }, $s['singles']));
        $info = ['name' => (string)$b['name'], 'price' => smisPeso($b['price']), 'availability' => smisStockLabel($b)];
        if ($singlesTotal > 0) {
            $diff = $singlesTotal - (float)$b['price'];
            $info['vs_buying_each_pose'] = 'All ' . count($s['singles']) . ' poses bought one by one cost ' . smisPeso($singlesTotal)
                . ($diff > 0.009 ? ', so the bundle saves ' . smisPeso($diff) : ($diff < -0.009 ? ', so singles cost ' . smisPeso(-$diff) . ' less' : ', the same price as the bundle'));
        }
        return $info;
    };

    if ($query === '') {
        $list = [];
        foreach ($index as $key => $s) {
            if (!$s['singles'] && !$s['bundles']) {
                continue;
            }
            $secrets = array_values(array_filter($s['singles'], 'smisIsSecretFigure'));
            $prices = array_map(function ($r) { return (float)$r['price']; }, $s['singles']);
            $list[] = [
                'series' => $s['name'],
                'poses' => count($s['singles']),
                'price_each' => $prices ? smisPeso(min($prices)) . (max($prices) > min($prices) ? ' to ' . smisPeso(max($prices)) : '') : 'n/a',
                'poses_available_now' => count(array_filter($s['singles'], function ($r) { return $r['purchasable']; })),
                'secret_figures' => $secrets ? array_map(function ($r) { return (string)$r['name']; }, $secrets) : 'none marked',
                'bundle' => $s['bundles'] ? smisPeso($s['bundles'][0]['price']) : 'no bundle',
            ];
        }
        return [['series' => $list, 'about' => $about], null];
    }

    $found = null;
    foreach ($index as $key => $s) {
        if (smisSeriesMatches($key, $query) || smisSeriesMatches(smisSeriesKey($s['name']), $query)) {
            $found = $key;
            break;
        }
    }
    if ($found === null) {
        return [['error' => 'No series matches "' . mb_substr($query, 0, 60) . '".', 'available_series' => array_values(array_map(function ($s) { return $s['name']; }, $index))], null];
    }
    $s = $index[$found];
    $secrets = array_values(array_filter($s['singles'], 'smisIsSecretFigure'));
    $result = [
        'series' => $s['name'],
        'theme' => $blurbs[$found] ?? null,
        'poses_count' => count($s['singles']),
        'poses' => array_map(function ($r) {
            return ['name' => (string)$r['name'], 'price' => smisPeso($r['price']), 'availability' => smisStockLabel($r)] + (smisIsSecretFigure($r) ? ['secret' => true] : []);
        }, $s['singles']),
        'secret_figures' => $secrets ? array_map(function ($r) { return (string)$r['name']; }, $secrets) : 'None: no pose in this series is marked as a secret figure in this store\'s catalogue.',
        'bundle' => $bundleInfo($s) ?? 'No Bundle Series for this series.',
        'about' => $about,
    ];
    $cards = [];
    foreach ($s['bundles'] as $b) {
        $cards[] = $b;
    }
    foreach ($s['singles'] as $r) {
        if ($r['purchasable']) {
            $cards[] = $r;
        }
    }
    return [array_filter($result, function ($v) { return $v !== null; }), array_map('smisProductCard', array_slice($cards, 0, SMIS_MAX_CARDS))];
}
