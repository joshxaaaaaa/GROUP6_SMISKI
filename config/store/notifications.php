<?php

function ensureNotificationSchema() {
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    ensureSupportTables();
    try {
        $db = getDB();
        $column = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'reply_seen_at'");
        if ((int)$column->fetchColumn() === 0) {
            $db->exec("ALTER TABLE contact_messages ADD COLUMN reply_seen_at DATETIME NULL AFTER replied_at");
            $db->exec("UPDATE contact_messages SET reply_seen_at = replied_at WHERE admin_reply IS NOT NULL");
        }
        $db->exec("
            CREATE TABLE IF NOT EXISTS admin_seen_markers (
                admin_id INT NOT NULL,
                section VARCHAR(20) NOT NULL,
                last_seen_id INT NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (admin_id, section),
                FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $ready = true;
    } catch (Exception $e) {
        logAppError('Creating new-item alert tables failed', $e);
    }
    return $ready;
}

/** Tickets with a support reply the customer has not opened My Messages for yet. */
function customerUnreadReplyIds($userId) {
    if (!ensureNotificationSchema()) {
        return [];
    }
    try {
        $stmt = getDB()->prepare("SELECT id FROM contact_messages WHERE user_id = ? AND admin_reply IS NOT NULL AND replied_at IS NOT NULL AND (reply_seen_at IS NULL OR reply_seen_at < replied_at)");
        $stmt->execute([(int)$userId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) {
        logAppError('Loading unread support replies failed', $e);
        return [];
    }
}

function markCustomerRepliesSeen($userId) {
    if (!ensureNotificationSchema()) {
        return;
    }
    try {
        getDB()->prepare("UPDATE contact_messages SET reply_seen_at = NOW() WHERE user_id = ? AND admin_reply IS NOT NULL AND (reply_seen_at IS NULL OR reply_seen_at < replied_at)")
            ->execute([(int)$userId]);
    } catch (Exception $e) {
        logAppError('Marking support replies as seen failed', $e);
    }
}

function adminSectionMaxId($section) {
    $tables = ['orders' => 'orders', 'reviews' => 'product_reviews', 'messages' => 'contact_messages', 'followups' => 'support_followups'];
    return (int)getDB()->query('SELECT COALESCE(MAX(id), 0) FROM ' . $tables[$section])->fetchColumn();
}

/** The admin's last-seen id per section. A section never seen before starts at the newest item, so old items do not show as new. */
function adminSeenMarkers($adminId, $reload = false) {
    static $cache = [];
    $adminId = (int)$adminId;
    if (isset($cache[$adminId]) && !$reload) {
        return $cache[$adminId];
    }
    $markers = array_fill_keys(ADMIN_SEEN_SECTIONS, null);
    if (!ensureNotificationSchema()) {
        return $cache[$adminId] = array_fill_keys(ADMIN_SEEN_SECTIONS, PHP_INT_MAX);
    }
    $db = getDB();
    $stmt = $db->prepare('SELECT section, last_seen_id FROM admin_seen_markers WHERE admin_id = ?');
    $stmt->execute([$adminId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (array_key_exists($row['section'], $markers)) {
            $markers[$row['section']] = (int)$row['last_seen_id'];
        }
    }
    $insert = $db->prepare('INSERT IGNORE INTO admin_seen_markers (admin_id, section, last_seen_id) VALUES (?, ?, ?)');
    foreach ($markers as $section => $value) {
        if ($value === null) {
            $markers[$section] = adminSectionMaxId($section);
            $insert->execute([$adminId, $section, $markers[$section]]);
        }
    }
    return $cache[$adminId] = $markers;
}

/** How many orders, reviews and messages (new tickets or customer follow-ups) arrived since the admin last opened each page. */
function adminNewCounts($adminId) {
    $counts = ['orders' => 0, 'reviews' => 0, 'messages' => 0];
    try {
        $m = adminSeenMarkers($adminId);
        $db = getDB();
        $q = function ($sql, $id) use ($db) {
            $stmt = $db->prepare($sql);
            $stmt->execute([$id]);
            return (int)$stmt->fetchColumn();
        };
        $counts['orders'] = $q('SELECT COUNT(*) FROM orders WHERE id > ?', $m['orders']);
        $counts['reviews'] = $q('SELECT COUNT(*) FROM product_reviews WHERE id > ? AND deleted_at IS NULL', $m['reviews']);
        $counts['messages'] = $q('SELECT COUNT(*) FROM contact_messages WHERE id > ?', $m['messages'])
            + $q('SELECT COUNT(DISTINCT ticket_id) FROM support_followups WHERE id > ?', $m['followups']);
    } catch (Exception $e) {
        logAppError('Counting new admin items failed', $e);
    }
    return $counts;
}

/**
 * Marks a page's items as seen and returns the markers from before this visit, so the page can flag the rows that were new.
 * Filter refreshes (XMLHttpRequest) reuse the markers from the last full page load.
 */
function adminTakeNewSince($adminId, array $sections) {
    $isRefresh = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    $before = [];
    try {
        $markers = adminSeenMarkers($adminId);
        foreach ($sections as $section) {
            $key = 'admin_new_since_' . $section;
            if ($isRefresh && isset($_SESSION[$key])) {
                $before[$section] = (int)$_SESSION[$key];
                continue;
            }
            $before[$section] = $markers[$section];
            $_SESSION[$key] = $markers[$section];
            $max = adminSectionMaxId($section);
            if ($max > $markers[$section]) {
                getDB()->prepare('UPDATE admin_seen_markers SET last_seen_id = ? WHERE admin_id = ? AND section = ?')->execute([$max, (int)$adminId, $section]);
            }
        }
        adminSeenMarkers($adminId, true);
    } catch (Exception $e) {
        logAppError('Marking admin items as seen failed', $e);
        foreach ($sections as $section) {
            $before[$section] = $before[$section] ?? PHP_INT_MAX;
        }
    }
    return $before;
}

function newItemDot($label = 'New') {
    return '<span class="new-dot" title="' . htmlspecialchars($label) . '"><span class="sr-only">' . htmlspecialchars($label) . '</span></span>';
}
