<?php

function smisGenerateReply(PDO $db, array $history, string $message, ?int $userId): array {
    $contents = $history;
    $contents[] = ['role' => 'user', 'parts' => [['text' => $message]]];
    $system = smisSystemInstruction($userId !== null);
    $declarations = smisToolDeclarations($userId !== null);

    $used = [];
    $cards = [];
    $orderTool = false;
    $orderNumbers = [];
    $handoff = false;
    $topics = [];
    $promptTokens = 0;
    $outputTokens = 0;
    $finish = '';
    $deadline = microtime(true) + SMIS_REPLY_DEADLINE_SECONDS;

    for ($round = 0; $round <= SMIS_MAX_TOOL_ROUNDS; $round++) {
        $remaining = (int)floor($deadline - microtime(true));
        if ($remaining < 4) {
            if ($round === 0) {
                throw new GeminiException('SMIS reply deadline reached', 408);
            }
            $finish = 'DEADLINE';
            break;
        }
        $mode = ($round < SMIS_MAX_TOOL_ROUNDS && $remaining > 12) ? 'AUTO' : 'NONE';
        try {
            $response = geminiGenerateContent($contents, $system, $declarations, $mode, $remaining);
        } catch (GeminiException $e) {
            $retryLeft = (int)floor($deadline - microtime(true)) - 1;
            if (!in_array($e->httpStatus, [500, 502, 503, 504], true) || !empty($retried) || $retryLeft < 6) {
                throw $e;
            }
            $retried = true;
            usleep(800000);
            $response = geminiGenerateContent($contents, $system, $declarations, $mode, $retryLeft);
        }
        $promptTokens += (int)($response['usageMetadata']['promptTokenCount'] ?? 0);
        $outputTokens += (int)($response['usageMetadata']['candidatesTokenCount'] ?? 0) + (int)($response['usageMetadata']['thoughtsTokenCount'] ?? 0);

        $candidate = $response['candidates'][0] ?? null;
        if (!empty($response['promptFeedback']['blockReason']) || !is_array($candidate)) {
            $finish = 'BLOCKED';
            break;
        }
        $finish = (string)($candidate['finishReason'] ?? '');
        $parts = $candidate['content']['parts'] ?? [];
        $calls = array_values(array_filter($parts, function ($p) { return isset($p['functionCall']['name']); }));

        if ($calls) {
            $modelTurn = $candidate['content'];
            $modelTurn['role'] = 'model';
            foreach ($modelTurn['parts'] as &$part) {
                if (isset($part['functionCall']) && array_key_exists('args', $part['functionCall']) && $part['functionCall']['args'] === []) {
                    $part['functionCall']['args'] = new stdClass();
                }
            }
            unset($part);
            $contents[] = $modelTurn;

            $responses = [];
            foreach (array_slice($calls, 0, 5) as $call) {
                $name = (string)$call['functionCall']['name'];
                $args = is_array($call['functionCall']['args'] ?? null) ? $call['functionCall']['args'] : [];
                [$result, $toolCards] = smisRunTool($db, $name, $args, $userId);
                $used[] = $name;
                if ($toolCards !== null) {
                    $cards = $toolCards;
                }
                if ($name === 'get_my_recent_orders' || $name === 'get_order_details') {
                    $orderTool = true;
                    if (isset($result['order']['order_number'])) {
                        $orderNumbers[] = (string)$result['order']['order_number'];
                    } elseif (isset($result['orders']) && count($result['orders']) === 1) {
                        $orderNumbers[] = (string)$result['orders'][0]['order_number'];
                    }
                }
                if ($name === 'offer_human_support') {
                    $handoff = true;
                }
                if ($name === 'get_store_info' && isset($args['topic'])) {
                    $topics[] = (string)$args['topic'];
                }
                $part = ['functionResponse' => ['name' => $name, 'response' => $result ?: ['result' => 'none']]];
                if (isset($call['functionCall']['id'])) {
                    $part['functionResponse']['id'] = $call['functionCall']['id'];
                }
                $responses[] = $part;
            }
            $contents[] = ['role' => 'user', 'parts' => $responses];
            continue;
        }

        $text = '';
        foreach ($parts as $p) {
            if (isset($p['text']) && empty($p['thought'])) {
                $text .= $p['text'];
            }
        }
        $text = trim($text);
        if ($text !== '') {
            if (mb_strlen($text) > SMIS_MAX_REPLY_LENGTH) {
                $text = rtrim(mb_substr($text, 0, SMIS_MAX_REPLY_LENGTH)) . '…';
            }
            if (!$handoff && smisNeedsHuman($message, $text)) {
                $handoff = true;
            }
            $links = [];
            if ($orderTool) {
                $orderNumbers = array_values(array_unique($orderNumbers));
                $links[] = ['label' => 'Open Track Orders', 'href' => count($orderNumbers) === 1 && preg_match('/^[A-Z0-9\-]{3,50}$/', $orderNumbers[0])
                    ? 'orders.php?order_number=' . $orderNumbers[0]
                    : 'orders.php'];
            }
            return [
                'text' => $text,
                'cards' => array_slice($cards, 0, SMIS_MAX_CARDS),
                'links' => $links,
                'actions' => $handoff ? ['handoff'] : [],
                'suggestions' => $handoff ? [] : smisFollowUpSuggestions($used, $topics, $userId !== null),
                'tools' => $used,
                'prompt_tokens' => $promptTokens,
                'output_tokens' => $outputTokens,
            ];
        }
        break;
    }

    $blocked = in_array($finish, ['BLOCKED', 'SAFETY', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'RECITATION'], true);
    if (!$blocked) {
        logAppError('SMIS got no answer from Gemini (finishReason ' . ($finish ?: 'none') . ')');
    }
    if ($blocked) {
        $fallback = SMIS_MSG_BLOCKED;
    } elseif ($finish === 'DEADLINE') {
        $fallback = SMIS_MSG_SLOW;
    } else {
        $fallback = "Sorry, I got a bit tangled up there. Could you ask that again in a different way?";
    }
    return [
        'text' => $fallback,
        'cards' => [],
        'links' => [],
        'actions' => [],
        'suggestions' => [],
        'tools' => $used,
        'prompt_tokens' => $promptTokens,
        'output_tokens' => $outputTokens,
    ];
}

