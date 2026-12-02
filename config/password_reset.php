<?php

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../vendor/autoload.php';


function getPasswordResetOTPResendWait(int $userId): int {
    $db = getDB();

    $stmt = $db->prepare("
        SELECT GREATEST(
            0,
            60 - TIMESTAMPDIFF(SECOND, last_sent_at, NOW())
        ) AS seconds_remaining
        FROM password_reset_otps
        WHERE user_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");

    $stmt->execute([$userId]);

    return (int) ($stmt->fetchColumn() ?: 0);
}


function sendPasswordResetOTP(
    int $userId,
    string $email,
    string $customerName
): bool {
    $db = getDB();

    $otp = (string) random_int(100000, 999999);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);

    if ($otpHash === false) {
        error_log('Failed to hash password-reset OTP.');
        return false;
    }

    $otpId = null;

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT id
            FROM users
            WHERE id = ?
              AND email = ?
              AND role = 'customer'
              AND status = 'active'
              AND email_verified_at IS NOT NULL
            FOR UPDATE
        ");

        $stmt->execute([$userId, $email]);

        if (!$stmt->fetch()) {
            $db->rollBack();
            return false;
        }

        // Enforce the 60-second resend cooldown.
        if (getPasswordResetOTPResendWait($userId) > 0) {
            $db->rollBack();
            return false;
        }

        $stmt = $db->prepare("
            UPDATE password_reset_otps
            SET used_at = NOW()
            WHERE user_id = ?
              AND used_at IS NULL
        ");

        $stmt->execute([$userId]);

        $stmt = $db->prepare("
            INSERT INTO password_reset_otps (
                user_id,
                otp_hash,
                expires_at,
                attempts,
                last_sent_at
            )
            VALUES (
                ?,
                ?,
                DATE_ADD(NOW(), INTERVAL 5 MINUTE),
                0,
                NOW()
            )
        ");

        $stmt->execute([$userId, $otpHash]);

        $otpId = (int) $db->lastInsertId();

        $db->commit();

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        error_log('Password-reset OTP database error: ' . $e->getMessage());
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

        $safeName = htmlspecialchars(
            $customerName,
            ENT_QUOTES,
            'UTF-8'
        );

        $mail->isHTML(true);

        $mail->Subject = 'Reset Your Project Smiski Password';

        $mail->Body = "
            <div style='font-family: Arial, sans-serif; padding: 20px;'>
                <h2>Password Reset Request</h2>

                <p>Hello {$safeName},</p>

                <p>
                    We received a request to reset your
                    Project Smiski account password.
                </p>

                <p>Your verification code is:</p>

                <div style='font-size: 30px;
                            font-weight: bold;
                            letter-spacing: 8px;
                            padding: 15px;
                            background: #f3f4f6;
                            text-align: center;'>
                    {$otp}
                </div>

                <p>
                    This code expires in
                    <strong>5 minutes</strong>.
                </p>

                <p>
                    You can ignore this email if you did
                    not request a password reset.
                </p>

                <p>Project Smiski Team</p>
            </div>
        ";

        $mail->AltBody =
            "Hello {$customerName}, your password-reset code is "
            . "{$otp}. It expires in 5 minutes. "
            . "Do not share this code with anyone.";

        $mail->send();

        return true;

    } catch (Throwable $e) {
        try {
            $stmt = $db->prepare("
                DELETE FROM password_reset_otps
                WHERE id = ?
            ");

            $stmt->execute([$otpId]);

        } catch (Throwable $deleteError) {
            error_log('Failed to remove unsent password-reset OTP.');
        }

        error_log('Password-reset email failed: ' . $e->getMessage());

        return false;
    }
}
