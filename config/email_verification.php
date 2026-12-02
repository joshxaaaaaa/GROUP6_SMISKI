<?php

use PHPMailer\PHPMailer\PHPMailer;

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../vendor/autoload.php';

function getVerificationOTPResendWait(int $userId): int {
    $db = getDB();

    $stmt = $db->prepare("
        SELECT last_sent_at
        FROM email_verification_otps
        WHERE user_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");

    $stmt->execute([$userId]);
    $lastSentAt = $stmt->fetchColumn();

    if (!$lastSentAt) {
        return 0;
    }

    $lastSentTimestamp = strtotime($lastSentAt);

    if ($lastSentTimestamp === false) {
        return 0;
    }

    return max(0, 60 - (time() - $lastSentTimestamp));
}

function sendVerificationOTP(
    int $userId,
    string $email,
    string $customerName
): bool {
    $db = getDB();

    if (getVerificationOTPResendWait($userId) > 0) {
        return false;
    }

    $otp = (string) random_int(100000, 999999);

    $otpHash = password_hash($otp, PASSWORD_DEFAULT);

    if ($otpHash === false) {
        error_log('Failed to hash email verification OTP.');
        return false;
    }

    $now = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + 300);

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("
            UPDATE email_verification_otps
            SET used_at = ?
            WHERE user_id = ?
              AND used_at IS NULL
        ");
        $stmt->execute([$now, $userId]);

        $stmt = $db->prepare("
            INSERT INTO email_verification_otps
                (user_id, otp_hash, expires_at, attempts, last_sent_at)
            VALUES (?, ?, ?, 0, ?)
        ");

        $stmt->execute([
            $userId,
            $otpHash,
            $expiresAt,
            $now
        ]);

        $otpId = (int) $db->lastInsertId();

        $db->commit();

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        error_log('OTP database error: ' . $e->getMessage());
        return false;
    }

    try {
        $mailConfig = require __DIR__ . '/mail.php';

        $mail = new PHPMailer(true);

        $mail->isSMTP();
        $mail->Host = $mailConfig['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $mailConfig['username'];
        $mail->Password = $mailConfig['password'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int) $mailConfig['port'];

        $mail->CharSet = 'UTF-8';

        $mail->setFrom(
            $mailConfig['from_email'],
            $mailConfig['from_name']
        );

        $mail->addAddress($email, $customerName);

        $mail->isHTML(true);
        $mail->Subject = 'Verify Your Project Smiski Account';

        $safeName = htmlspecialchars(
            $customerName,
            ENT_QUOTES,
            'UTF-8'
        );

        $mail->Body = "
            <div style='font-family: Arial, sans-serif; padding: 20px;'>
                <h2>Welcome to Project Smiski!</h2>

                <p>Hello {$safeName},</p>

                <p>
                    Thank you for creating an account.
                    Please use the verification code below
                    to verify your email address.
                </p>

                <div style='font-size: 30px; font-weight: bold;
                            letter-spacing: 8px; padding: 15px;
                            background: #f3f4f6; text-align: center;'>
                    {$otp}
                </div>

                <p>This code expires in <strong>5 minutes</strong>.</p>

                <p>
                    Do not share this code with anyone.
                    If you did not create this account,
                    you can ignore this email.
                </p>

                <p>Project Smiski Team</p>
            </div>
        ";

        $mail->AltBody =
            "Hello {$customerName}, your Project Smiski verification "
            . "code is {$otp}. It expires in 5 minutes. "
            . "Do not share this code with anyone.";

        $mail->send();

        return true;

    } catch (Throwable $e) {
        $stmt = $db->prepare("
            DELETE FROM email_verification_otps
            WHERE id = ?
        ");
        $stmt->execute([$otpId]);

        error_log('OTP email sending failed: ' . $e->getMessage());

        return false;
    }
}
