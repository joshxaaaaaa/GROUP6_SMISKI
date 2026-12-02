<?php

require_once __DIR__ . '/db.php';

function reserveOtpRequestLimit(PDO $db, string $workflow, bool $enforceCooldown = true): array
{
    if (!in_array($workflow, ['signup', 'password_reset'], true)) {
        throw new InvalidArgumentException('Invalid OTP workflow.');
    }

    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!filter_var($ipAddress, FILTER_VALIDATE_IP)) {
        throw new RuntimeException('Client IP address is unavailable.');
    }

    $ipHash = hash('sha256', $ipAddress);

    try {
        $db->beginTransaction();
        $db->exec("
            DELETE FROM otp_request_limits
            WHERE window_started_at < DATE_SUB(NOW(), INTERVAL 1 DAY)
            LIMIT 100
        ");

        $stmt = $db->prepare("
            INSERT IGNORE INTO otp_request_limits
                (workflow, ip_hash, window_started_at, request_count, last_requested_at)
            VALUES (?, ?, NOW(), 0, NULL)
        ");
        $stmt->execute([$workflow, $ipHash]);

        $stmt = $db->prepare("
            SELECT request_count,
                   last_requested_at,
                   TIMESTAMPDIFF(SECOND, window_started_at, NOW()) AS window_age,
                   GREATEST(
                       0,
                       60 - TIMESTAMPDIFF(SECOND, last_requested_at, NOW())
                   ) AS cooldown_seconds
            FROM otp_request_limits
            WHERE workflow = ?
              AND ip_hash = ?
            FOR UPDATE
        ");
        $stmt->execute([$workflow, $ipHash]);
        $limit = $stmt->fetch();

        if (!$limit) {
            throw new RuntimeException('OTP request limit record was not created.');
        }

        $windowAge = max(0, (int)$limit['window_age']);
        $requestCount = (int)$limit['request_count'];

        if ($windowAge >= 3600) {
            $stmt = $db->prepare("
                UPDATE otp_request_limits
                SET window_started_at = NOW(),
                    request_count = 1,
                    last_requested_at = NOW()
                WHERE workflow = ?
                  AND ip_hash = ?
            ");
            $stmt->execute([$workflow, $ipHash]);
            $db->commit();

            return ['allowed' => true, 'remaining_minutes' => 0, 'remaining_seconds' => 0];
        }

        if (
            $enforceCooldown
            && $limit['last_requested_at'] !== null
            && (int)$limit['cooldown_seconds'] > 0
        ) {
            $db->commit();

            return [
                'allowed' => false,
                'reason' => 'cooldown',
                'remaining_seconds' => (int)$limit['cooldown_seconds'],
                'remaining_minutes' => 0
            ];
        }

        if ($requestCount >= 10) {
            $db->commit();

            return [
                'allowed' => false,
                'reason' => 'rate_limited',
                'remaining_seconds' => 0,
                'remaining_minutes' => max(1, (int)ceil((3600 - $windowAge) / 60))
            ];
        }

        $stmt = $db->prepare("
            UPDATE otp_request_limits
            SET request_count = request_count + 1,
                last_requested_at = NOW()
            WHERE workflow = ?
              AND ip_hash = ?
        ");
        $stmt->execute([$workflow, $ipHash]);
        $db->commit();

        return ['allowed' => true, 'remaining_minutes' => 0, 'remaining_seconds' => 0];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}

function getOtpRequestCooldown(PDO $db, string $workflow): int
{
    if (!in_array($workflow, ['signup', 'password_reset'], true)) {
        throw new InvalidArgumentException('Invalid OTP workflow.');
    }

    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!filter_var($ipAddress, FILTER_VALIDATE_IP)) {
        throw new RuntimeException('Client IP address is unavailable.');
    }

    $stmt = $db->prepare("
        SELECT GREATEST(
            0,
            60 - TIMESTAMPDIFF(SECOND, last_requested_at, NOW())
        ) AS seconds_remaining
        FROM otp_request_limits
        WHERE workflow = ?
          AND ip_hash = ?
    ");
    $stmt->execute([$workflow, hash('sha256', $ipAddress)]);
    $remaining = $stmt->fetchColumn();

    return $remaining === false ? 0 : max(0, (int)$remaining);
}

function getOtpCodeRateLimitWait(PDO $db, string $table, int $userId): int
{
    $tables = [
        'email_verification_otps',
        'password_reset_otps'
    ];

    if (!in_array($table, $tables, true)) {
        throw new InvalidArgumentException('Invalid OTP table.');
    }

    $stmt = $db->prepare("
        SELECT COUNT(*) AS request_count,
               GREATEST(
                   0,
                   3600 - TIMESTAMPDIFF(SECOND, MIN(created_at), NOW())
               ) AS remaining_seconds
        FROM {$table}
        WHERE user_id = ?
          AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
    ");
    $stmt->execute([$userId]);
    $result = $stmt->fetch();

    if (!$result || (int)$result['request_count'] < 5) {
        return 0;
    }

    return max(1, (int)$result['remaining_seconds']);
}
