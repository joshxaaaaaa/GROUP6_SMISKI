<?php

function smisToolDeclarations(bool $signedIn): array {
    $tools = [
        [
            'name' => 'search_products',
            'description' => 'Search the active products in the store catalogue. Use it for any question about which products exist, prices, stock or recommendations.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Keywords to match in the product name, description or series, e.g. "bath", "birthday", "glow". Leave empty to browse.'],
                    'category' => ['type' => 'string', 'description' => 'Exact or partial series/category name, e.g. "Bath Series".'],
                    'min_price' => ['type' => 'number', 'description' => 'Minimum price in pesos.'],
                    'max_price' => ['type' => 'number', 'description' => 'Maximum price in pesos.'],
                    'in_stock_only' => ['type' => 'boolean', 'description' => 'Only return products that are in stock.'],
                    'sort' => ['type' => 'string', 'enum' => ['relevance', 'price_low_high', 'price_high_low', 'newest', 'top_rated'], 'description' => 'Sort order.'],
                    'limit' => ['type' => 'integer', 'description' => 'How many products to return, 1 to 8. Default 5.'],
                ],
            ],
        ],
        [
            'name' => 'get_product_details',
            'description' => 'Full details of one product: description, series, price, stock and rating.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'product_id' => ['type' => 'integer', 'description' => 'Product id from search_products.'],
                    'name' => ['type' => 'string', 'description' => 'Product name, if the id is not known.'],
                ],
            ],
        ],
        [
            'name' => 'list_categories',
            'description' => 'List the product series/categories with how many products each has.',
        ],
        [
            'name' => 'recommend_products',
            'description' => 'Recommend in-stock or pre-order figures by vibe or placement, series and budget. Use it for "what should I get", gift ideas, desk buddies, budget picks and similar questions.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'vibe' => ['type' => 'string', 'enum' => array_keys(smisVibes()), 'description' => 'Mood, placement or occasion. Use "any" for budget-only questions.'],
                    'series' => ['type' => 'string', 'description' => 'Optional series name, e.g. "Bath" or "Series 3".'],
                    'budget_max' => ['type' => 'number', 'description' => 'Most the customer wants to spend per item, in pesos.'],
                    'budget_min' => ['type' => 'number', 'description' => 'Least per item, in pesos.'],
                    'format' => ['type' => 'string', 'enum' => ['single', 'bundle', 'any'], 'description' => 'single = one pose, bundle = complete set of a series. Default any.'],
                    'exclude_owned' => ['type' => 'boolean', 'description' => 'Signed-in customers only: leave out poses and bundles they already ordered.'],
                    'limit' => ['type' => 'integer', 'description' => 'How many picks, 1 to 6. Default 4.'],
                ],
            ],
        ],
        [
            'name' => 'get_series_guide',
            'description' => 'Series and pose guide: how many poses each series has, the pose names, which poses are marked as secret figures, and how a single figure compares with the Bundle Series (complete set) of that series. Leave series empty for an overview of all series.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'series' => ['type' => 'string', 'description' => 'Series name, e.g. "Bed Series", "Hippers" or "Series 1". Empty for all series.'],
                ],
            ],
        ],
        [
            'name' => 'estimate_shipping',
            'description' => 'Estimate the shipping fee from the number of pieces and the delivery location in the Philippines. Each Bundle Series counts as 6 pieces.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'single_figures' => ['type' => 'integer', 'description' => 'Number of single figures.'],
                    'bundles' => ['type' => 'integer', 'description' => 'Number of Bundle Series items.'],
                    'location' => ['type' => 'string', 'description' => 'City, province, region or island group, e.g. "Cebu City", "Davao", "Metro Manila", "Visayas".'],
                    'use_my_cart' => ['type' => 'boolean', 'description' => "Count the pieces in the visitor's current cart."],
                    'use_my_address' => ['type' => 'boolean', 'description' => "Signed-in customers only: use the delivery region saved in their profile."],
                ],
            ],
        ],
        [
            'name' => 'get_store_info',
            'description' => 'Store policies and facts: shipping and delivery, payment methods and receipt upload, payment verification, VAT, current discounts, cancellation and order changes, returns, how ordering works, accounts, contacting the team, and care and glow tips.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'topic' => ['type' => 'string', 'enum' => ['shipping', 'payment', 'tax', 'discounts', 'cancellation', 'returns', 'ordering', 'account', 'contact', 'care', 'all']],
                ],
                'required' => ['topic'],
            ],
        ],
        [
            'name' => 'offer_human_support',
            'description' => 'Show the customer a "Talk to a person" button so the store team can help. Use it when the customer asks for a person or the issue needs the team.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'reason' => ['type' => 'string', 'enum' => ['asked_for_person', 'order_change', 'cancellation', 'payment_problem', 'damaged_or_missing', 'refund', 'account', 'other']],
                ],
                'required' => ['reason'],
            ],
        ],
    ];
    if ($signedIn) {
        $tools[] = [
            'name' => 'get_my_collection',
            'description' => "The signed-in customer's collection from their orders that are not cancelled (including ones still on the way): poses they have per series, poses still missing, poses ordered more than once, and their Saved List with availability.",
        ];
        $tools[] = [
            'name' => 'get_my_recent_orders',
            'description' => "The signed-in customer's most recent orders with status, payment and total.",
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'How many orders, 1 to 5. Default 3.'],
                ],
            ],
        ];
        $tools[] = [
            'name' => 'get_order_details',
            'description' => "Full details of one of the signed-in customer's orders, by order number (e.g. ORD-20261204-0123).",
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'order_number' => ['type' => 'string'],
                ],
                'required' => ['order_number'],
            ],
        ];
    }
    return $tools;
}