/** Quick prompt chips: key => [label, question sent to SMIS, needs sign-in]. */
function smisPromptChips(): array {
    return [
        'budget' => ['Budget picks under ₱1,000', 'Recommend Smiski figures under ₱1,000.', false],
        'desk' => ['Desk buddy ideas', 'Which Smiski would be good for my study desk?', false],
        'gift' => ['Gift ideas', 'Can you suggest a Smiski gift?', false],
        'shipping' => ['Shipping fees', 'How much is shipping to my area?', false],
        'cart_shipping' => ['Shipping for my cart', 'How much is shipping for the items in my cart?', false],
        'order' => ["Where's my order?", 'What is the status of my latest order, and what does it mean?', true],
        'payment' => ['Payment & receipts', 'What payment options do you have, and how does receipt upload work?', false],
        'cancel' => ['Cancel or change order', 'Can I cancel or change my order?', false],
        'series' => ['Series & secret figures', 'How many poses are in each series, and which have secret figures?', false],
        'bundle' => ['Single vs bundle', 'What is the difference between a single figure and a Bundle Series?', false],
        'care' => ['Glow & care tips', 'How do I charge the glow and take care of my Smiski?', false],
        'dupes' => ['Avoid duplicates', 'Which poses am I missing, so I can avoid duplicates?', true],
        'discounts' => ['Discounts', 'Are there any discounts right now?', false],
    ];
}

