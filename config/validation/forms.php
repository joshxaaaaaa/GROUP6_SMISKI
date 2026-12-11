<?php

function setFlash($type, $message) {
    $_SESSION['flash'][$type] = $message;
}

function getFlash($type) {
    $message = $_SESSION['flash'][$type] ?? '';
    unset($_SESSION['flash'][$type]);
    return $message;
}

function enforceActiveCustomerAccount() {
    if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? 'customer') === 'admin') {
        return;
    }
    try {
        $stmt = getDB()->prepare("SELECT status FROM users WHERE id = ? AND role = 'customer'");
        $stmt->execute([(int)$_SESSION['user_id']]);
        $status = $stmt->fetchColumn();
    } catch (Exception $e) {
        logAppError('Customer status check failed', $e);
        return;
    }
    if ($status === 'active') {
        return;
    }
    $message = 'Your account is inactive, so you have been signed out. Please contact us if you think this is a mistake.';
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    if (isApiRequest()) {
        jsonResponse(401, ['success' => false, 'message' => $message, 'redirect' => 'login.php']);
    }
    setFlash('error', $message);
    redirectTo('login.php');
}

function setFormState($form, array $errors, array $old = []) {
    foreach (['password', 'password_confirm', 'card_number', 'card_cvv', 'card_expiry', 'csrf_token', 'form_token'] as $secret) {
        unset($old[$secret]);
    }
    $_SESSION['form_state'][$form] = ['errors' => $errors, 'old' => $old];
}

function takeFormState($form) {
    $state = $_SESSION['form_state'][$form] ?? ['errors' => [], 'old' => []];
    unset($_SESSION['form_state'][$form]);
    return $state;
}

function fieldError(array $errors, $field) {
    if (empty($errors[$field])) {
        return '';
    }
    return '<div class="field-error" data-server-error="1"><i class="fa-solid fa-circle-exclamation"></i> <span>'
        . htmlspecialchars($errors[$field], ENT_QUOTES, 'UTF-8') . '</span></div>';
}

function invalidClass(array $errors, $field) {
    return empty($errors[$field]) ? '' : ' is-invalid';
}

function invalidAttr(array $errors, $field) {
    return empty($errors[$field]) ? '' : ' aria-invalid="true"';
}

function alertBox($type, $message) {
    if ($message === '' || $message === null) {
        return '';
    }
    $icons = ['success' => 'fa-circle-check', 'error' => 'fa-circle-exclamation', 'info' => 'fa-circle-info'];
    $icon = $icons[$type] ?? 'fa-circle-info';
    return '<div class="form-alert form-alert-' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '" role="' . ($type === 'error' ? 'alert' : 'status') . '">'
        . '<i class="fa-solid ' . $icon . '"></i> <span>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</span></div>';
}

function oldValue(array $old, $field, $default = '') {
    $value = $old[$field] ?? $default;
    return htmlspecialchars(is_scalar($value) ? (string)$value : '', ENT_QUOTES, 'UTF-8');
}

function jsonAttr($value) {
    return htmlspecialchars(json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
}

function csrfToken() {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function csrfQuery() {
    return 'csrf_token=' . urlencode(csrfToken());
}

function isValidCsrfToken($token) {
    return is_string($token) && $token !== '' && !empty($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function requireCsrfFromQuery($redirect) {
    if (!isValidCsrfToken($_GET['csrf_token'] ?? '')) {
        abortRequest(403, MSG_SESSION_EXPIRED, $redirect);
    }
}

function enforceCsrfOnPost() {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    $backTo = strtok($_SERVER['REQUEST_URI'] ?? '/', '#');

    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if (empty($_POST) && empty($_FILES) && $contentLength > 0) {
        abortRequest(413, MSG_FILE_SIZE . ' (Maximum 5 MB.)', $backTo);
    }

    $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!isValidCsrfToken($token)) {
        abortRequest(403, MSG_SESSION_EXPIRED, $backTo);
    }
}
