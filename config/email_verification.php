<?php

use PHPMailer\PHPMailer\PHPMailer;

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/otp_rate_limit.php';
require_once __DIR__ . '/../vendor/autoload.php';

function getVerificationOTPResendWait(int $userId): int
{
    $stmt = getDB()->prepare("
        SELECT GREATEST(
            0,
            60 - TIMESTAMPDIFF(SECOND, last_sent_at, NOW())
        ) AS seconds_remaining
        FROM email_verification_otps
        WHERE user_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $remaining = $stmt->fetchColumn();

    return $remaining === false ? 0 : max(0, (int)$remaining);
}

function getVerificationOTPExpiryRemaining(int $userId): int
{
    $stmt = getDB()->prepare("
        SELECT GREATEST(
            0,
            TIMESTAMPDIFF(SECOND, NOW(), expires_at)
        ) AS seconds_remaining
        FROM email_verification_otps
        WHERE user_id = ?
          AND used_at IS NULL
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $remaining = $stmt->fetchColumn();

    return $remaining === false ? 0 : max(0, (int)$remaining);
}

function sendVerificationOTP(
    int $userId,
    string $email,
    string $customerName,
    bool $requestRateReserved = false
): array {
    $db = getDB();

    if (!$requestRateReserved) {
        try {
            $limit = reserveOtpRequestLimit($db, 'signup');
        } catch (Throwable $e) {
            error_log('Email verification rate-limit failure (' . get_class($e) . ').');
            return ['status' => 'failed'];
        }

        if (!$limit['allowed']) {
            return $limit['reason'] === 'cooldown'
                ? [
                    'status' => 'cooldown',
                    'remaining_seconds' => $limit['remaining_seconds']
                ]
                : [
                    'status' => 'rate_limited',
                    'remaining_minutes' => $limit['remaining_minutes']
                ];
        }
    }

    try {
        $otp = (string)random_int(100000, 999999);
        $otpHash = password_hash($otp, PASSWORD_DEFAULT);

        if ($otpHash === false) {
            return ['status' => 'failed'];
        }

        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT id
            FROM users
            WHERE id = ?
              AND email = ?
              AND role = 'customer'
              AND status = 'inactive'
              AND email_verified_at IS NULL
            FOR UPDATE
        ");
        $stmt->execute([$userId, $email]);

        if (!$stmt->fetch()) {
            $db->rollBack();
            error_log("Email verification skipped: user {$userId} is not a pending (inactive, unverified) customer.");
            return ['status' => 'failed'];
        }

        $resendWait = getVerificationOTPResendWait($userId);
        if ($resendWait > 0) {
            $db->rollBack();
            return [
                'status' => 'cooldown',
                'remaining_seconds' => $resendWait
            ];
        }

        $rateLimitWait = getOtpCodeRateLimitWait(
            $db,
            'email_verification_otps',
            $userId
        );
        if ($rateLimitWait > 0) {
            $db->rollBack();
            return [
                'status' => 'rate_limited',
                'remaining_minutes' => max(1, (int)ceil($rateLimitWait / 60))
            ];
        }

        $stmt = $db->prepare("
            UPDATE email_verification_otps
            SET used_at = NOW()
            WHERE user_id = ?
              AND used_at IS NULL
        ");
        $stmt->execute([$userId]);

        $stmt = $db->prepare("
            INSERT INTO email_verification_otps
                (user_id, otp_hash, expires_at, attempts, last_sent_at)
            VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE), 0, NOW())
        ");
        $stmt->execute([$userId, $otpHash]);

        $mailConfig = require __DIR__ . '/mail.php';
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $mailConfig['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $mailConfig['username'];
        $mail->Password = $mailConfig['password'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int)$mailConfig['port'];
        $mail->Timeout = 15;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($mailConfig['from_email'], $mailConfig['from_name']);
        $mail->addAddress($email, $customerName);
        $mail->isHTML(true);
        $mail->Subject = 'Verify Your Project Smiski Account';
        $mail->addEmbeddedImage(
            __DIR__ . '/../assets/ecommerce-logo.jpg',
            'project-smiski-logo',
            'ecommerce-logo.jpg',
            'base64',
            'image/jpeg'
        );

        $safeName = htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8');
        $mail->Body = "
            <div style='margin:0;padding:32px 16px;background:#ffffff;font-family:Inter,Arial,sans-serif;color:#333333;'>
                <div style='max-width:520px;margin:0 auto;text-align:center;'>
                    <img src='cid:project-smiski-logo' width='130' alt='Project Smiski' style='display:block;width:130px;max-width:130px;height:auto;margin:0 auto 8px;'>
                    <div style='margin:0 0 28px;color:#3F9B2B;font-family:Fredoka,Arial,sans-serif;font-size:20px;font-weight:600;'>Project Smiski</div>
                    <div style='text-align:left;'>
                        <p style='margin:0 0 14px;line-height:1.6;'>Hello {$safeName}, thank you for creating a Project Smiski account.</p>
                        <p style='margin:0 0 8px;line-height:1.6;'>Account verification code:</p>
                        <p style='margin:0 0 20px;font-family:Inter,Arial,sans-serif;font-size:36px;font-weight:700;letter-spacing:4px;line-height:1.2;color:#111111;'>{$otp}</p>
                        <p style='margin:0 0 10px;line-height:1.6;'>This code expires in <strong>5 minutes</strong>.</p>
                        <p style='margin:0;line-height:1.6;color:#666666;'>Do not share this code with anyone. If you did not create this account, you can ignore this email.</p>
                    </div>
                </div>
            </div>
        ";
        $mail->AltBody = "Hello {$customerName}, your Project Smiski verification code is {$otp}. It expires in 5 minutes. Do not share this code with anyone.";
        $mail->send();
        $db->commit();

        return ['status' => 'sent'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        $diagnostic = preg_replace('/\s+/', ' ', $e->getMessage()) ?? '';
        $diagnostic = substr($diagnostic, 0, 500);
        $diagnostic = preg_replace(
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
            '[email]',
            $diagnostic
        ) ?? '';
        error_log('Email verification delivery failed (' . get_class($e) . '): ' . $diagnostic);
        return ['status' => 'failed'];
    }
}