function smisChipList(array $keys, bool $signedIn): array {
    $all = smisPromptChips();
    $out = [];
    foreach ($keys as $key) {
        if (isset($all[$key]) && ($signedIn || !$all[$key][2])) {
            $out[] = ['label' => $all[$key][0], 'ask' => $all[$key][1]];
        }
    }
    return $out;
}

function smisStarterChips(bool $signedIn): array {
    return smisChipList($signedIn
        ? ['budget', 'desk', 'shipping', 'order', 'series', 'care', 'dupes', 'payment']
        : ['budget', 'desk', 'gift', 'shipping', 'payment', 'series', 'care'], $signedIn);
}

function smisFollowUpSuggestions(array $tools, array $topics, bool $signedIn): array {
    $byTool = [
        'recommend_products' => ['bundle', 'cart_shipping', 'care'],
        'search_products' => ['budget', 'cart_shipping', 'series'],
        'get_product_details' => ['series', 'cart_shipping', 'care'],
        'list_categories' => ['series', 'desk', 'budget'],
        'get_series_guide' => ['dupes', 'budget', 'care'],
        'estimate_shipping' => ['payment', 'discounts', 'budget'],
        'get_my_collection' => ['series', 'cart_shipping', 'budget'],
        'get_my_recent_orders' => ['cancel', 'payment'],
        'get_order_details' => ['cancel', 'payment'],
        'offer_human_support' => [],
    ];
    $byTopic = [
        'care' => ['desk', 'series'],
        'payment' => ['shipping', 'cancel', 'discounts'],
        'shipping' => ['payment', 'budget'],
        'discounts' => ['budget', 'payment'],
        'cancellation' => ['order', 'payment'],
    ];
    $keys = null;
    foreach (array_reverse($tools) as $tool) {
        if ($tool === 'get_store_info') {
            $topic = end($topics) ?: '';
            if (isset($byTopic[$topic])) {
                $keys = $byTopic[$topic];
                break;
            }
            continue;
        }
        if (isset($byTool[$tool])) {
            $keys = $byTool[$tool];
            break;
        }
    }
    if ($keys === null) {
        $keys = ['budget', 'shipping', $signedIn ? 'order' : 'series'];
    }
    return array_slice(smisChipList($keys, $signedIn), 0, 3);
}

function smisHandOff(PDO $db, array $conversation, int $userId, string $note): int {
    $stmt = $db->prepare('SELECT full_name, email FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        throw new SmisException(MSG_UNAUTHORIZED);
    }
    if (isMessageRateLimited($user['email'])) {
        throw new SmisException(MSG_RATE_LIMITED);
    }

    $lines = [];
    foreach (smisTranscript($db, (int)$conversation['id'], 12) as $m) {
        if (!(int)$m['is_error']) {
            $lines[] = ($m['role'] === 'user' ? 'Customer: ' : 'SMIS: ') . preg_replace('/\s+/', ' ', $m['content']);
        }
    }
    $transcript = implode("\n", $lines);
    $head = ($note !== '' ? "Customer's note: " . $note . "\n\n" : '') . "Recent SMIS chat:\n";
    $room = 2000 - mb_strlen($head);
    if (mb_strlen($transcript) > $room) {
        $transcript = '…' . mb_substr($transcript, -($room - 1));
    }
    $message = $head . ($transcript !== '' ? $transcript : '(no messages yet)');

    saveSupportMessage([
        'name' => mb_substr((string)$user['full_name'], 0, 100),
        'email' => (string)$user['email'],
        'subject' => 'SMIS chat: customer asked for a person',
        'message' => $message,
    ], $userId);
    $messageId = (int)$db->lastInsertId();
    $db->prepare('UPDATE smis_conversations SET handed_off_message_id = ? WHERE id = ?')->execute([$messageId, $conversation['id']]);
    logActivity($userId, 'SMIS_HANDOFF', 'Customer asked SMIS for a person; support message #' . $messageId . ' created.');
    return $messageId;
}
