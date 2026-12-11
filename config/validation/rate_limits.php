<?php

function clientIp() {
    return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
}

function isLoginThrottled() {
    try {
        $stmt = getDB()->prepare("SELECT COUNT(*) FROM activity_logs WHERE action = 'LOGIN_FAILED' AND ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        $stmt->execute([clientIp()]);
        return (int)$stmt->fetchColumn() >= LOGIN_MAX_ATTEMPTS;
    } catch (Exception $e) {
        logAppError('Login throttle check failed', $e);
        return false;
    }
}

function recordFailedLogin($email, $portal) {
    logActivity(null, 'LOGIN_FAILED', 'Failed ' . $portal . ' login attempt for: ' . mb_substr((string)$email, 0, 100));
}

function msgLoginThrottled() {
    return 'Too many failed login attempts. Please wait ' . LOGIN_WINDOW_MINUTES . ' minutes and try again.';
}

function isMessageRateLimited($email, $max = 5) {
    try {
        $stmt = getDB()->prepare("SELECT COUNT(*) FROM contact_messages WHERE email = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
        $stmt->execute([$email]);
        return (int)$stmt->fetchColumn() >= $max;
    } catch (Exception $e) {
        logAppError('Message rate-limit check failed', $e);
        return false;
    }
}


function validateSupportMessage(array $input, $accountEmail = null) {
    $v = new Validator($input);
    $values = [
        'name'    => $v->personName('name', ['emptyMessage' => 'Please enter your full name.']),
        'email'   => $accountEmail !== null ? strtolower((string)$accountEmail) : $v->email('email', ['emptyMessage' => 'Please enter a valid email address.']),
        'subject' => $v->text('subject', ['required' => true, 'emptyMessage' => 'Please enter a subject.', 'min' => 3, 'max' => 200]),
        'message' => $v->message('message', ['required' => true, 'emptyMessage' => 'Please enter your message.', 'min' => 10, 'max' => 2000,
                        'minMessage' => 'Please describe your concern in at least 10 characters.']),
    ];
    return [$values, $v->errors()];
}

function saveSupportMessage(array $values, $userId = null) {
    $userId = $userId !== null ? (int)$userId : null;
    if ($userId !== null && $userId < 1) {
        $userId = null;
    }
    $senderType = $userId !== null ? 'registered_customer' : 'guest';
    $db = getDB();
    $stmt = $db->prepare("INSERT INTO contact_messages (user_id, sender_type, name, email, subject, message) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$userId, $senderType, $values['name'], $values['email'], $values['subject'], $values['message']]);
    return (int)$db->lastInsertId();
}

function regenerateSessionAfterLogin() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    unset($_SESSION['csrf_token']);
}
