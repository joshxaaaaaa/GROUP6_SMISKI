<?php

function ensureSupportTables() {
    static $ready = false;
    if ($ready) {
        return;
    }
    try {
        $db = getDB();
        $db->exec("
            CREATE TABLE IF NOT EXISTS support_followups (
                id INT PRIMARY KEY AUTO_INCREMENT,
                ticket_id INT NOT NULL,
                user_id INT NOT NULL,
                message TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_followup_ticket (ticket_id),
                INDEX idx_followup_user_created (user_id, created_at),
                FOREIGN KEY (ticket_id) REFERENCES contact_messages(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $columnStmt = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'closed_at'");
        if ((int)$columnStmt->fetchColumn() === 0) {
            $db->exec("ALTER TABLE contact_messages ADD COLUMN closed_at DATETIME NULL AFTER replied_at");
        }
        $ready = true;
    } catch (Exception $e) {
        logAppError('Creating support tables failed', $e);
    }
}

function supportTicketStatus(array $ticket) {
    if (!empty($ticket['closed_at'])) {
        return 'closed';
    }
    return !empty($ticket['admin_reply']) ? 'answered' : 'pending';
}

function getSupportFollowups(array $ticketIds) {
    ensureSupportTables();
    $ticketIds = array_values(array_unique(array_filter(array_map('intval', $ticketIds), function ($id) {
        return $id > 0;
    })));
    if (!$ticketIds) {
        return [];
    }
    $grouped = [];
    try {
        $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));
        $stmt = getDB()->prepare("SELECT id, ticket_id, message, created_at FROM support_followups WHERE ticket_id IN ($placeholders) ORDER BY created_at ASC, id ASC");
        $stmt->execute($ticketIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int)$row['ticket_id']][] = $row;
        }
    } catch (Exception $e) {
        logAppError('Loading support follow-ups failed', $e);
    }
    return $grouped;
}

function addSupportFollowup($ticketId, $userId, $message) {
    ensureSupportTables();
    $message = trim((string)$message);
    $length = mb_strlen($message, 'UTF-8');
    if ($length < 2) {
        return ['ok' => false, 'error' => 'Please write at least 2 characters in your follow-up.'];
    }
    if ($length > SUPPORT_FOLLOWUP_MAX_LENGTH) {
        return ['ok' => false, 'error' => 'Please keep your follow-up to ' . SUPPORT_FOLLOWUP_MAX_LENGTH . ' characters or fewer.'];
    }
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT id FROM contact_messages WHERE id = ? AND user_id = ? AND admin_reply IS NULL AND closed_at IS NULL");
        $stmt->execute([(int)$ticketId, (int)$userId]);
        if (!$stmt->fetchColumn()) {
            return ['ok' => false, 'error' => 'Follow-ups can only be added to tickets that are still waiting for a reply.'];
        }
        $recent = $db->prepare("SELECT COUNT(*) FROM support_followups WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
        $recent->execute([(int)$userId]);
        if ((int)$recent->fetchColumn() >= 5) {
            return ['ok' => false, 'error' => MSG_RATE_LIMITED];
        }
        $db->prepare("INSERT INTO support_followups (ticket_id, user_id, message) VALUES (?, ?, ?)")->execute([(int)$ticketId, (int)$userId, $message]);
        $db->prepare("UPDATE contact_messages SET is_read = 0 WHERE id = ?")->execute([(int)$ticketId]);
        return ['ok' => true, 'error' => ''];
    } catch (Exception $e) {
        logAppError('Saving support follow-up failed', $e);
        return ['ok' => false, 'error' => "We couldn't send your follow-up right now. Please try again later."];
    }
}

/* ---------- New-item alerts (dots) ---------- */

const ADMIN_SEEN_SECTIONS = ['orders', 'reviews', 'messages', 'followups'];
