<?php

function smisNeedsHuman(string $message, string $reply): bool {
    $m = mb_strtolower($message);
    $asks = '/\b(refunds?|broken|damaged?|defective|cracked|missing (item|figure|piece)s?|wrong (item|figure|order|product)|never (arrived|came)|not (received|delivered)|charged twice|double charged|complain(t)?|scam|talk to (a |an )?(person|human|agent|staff|someone|admin)|real person|customer service|live agent|sira|basag|kulang|ibalik ang pera|makausap)\b/u';
    if (preg_match($asks, $m)) {
        return true;
    }
    return (bool)preg_match('/\b(connect you (with|to)|talk to a person|hand (this|you) (over|off)|pass (this|you) (on|to)|reach (out to )?our team)\b/i', $reply);
}

function smisToolHumanSupport(?int $userId): array {
    return [[
        'shown' => $userId !== null
            ? 'A "Talk to a person" button is shown under this reply. The customer can add a note; the team gets this chat and replies in My Profile > My Messages.'
            : 'A "Talk to a person" button is shown under this reply. For guests it opens the Contact Us form; logged-in customers can send this chat to the team directly.',
        'tip' => 'Ask the customer to include the order number and details (photos for damaged items) in their note.',
    ], null];
}

function smisRunTool(PDO $db, string $name, array $args, ?int $userId): array {
    try {
        switch ($name) {
            case 'search_products':
                return smisToolSearchProducts($db, $args);
            case 'get_product_details':
                return smisToolGetProductDetails($db, $args);
            case 'list_categories':
                return smisToolListCategories($db);
            case 'get_store_info':
                return smisToolStoreInfo($db, $args);
            case 'recommend_products':
                return smisToolRecommend($db, $args, $userId);
            case 'get_series_guide':
                return smisToolSeriesGuide($db, $args);
            case 'estimate_shipping':
                return smisToolEstimateShipping($db, $args, $userId);
            case 'offer_human_support':
                return smisToolHumanSupport($userId);
            case 'get_my_collection':
                if ($userId === null) {
                    return [['error' => 'The visitor is not signed in. Ask them to log in to see their collection and Saved List.'], null];
                }
                return smisToolMyCollection($db, $userId);
            case 'get_my_recent_orders':
            case 'get_order_details':
                if ($userId === null) {
                    return [['error' => 'The visitor is not signed in. Ask them to log in to check their orders.'], null];
                }
                return $name === 'get_my_recent_orders' ? smisToolRecentOrders($db, $userId, $args) : smisToolOrderDetails($db, $userId, $args);
        }
        return [['error' => 'Unknown tool.'], null];
    } catch (Throwable $e) {
        logAppError('SMIS tool ' . $name . ' failed', $e);
        return [['error' => 'The store data could not be loaded right now.'], null];
    }
}
