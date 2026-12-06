<?php
/**
 * Emails an admin's reply to a Contact Us message.
 * Guests have no account, so email is the only way a reply reaches them.
 */

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * Reserved test domains (RFC 2606/6761) can never receive mail, so they are not sent to the mail server.
 */
function isUndeliverableTestAddress(string $email): bool {
    $domain = strtolower((string)substr(strrchr($email, '@') ?: '', 1));
    if ($domain === '') {
        return true;
    }
    if (in_array($domain, ['example.com', 'example.net', 'example.org'], true)) {
        return true;
    }
    return (bool)preg_match('/(^|\.)(test|example|invalid|localhost)$/', $domain);
}

/**
 * @param array  $ticket contact_messages row (name, email, subject, message, created_at)
 * @param string $reply  the admin's reply text
 * @return string 'sent', 'skipped' (reserved test address) or 'failed'
 */
function sendContactReplyEmail(array $ticket, string $reply): string {
    $email = (string)($ticket['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'failed';
    }
    if (isUndeliverableTestAddress($email)) {
        return 'skipped';
    }

    $name = (string)($ticket['name'] ?? '');
    $subject = (string)($ticket['subject'] ?? '');
    $original = (string)($ticket['message'] ?? '');
    $sentOn = !empty($ticket['created_at']) ? date('M d, Y h:i A', strtotime($ticket['created_at'])) : '';
    $e = function ($value) {
        return nl2br(htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    };

    try {
        $mailConfig = require __DIR__ . '/mail.php';
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $mailConfig['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $mailConfig['username'];
        $mail->Password = trim((string)$mailConfig['password']);
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int)$mailConfig['port'];
        $mail->Timeout = 15;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($mailConfig['from_email'], $mailConfig['from_name']);
        $mail->addAddress($email, $name);
        $mail->isHTML(true);
        $mail->Subject = 'Re: ' . preg_replace('/[\r\n]+/', ' ', $subject);
        $mail->addEmbeddedImage(__DIR__ . '/../assets/ecommerce-logo.png', 'project-smiski-logo', 'ecommerce-logo.png', 'base64', 'image/png');

        $mail->Body = "
            <div style='margin:0;padding:32px 16px;background:#ffffff;font-family:Inter,Arial,sans-serif;color:#333333;'>
                <div style='max-width:560px;margin:0 auto;'>
                    <div style='text-align:center;'>
                        <img src='cid:project-smiski-logo' width='130' alt='Project Smiski' style='display:block;width:130px;max-width:130px;height:auto;margin:0 auto 8px;'>
                        <div style='margin:0 0 24px;color:#3F9B2B;font-family:Fredoka,Arial,sans-serif;font-size:20px;font-weight:600;'>Project Smiski</div>
                    </div>
                    <p style='margin:0 0 14px;line-height:1.6;'>Hello {$e($name)},</p>
                    <p style='margin:0 0 14px;line-height:1.6;'>Thank you for contacting Project Smiski. Here is our reply to your message.</p>
                    <div style='margin:0 0 20px;padding:14px 16px;border-radius:10px;background:#eef8ea;line-height:1.6;'>{$e($reply)}</div>
                    <div style='margin:0 0 20px;padding:12px 16px;border-left:3px solid #d6dcd3;color:#666666;font-size:14px;line-height:1.5;'>
                        <div style='margin-bottom:6px;'><strong>Your message</strong>" . ($sentOn !== '' ? " ({$e($sentOn)})" : '') . "<br><strong>Subject:</strong> {$e($subject)}</div>
                        {$e($original)}
                    </div>
                    <p style='margin:0;line-height:1.6;color:#666666;font-size:14px;'>Need more help? Reply to this email or send us another message through the Contact Us page.</p>
                </div>
            </div>
        ";
        $mail->AltBody = "Hello {$name},\n\nThank you for contacting Project Smiski. Here is our reply to your message:\n\n{$reply}\n\n"
            . "--- Your message" . ($sentOn !== '' ? " ({$sentOn})" : '') . " ---\nSubject: {$subject}\n{$original}\n\n"
            . "Need more help? Reply to this email or send us another message through the Contact Us page.";
        $mail->send();
        return 'sent';
    } catch (Throwable $ex) {
        error_log('Contact reply email failed (' . get_class($ex) . ').');
        return 'failed';
    }
}
