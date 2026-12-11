<?php

function smisSchemaReady(): bool {
    static $ready = null;
    if ($ready === null) {
        try {
            getDB()->query('SELECT 1 FROM smis_messages LIMIT 0');
            getDB()->query('SELECT 1 FROM smis_conversations LIMIT 0');
            $ready = true;
        } catch (Exception $e) {
            $ready = false;
        }
    }
    return $ready;
}

function smisEnabled(): bool {
    if (!geminiEnabled() || !smisSchemaReady()) {
        return false;
    }
    try {
        return getSetting('smis_enabled', '1') === '1';
    } catch (Exception $e) {
        return false;
    }
}

function smisAvailableHere(): bool {
    return !isAdminLoggedIn() && smisEnabled();
}

function smisCurrentUserId(): ?int {
    return (isCustomerLoggedIn() && !isAdminLoggedIn()) ? (int)$_SESSION['user_id'] : null;
}

function smisGuestKey(): string {
    if (empty($_SESSION['smis_guest_token']) || !is_string($_SESSION['smis_guest_token'])) {
        $_SESSION['smis_guest_token'] = bin2hex(random_bytes(16));
    }
    return hash('sha256', $_SESSION['smis_guest_token']);
}

function smisLoadConversation(PDO $db, bool $create): ?array {
    $userId = smisCurrentUserId();
    $id = (int)($_SESSION['smis_conversation_id'] ?? 0);
    if ($id > 0) {
        $stmt = $db->prepare('SELECT * FROM smis_conversations WHERE id = ?');
        $stmt->execute([$id]);
        $conv = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($conv) {
            $owner = $conv['user_id'] === null ? null : (int)$conv['user_id'];
            $ok = $owner === $userId && ($userId !== null || hash_equals((string)$conv['guest_key'], smisGuestKey()));
            if ($ok) {
                return $conv;
            }
        }
        unset($_SESSION['smis_conversation_id']);
    }
    if (!$create) {
        return null;
    }
    $stmt = $db->prepare('INSERT INTO smis_conversations (user_id, guest_key) VALUES (?, ?)');
    $stmt->execute([$userId, $userId === null ? smisGuestKey() : null]);
    $_SESSION['smis_conversation_id'] = (int)$db->lastInsertId();
    $stmt = $db->prepare('SELECT * FROM smis_conversations WHERE id = ?');
    $stmt->execute([$_SESSION['smis_conversation_id']]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function smisTranscript(PDO $db, int $conversationId, int $limit = 40): array {
    $stmt = $db->prepare('SELECT id, role, content, is_error, created_at FROM smis_messages WHERE conversation_id = ? ORDER BY id DESC LIMIT ' . (int)$limit);
    $stmt->execute([$conversationId]);
    return array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
}

function smisModelHistory(PDO $db, int $conversationId, int $beforeId): array {
    $stmt = $db->prepare('SELECT role, content FROM smis_messages WHERE conversation_id = ? AND id < ? AND is_error = 0 ORDER BY id DESC LIMIT ' . SMIS_HISTORY_MESSAGES);
    $stmt->execute([$conversationId, $beforeId]);
    $rows = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
    while ($rows && $rows[0]['role'] !== 'user') {
        array_shift($rows);
    }
    $contents = [];
    foreach ($rows as $row) {
        $contents[] = ['role' => $row['role'] === 'user' ? 'user' : 'model', 'parts' => [['text' => $row['content']]]];
    }
    return $contents;
}

function smisRateLimitError(PDO $db, ?int $userId): ?string {
    $who = $userId !== null ? 'c.user_id = ?' : 'm.ip_address = ? AND c.user_id IS NULL';
    $param = $userId !== null ? $userId : clientIp();
    $base = 'SELECT COUNT(*) FROM smis_messages m INNER JOIN smis_conversations c ON c.id = m.conversation_id WHERE m.role = \'user\' AND ' . $who;

    $stmt = $db->prepare($base . ' AND m.created_at >= DATE_SUB(NOW(), INTERVAL ' . SMIS_RATE_WINDOW_MINUTES . ' MINUTE)');
    $stmt->execute([$param]);
    if ((int)$stmt->fetchColumn() >= SMIS_RATE_MAX_PER_WINDOW) {
        return 'You are chatting a little too fast. Please wait a few minutes and try again.';
    }
    $stmt = $db->prepare($base . ' AND m.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)');
    $stmt->execute([$param]);
    if ((int)$stmt->fetchColumn() >= SMIS_RATE_MAX_PER_DAY) {
        return 'You have reached today\'s SMIS chat limit. Please try again tomorrow, or use Contact Us to reach our team.';
    }
    $total = (int)$db->query('SELECT COUNT(*) FROM smis_messages WHERE role = \'user\' AND created_at >= CURDATE()')->fetchColumn();
    if ($total >= SMIS_GLOBAL_DAILY_LIMIT) {
        return SMIS_MSG_BUSY;
    }
    return null;
}

function smisRetentionDays(): int {
    $days = (int)getSetting('smis_retention_days', (string)SMIS_DEFAULT_RETENTION_DAYS);
    return max(1, min(3650, $days ?: SMIS_DEFAULT_RETENTION_DAYS));
}

function smisPurgeExpired(PDO $db): int {
    $stmt = $db->prepare('DELETE FROM smis_conversations WHERE COALESCE(last_message_at, started_at) < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $stmt->execute([smisRetentionDays()]);
    return $stmt->rowCount();
}

function smisSaveMessage(PDO $db, int $conversationId, string $role, string $content, array $extra = []): int {
    $stmt = $db->prepare('INSERT INTO smis_messages (conversation_id, role, content, tools_used, is_error, prompt_tokens, output_tokens, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $conversationId,
        $role,
        $content,
        isset($extra['tools']) && $extra['tools'] ? mb_substr(implode(',', array_unique($extra['tools'])), 0, 255) : null,
        !empty($extra['is_error']) ? 1 : 0,
        $extra['prompt_tokens'] ?? null,
        $extra['output_tokens'] ?? null,
        $role === 'user' ? clientIp() : null,
    ]);
    $id = (int)$db->lastInsertId();
    $db->prepare('UPDATE smis_conversations SET last_message_at = NOW(), message_count = message_count + 1 WHERE id = ?')->execute([$conversationId]);
    return $id;
}
