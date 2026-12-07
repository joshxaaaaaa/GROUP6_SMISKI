<?php

const MSG_REQUIRED          = 'This field is required.';
const MSG_EMPTY             = 'This field cannot be empty.';
const MSG_EMAIL             = 'Please enter a valid email address.';
const MSG_EMAIL_TAKEN       = 'This email address is already registered.';
const MSG_PHONE             = 'Please enter a valid phone number using numbers only.';
const MSG_PASSWORD_SHORT    = 'Password must be at least 8 characters long.';
const MSG_PASSWORD_LONG     = 'Password must not exceed 12 characters.';
const MSG_PASSWORD_WEAK     = 'Use 8-12 characters with uppercase and lowercase letters, a number, and one of ! @ # $ % ^ & * _ -. Avoid common words and sequences.';
const MSG_PASSWORD_MISMATCH = 'Passwords do not match. Please try again.';
const MSG_LOGIN_FAILED      = 'Invalid email or password.';
const MSG_QUANTITY          = 'Please enter a valid quantity greater than zero.';
const MSG_TOO_LONG_MESSAGE  = 'Your message exceeds the maximum allowed character limit.';
const MSG_FILE_TYPE         = 'Invalid file format. Please upload an accepted file type.';
const MSG_FILE_SIZE         = 'File size exceeds the maximum allowed limit.';
const MSG_DUPLICATE         = 'This request has already been submitted.';
const MSG_UNAUTHORIZED      = 'You are not authorized to perform this action.';
const MSG_INVALID_OPERATION = 'This operation cannot be completed. Please check your input.';
const MSG_SERVER_ERROR      = 'Something went wrong. Please try again later.';
const MSG_SESSION_EXPIRED   = 'Your session has expired or this form is no longer valid. Please refresh the page and try again.';
const MSG_NOT_FOUND         = 'The requested record could not be found.';
const MSG_FORM_ERRORS       = 'Please correct the highlighted fields and try again.';
const MSG_INVALID_CHOICE    = 'Please select a valid option.';
const MSG_NAME              = 'Please enter a valid name using letters, spaces, periods, apostrophes or hyphens only.';
const MSG_RATE_LIMITED      = 'You are sending messages too quickly. Please wait a few minutes and try again.';

function msgInsufficientStock($available) {
    return 'Insufficient stock. Only ' . max(0, (int)$available) . ' item(s) available.';
}

function passwordHasWeakPattern(string $password): bool {
    $lowercase = strtr(strtolower($password), [
        '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's',
        '@' => 'a', '$' => 's', '!' => 'i',
    ]);
    foreach (['password', 'qwerty', 'qwer', 'asdf', 'zxcv', 'letmein', 'welcome', 'admin', 'iloveyou', 'smiski'] as $commonPattern) {
        if (strpos($lowercase, $commonPattern) !== false) {
            return true;
        }
    }

    if (preg_match('/(.)\\1{3}/i', $password)) {
        return true;
    }

    $length = strlen($password);
    for ($index = 0; $index <= $length - 4; $index++) {
        $sequence = strtolower(substr($password, $index, 4));
        if (preg_match('/^[a-z]{4}$/', $sequence) || preg_match('/^[0-9]{4}$/', $sequence)) {
            $step = ord($sequence[1]) - ord($sequence[0]);
            if (abs($step) === 1
                && ord($sequence[2]) - ord($sequence[1]) === $step
                && ord($sequence[3]) - ord($sequence[2]) === $step) {
                return true;
            }
        }
    }

    return false;
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

function logAppError($context, $error = null) {
    $detail = '';
    if ($error instanceof Throwable) {
        $detail = get_class($error) . ': ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine();
    } elseif ($error !== null) {
        $detail = (string)$error;
    }
    $where = ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . ($_SERVER['REQUEST_URI'] ?? '');
    error_log('[SMISKI] ' . $context . ' | ' . $where . ($detail !== '' ? ' | ' . $detail : ''));
}

class UserFacingException extends RuntimeException {
    private $httpStatus;
    public function __construct($message, $httpStatus = 422) {
        parent::__construct($message);
        $this->httpStatus = (int)$httpStatus;
    }
    public function getHttpStatus() { return $this->httpStatus; }
}

function safeErrorMessage(Throwable $e, $context = 'Unexpected error') {
    if ($e instanceof UserFacingException) {
        return $e->getMessage();
    }
    logAppError($context, $e);
    return MSG_SERVER_ERROR;
}

function renderErrorPage($status, $message) {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
    }
    $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Error - Project Smiski</title>'
       . '<link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@500;600&family=Inter:wght@400;600&display=swap" rel="stylesheet">'
       . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem;font-family:Inter,system-ui,sans-serif;background:#FAF9F5;color:#1E2421}'
       . '.box{background:#fff;border:1px solid #E4E1D6;border-radius:24px;padding:2.4rem;max-width:440px;width:100%;text-align:center;box-shadow:0 16px 36px rgba(30,36,33,.12)}'
       . 'h1{font-family:Fredoka,system-ui,sans-serif;font-weight:600;font-size:1.35rem;margin:0 0 .75rem}p{color:#4A524D;margin:0 0 1.5rem;line-height:1.55}'
       . 'a{display:inline-block;background:#7ED957;color:#14210F;text-decoration:none;padding:.75rem 1.6rem;border-radius:999px;font-weight:600}</style></head>'
       . '<body><div class="box"><h1>' . ($status >= 500 ? 'Something went wrong' : 'Request could not be completed') . '</h1><p>' . $safe . '</p>'
       . '<a href="javascript:history.back()">Go back</a></div></body></html>';
}

set_exception_handler(function ($e) {
    logAppError('Uncaught exception', $e);
    if (isApiRequest()) {
        jsonResponse(500, ['success' => false, 'message' => MSG_SERVER_ERROR]);
    }
    renderErrorPage(500, MSG_SERVER_ERROR);
    exit;
});

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        logAppError('Fatal error', $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        if (!headers_sent()) {
            if (isApiRequest()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => MSG_SERVER_ERROR]);
                return;
            }
            renderErrorPage(500, MSG_SERVER_ERROR);
        }
    }
});

function isAjaxRequest() {
    $requestedWith = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
    $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
    return $requestedWith === 'xmlhttprequest'
        || strpos($accept, 'application/json') !== false
        || isset($_GET['ajax']);
}

function jsonResponse($status, array $payload) {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($payload);
    exit;
}

function safeRedirectTarget($default) {
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if ($referer !== '' && parse_url($referer, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '')) {
        return $referer;
    }
    return $default;
}

function redirectTo($url) {
    header('Location: ' . $url, true, 303);
    exit;
}

function abortRequest($status, $message, $redirect = null, array $errors = []) {
    if (isApiRequest()) {
        $payload = ['success' => false, 'message' => $message];
        if ($errors) {
            $payload['errors'] = $errors;
        }
        jsonResponse($status, $payload);
    }
    if ($redirect !== null) {
        setFlash('error', $message);
        redirectTo($redirect);
    }
    renderErrorPage($status, $message);
    exit;
}

function isApiRequest() {
    if (isAjaxRequest()) {
        return true;
    }
    $script = strtolower(basename($_SERVER['SCRIPT_NAME'] ?? ''));
    if (substr($script, -8) === '_api.php') {
        return true;
    }
    foreach (array_keys($_GET) as $key) {
        if (strpos(strtolower((string)$key), 'ajax_') === 0) {
            return true;
        }
    }
    return false;
}

function applicationUrl($path) {
    $appRoot = realpath(__DIR__ . '/..');
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $base = '';
    if ($appRoot !== false && $documentRoot !== false) {
        $normalizedRoot = strtolower(str_replace('\\', '/', rtrim($documentRoot, '\\/')));
        $normalizedApp = strtolower(str_replace('\\', '/', $appRoot));
        if (strpos($normalizedApp, $normalizedRoot . '/') === 0) {
            $base = substr(str_replace('\\', '/', $appRoot), strlen($documentRoot));
        }
    }
    if ($base === '') {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        foreach (['/admin/', '/customer/'] as $marker) {
            $position = stripos($script, $marker);
            if ($position !== false) {
                $base = substr($script, 0, $position);
                break;
            }
        }
    }
    $base = trim(str_replace('\\', '/', $base), '/');
    return ($base !== '' ? '/' . $base : '') . '/' . ltrim((string)$path, '/');
}

function requestSection() {
    $scriptPath = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    if ($scriptPath === false) {
        return '';
    }
    $scriptPath = strtolower(str_replace('\\', '/', $scriptPath));
    foreach (['admin', 'customer'] as $section) {
        $sectionPath = realpath(__DIR__ . '/../' . $section);
        if ($sectionPath !== false) {
            $prefix = rtrim(strtolower(str_replace('\\', '/', $sectionPath)), '/') . '/';
            if (strpos($scriptPath, $prefix) === 0) {
                return $section;
            }
        }
    }
    return '';
}

function currentAuthenticationState() {
    static $state = null;
    if ($state !== null) {
        return $state;
    }

    $hasUserId = array_key_exists('user_id', $_SESSION);
    $hasRole = array_key_exists('user_role', $_SESSION);
    if (!$hasUserId && !$hasRole) {
        return $state = ['status' => 'guest'];
    }

    $userId = $_SESSION['user_id'] ?? null;
    $sessionRole = $_SESSION['user_role'] ?? null;
    if ((!is_int($userId) && !is_string($userId))
        || !ctype_digit((string)$userId)
        || (int)$userId < 1
        || !is_string($sessionRole)
        || !in_array($sessionRole, ['admin', 'customer'], true)) {
        invalidateAuthenticationSession();
        return $state = ['status' => 'invalid'];
    }

    try {
        $stmt = getDB()->prepare('SELECT role, status FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int)$userId]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        logAppError('Authentication session verification failed', $e);
        return $state = ['status' => 'unavailable'];
    }

    if (!$account
        || ($account['status'] ?? '') !== 'active'
        || ($account['role'] ?? '') !== $sessionRole) {
        invalidateAuthenticationSession();
        return $state = ['status' => 'invalid'];
    }
    return $state = ['status' => 'authenticated', 'role' => $sessionRole];
}

function invalidateAuthenticationSession() {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

function safeCustomerDestination($candidate) {
    if (!is_string($candidate) || $candidate === '') {
        return null;
    }
    $parts = parse_url($candidate);
    if ($parts === false
        || isset($parts['scheme'])
        || isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['fragment'])) {
        return null;
    }

    $path = $parts['path'] ?? '';
    $allowed = ['index.php', 'cart.php', 'checkout.php', 'change_password.php', 'orders.php', 'profile.php', 'saved.php', 'messages.php', 'reviews.php', 'receipt.php', 'product.php'];
    if ($path !== basename($path) || !in_array($path, $allowed, true)) {
        return null;
    }

    $query = $parts['query'] ?? '';
    if (in_array($path, ['orders.php', 'receipt.php', 'product.php'], true)) {
        parse_str($query, $parameters);
        if ($path === 'product.php') {
            if (!isset($parameters['id']) || !is_string($parameters['id']) || !ctype_digit($parameters['id']) || (int)$parameters['id'] < 1) {
                return null;
            }
            $value = $parameters['id'];
            $allowedKeys = ['id'];
            if (isset($parameters['order_id'])) {
                if (!is_string($parameters['order_id']) || !ctype_digit($parameters['order_id']) || (int)$parameters['order_id'] < 1) {
                    return null;
                }
                $allowedKeys[] = 'order_id';
            }
            if (count(array_diff(array_keys($parameters), $allowedKeys)) !== 0) {
                return null;
            }
            $safe = $path . '?id=' . (int)$value;
            if (isset($parameters['order_id'])) {
                $safe .= '&order_id=' . (int)$parameters['order_id'];
            }
            return $safe;
        }
        $expectedKey = 'order_number';
        if (count($parameters) !== 1 || !isset($parameters[$expectedKey]) || !is_string($parameters[$expectedKey])) {
            return null;
        }
        $value = $parameters[$expectedKey];
        if (in_array($path, ['orders.php', 'receipt.php'], true) && preg_match('/^[A-Za-z0-9-]{1,50}$/', $value)) {
            return $path . '?order_number=' . rawurlencode($value);
        }
        if ($path === 'product.php' && ctype_digit($value) && (int)$value > 0) {
            return $path . '?id=' . (int)$value;
        }
        return null;
    }
    return $query === '' ? $path : null;
}

function customerReturnTargetForRequest() {
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($page === 'product.php') {
        $id = $_GET['id'] ?? '';
        $orderId = $_POST['order_id'] ?? $_GET['order_id'] ?? '';
        $destination = 'product.php?id=' . (is_scalar($id) ? (string)$id : '');
        if (is_scalar($orderId) && ctype_digit((string)$orderId)) {
            $destination .= '&order_id=' . (int)$orderId;
        }
        return safeCustomerDestination($destination);
    }
    if ($page === 'orders.php' || $page === 'receipt.php') {
        $number = $_GET['order_number'] ?? '';
        return safeCustomerDestination($page . '?order_number=' . (is_scalar($number) ? (string)$number : ''));
    }
    return safeCustomerDestination($page);
}

function authorizationFailure($status, $message, $destination, array $extra = []) {
    if (isApiRequest()) {
        jsonResponse($status, ['success' => false, 'message' => $message, 'redirect' => $destination] + $extra);
    }
    setFlash('error', $message);
    redirectTo($destination);
}

function requireAdminAccess() {
    $state = currentAuthenticationState();
    if ($state['status'] === 'unavailable') {
        if (isApiRequest()) {
            jsonResponse(503, ['success' => false, 'message' => MSG_SERVER_ERROR]);
        }
        renderErrorPage(503, MSG_SERVER_ERROR);
        exit;
    }
    if ($state['status'] === 'invalid') {
        authorizationFailure(401, 'Your session is no longer valid. Please log in again.', applicationUrl('customer/login.php'));
    }
    if ($state['status'] === 'guest') {
        authorizationFailure(401, 'Please log in with an administrator account to access this page.', applicationUrl('customer/login.php'));
    }
    if ($state['role'] !== 'admin') {
        authorizationFailure(403, 'Access denied. You do not have permission to access this page.', applicationUrl('customer/index.php'));
    }
    return true;
}

function requireCustomerAccess($returnTo = null, array $extra = []) {
    $state = currentAuthenticationState();
    if ($state['status'] === 'unavailable') {
        if (isApiRequest()) {
            jsonResponse(503, ['success' => false, 'message' => MSG_SERVER_ERROR]);
        }
        renderErrorPage(503, MSG_SERVER_ERROR);
        exit;
    }
    if ($state['status'] === 'invalid') {
        authorizationFailure(401, 'Your session is no longer valid. Please log in again.', applicationUrl('customer/login.php'));
    }
    if ($state['status'] === 'guest') {
        $safeDestination = safeCustomerDestination($returnTo);
        if ($safeDestination !== null) {
            $_SESSION['redirect_after_login'] = $safeDestination;
        }
        authorizationFailure(401, 'Please log in to access this page.', applicationUrl('customer/login.php'), $extra);
    }
    if ($state['role'] !== 'customer') {
        authorizationFailure(403, 'Access denied. You do not have permission to access this page.', applicationUrl('admin/index.php'));
    }
    return true;
}

function enforceRequestAuthorization() {
    if (PHP_SAPI === 'cli') {
        return;
    }

    $section = requestSection();
    $page = strtolower(basename($_SERVER['SCRIPT_NAME'] ?? ''));
    $state = currentAuthenticationState();
    if ($state['status'] === 'unavailable') {
        if (isApiRequest()) {
            jsonResponse(503, ['success' => false, 'message' => MSG_SERVER_ERROR]);
        }
        renderErrorPage(503, MSG_SERVER_ERROR);
        exit;
    }
    if ($state['status'] === 'invalid') {
        $message = 'Your session is no longer valid. Please log in again.';
        $loginUrl = applicationUrl('customer/login.php');
        if ($section === 'customer' && $page === 'login.php' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            setFlash('error', $message);
            return;
        }
        authorizationFailure(401, $message, $loginUrl);
    }

    if ($section === 'admin' && $page !== 'login.php') {
        requireAdminAccess();
        return;
    }
    if ($section !== 'customer') {
        return;
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($page, ['profile.php', 'change_password.php', 'checkout.php', 'consent.php', 'receipt.php'], true)) {
        requireCustomerAccess(customerReturnTargetForRequest());
        return;
    }
    if ($page === 'saved.php') {
        if ($method === 'POST' && ($state['status'] ?? '') === 'guest'
            && ($_POST['action'] ?? '') === 'save'
            && is_string($_POST['product_id'] ?? null)
            && ctype_digit($_POST['product_id'])
            && (int)$_POST['product_id'] > 0
            && isValidCsrfToken($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            try {
                if (findSavableProduct((int)$_POST['product_id'])) {
                    $_SESSION['pending_saved_product'] = (int)$_POST['product_id'];
                }
            } catch (Throwable $e) {
                logAppError('Checking product before login failed', $e);
            }
        }
        requireCustomerAccess('saved.php', ['loginRequired' => true, 'loginUrl' => applicationUrl('customer/login.php')]);
        return;
    }
    if ($page === 'messages.php' && $method === 'POST' && ($_POST['action'] ?? '') === 'send_message') {
        requireCustomerAccess('messages.php');
        return;
    }
    if ($page === 'product.php' && $method === 'POST'
        && in_array($_POST['action'] ?? '', ['submit_review', 'update_review', 'delete_review'], true)) {
        requireCustomerAccess(customerReturnTargetForRequest());
        return;
    }
    if ($page === 'reviews.php') {
        requireCustomerAccess('reviews.php');
        return;
    }
    if ($page === 'smis_api.php' && $method === 'POST' && ($_POST['action'] ?? '') === 'handoff') {
        requireCustomerAccess('messages.php');
        return;
    }
    if ($page === 'cart.php' && $method === 'POST' && ($state['role'] ?? '') === 'admin') {
        authorizationFailure(403, 'Access denied. You do not have permission to access this page.', applicationUrl('customer/index.php'));
    }
}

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

class Validator {
    private $data;
    private $errors = [];

    public function __construct(array $data) {
        $this->data = $data;
    }

    public function fails()  { return !empty($this->errors); }
    public function errors() { return $this->errors; }
    public function hasError($field) { return isset($this->errors[$field]); }

    public function addError($field, $message) {
        if (!isset($this->errors[$field])) {
            $this->errors[$field] = $message;
        }
    }

    private function raw($field) {
        if (!array_key_exists($field, $this->data) || $this->data[$field] === null) {
            return '';
        }
        $value = $this->data[$field];
        if (is_array($value) || is_object($value)) {
            return null;
        }
        return (string)$value;
    }

    public function text($field, array $o = []) {
        $value = $this->raw($field);
        if ($value === null || !mb_check_encoding($value, 'UTF-8')) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return '';
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        if (empty($o['multiline'])) {
            $value = preg_replace('/[\n\t]+/', ' ', $value);
        }
        $value = trim($value);

        if ($value === '') {
            if (!empty($o['required'])) {
                $this->addError($field, $o['emptyMessage'] ?? MSG_REQUIRED);
            }
            return '';
        }
        $len = mb_strlen($value, 'UTF-8');
        if (isset($o['min']) && $len < $o['min']) {
            $this->addError($field, $o['minMessage'] ?? ('This field must be at least ' . $o['min'] . ' characters long.'));
        } elseif (isset($o['max']) && $len > $o['max']) {
            $this->addError($field, $o['maxMessage'] ?? ('This field must not exceed ' . $o['max'] . ' characters.'));
        } elseif (isset($o['pattern']) && !preg_match($o['pattern'], $value)) {
            $this->addError($field, $o['patternMessage'] ?? MSG_INVALID_OPERATION);
        }
        return $value;
    }

    public function message($field, array $o = []) {
        $max = $o['max'] ?? 2000;
        return $this->text($field, $o + [
            'multiline'    => true,
            'emptyMessage' => MSG_EMPTY,
            'max'          => $max,
            'maxMessage'   => MSG_TOO_LONG_MESSAGE . ' (Maximum ' . $max . ' characters.)',
        ]);
    }

    public function personName($field, array $o = []) {
        return $this->text($field, $o + [
            'required'       => true,
            'min'            => 2,
            'max'            => 100,
            'pattern'        => "/^[\\p{L}\\p{M}][\\p{L}\\p{M} .'\\x{2019}\\-]*$/u",
            'patternMessage' => MSG_NAME,
        ]);
    }

    public function email($field, array $o = []) {
        $value = $this->text($field, $o + ['required' => true, 'max' => 100, 'maxMessage' => 'Email address must not exceed 100 characters.']);
        if ($value === '' || $this->hasError($field)) {
            return $value;
        }
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->addError($field, MSG_EMAIL);
        }
        return strtolower($value);
    }

    public function phone($field, array $o = []) {
        $value = $this->text($field, $o + ['required' => true]);
        if ($value === '' || $this->hasError($field)) {
            return $value;
        }
        if (!isValidPhone($value)) {
            $this->addError($field, MSG_PHONE . ' (7 to 15 digits)');
        }
        return $value;
    }

    public function newPassword($field, array $messages = []) {
        $value = $this->raw($field);
        if ($value === null) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return '';
        }
        if (trim($value) === '') {
            $this->addError($field, $messages['required'] ?? MSG_REQUIRED);
        } elseif (strlen($value) < 8) {
            $this->addError($field, $messages['short'] ?? MSG_PASSWORD_SHORT);
        } elseif (strlen($value) > 12) {
            $this->addError($field, $messages['long'] ?? MSG_PASSWORD_LONG);
        } elseif (!preg_match('/^[A-Za-z0-9!@#$%^&*_-]+$/D', $value)
            || !preg_match('/[A-Z]/', $value)
            || !preg_match('/[a-z]/', $value)
            || !preg_match('/[0-9]/', $value)
            || !preg_match('/[!@#$%^&*_-]/', $value)
            || passwordHasWeakPattern($value)) {
            $this->addError($field, $messages['requirements'] ?? MSG_PASSWORD_WEAK);
        }
        return $value;
    }

    public function loginPassword($field) {
        $value = $this->raw($field);
        if ($value === null || trim($value) === '') {
            $this->addError($field, MSG_REQUIRED);
            return '';
        }
        return $value;
    }

    public function confirmation($field, $expected, array $messages = []) {
        $value = $this->raw($field);
        if ($value === null || $value === '') {
            $this->addError($field, $messages['required'] ?? MSG_REQUIRED);
        } elseif (!hash_equals((string)$expected, $value)) {
            $this->addError($field, $messages['mismatch'] ?? MSG_PASSWORD_MISMATCH);
        }
        return $value;
    }

    public function int($field, array $o = []) {
        $value = $this->raw($field);
        $message = $o['message'] ?? 'Please enter a whole number.';
        if ($value === null) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            if ($o['required'] ?? true) {
                $this->addError($field, MSG_REQUIRED);
            }
            return null;
        }
        if (!preg_match('/^-?\d{1,10}$/', $value)) {
            $this->addError($field, $message);
            return null;
        }
        $int = (int)$value;
        if (isset($o['min']) && $int < $o['min']) {
            $this->addError($field, $o['minMessage'] ?? $message);
            return null;
        }
        if (isset($o['max']) && $int > $o['max']) {
            $this->addError($field, $o['maxMessage'] ?? ('Value must not be greater than ' . number_format($o['max']) . '.'));
            return null;
        }
        return $int;
    }

    public function id($field) {
        return $this->int($field, ['min' => 1, 'max' => 2147483647, 'message' => MSG_INVALID_OPERATION, 'minMessage' => MSG_INVALID_OPERATION, 'maxMessage' => MSG_INVALID_OPERATION]);
    }

    public function money($field, array $o = []) {
        $value = $this->raw($field);
        if ($value === null) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            if ($o['required'] ?? true) {
                $this->addError($field, MSG_REQUIRED);
            }
            return null;
        }
        if ($value[0] === '-') {
            $this->addError($field, $o['negativeMessage'] ?? 'Amount cannot be negative.');
            return null;
        }
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value)) {
            $this->addError($field, 'Please enter a valid amount with up to 2 decimal places.');
            return null;
        }
        $amount = round((float)$value, 2);
        if (isset($o['min']) && $amount < $o['min']) {
            $this->addError($field, $o['minMessage'] ?? ('Amount must be at least ' . number_format($o['min'], 2) . '.'));
            return null;
        }
        if (isset($o['max']) && $amount > $o['max']) {
            $this->addError($field, $o['maxMessage'] ?? ('Amount must not exceed ' . number_format($o['max'], 2) . '.'));
            return null;
        }
        return $amount;
    }

    public function choice($field, array $allowed, array $o = []) {
        $value = $this->raw($field);
        if ($value === null) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            if ($o['required'] ?? true) {
                $this->addError($field, $o['requiredMessage'] ?? MSG_REQUIRED);
            }
            return null;
        }
        if (!in_array($value, array_map('strval', $allowed), true)) {
            $this->addError($field, $o['message'] ?? MSG_INVALID_CHOICE);
            return null;
        }
        return $value;
    }
}

const UPLOAD_MAX_BYTES = 5242880;

function allowedImageTypes($includeGif = true) {
    $types = [
        'image/jpeg'     => 'jpg',
        'image/png'      => 'png',
        'image/webp'     => 'webp',
        'image/heic'     => 'heic',
        'image/heif'     => 'heif',
        'image/avif'     => 'avif',
        'image/bmp'      => 'bmp',
        'image/x-ms-bmp' => 'bmp',
        'image/tiff'     => 'tiff',
    ];
    if ($includeGif) {
        $types['image/gif'] = 'gif';
    }
    return $types;
}

function detectMimeType($path) {
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        if ($mime) return strtolower($mime);
    }
    if (function_exists('mime_content_type')) {
        $mime = @mime_content_type($path);
        if ($mime) return strtolower($mime);
    }
    $info = @getimagesize($path);
    return $info ? strtolower($info['mime']) : '';
}

function checkImageUpload($field, array $allowedTypes, $maxBytes = UPLOAD_MAX_BYTES, $required = false) {
    $acceptedList = strtoupper(implode(', ', array_unique(array_values($allowedTypes))));
    $typeError = MSG_FILE_TYPE . ' (Accepted: ' . $acceptedList . '.)';
    $result = ['present' => false, 'error' => null, 'tmp' => null, 'ext' => null];
    $file = $_FILES[$field] ?? null;

    if (!$file || !isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        if ($required) {
            $result['error'] = MSG_REQUIRED;
        }
        return $result;
    }
    $result['present'] = true;

    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || (int)$file['size'] > $maxBytes) {
        $result['error'] = MSG_FILE_SIZE . ' (Maximum ' . round($maxBytes / 1048576) . ' MB.)';
        return $result;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        logAppError('Upload failed', 'PHP upload error code ' . $file['error']);
        $result['error'] = 'The file could not be uploaded. Please try again.';
        return $result;
    }
    if ((int)$file['size'] <= 0) {
        $result['error'] = $typeError;
        return $result;
    }

    $mime = detectMimeType($file['tmp_name']);
    if (!isset($allowedTypes[$mime])) {
        $result['error'] = $typeError;
        return $result;
    }
    $parsable = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp', 'image/tiff'];
    if (in_array($mime, $parsable, true)) {
        $size = @getimagesize($file['tmp_name']);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            $result['error'] = $typeError;
            return $result;
        }
        $gdTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];
        if (in_array($mime, $gdTypes, true) && function_exists('imagecreatefromstring') && (int)$file['size'] <= $maxBytes) {
            $image = @imagecreatefromstring((string)file_get_contents($file['tmp_name']));
            if ($image === false) {
                $result['error'] = $typeError;
                return $result;
            }
            imagedestroy($image);
        }
    }

    $result['tmp'] = $file['tmp_name'];
    $result['ext'] = $allowedTypes[$mime];
    return $result;
}

function receiptUploadDirectory() {
    return __DIR__ . '/../assets/uploads/receipts';
}

function pathIsWithinDirectory($path, $directory) {
    $normalizedPath = rtrim(str_replace('\\', '/', $path), '/') . '/';
    $normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/') . '/';
    $position = DIRECTORY_SEPARATOR === '\\'
        ? stripos($normalizedPath, $normalizedDirectory)
        : strpos($normalizedPath, $normalizedDirectory);

    return $position === 0;
}

function ensureReceiptUploadDirectory() {
    $directory = receiptUploadDirectory();
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        logAppError('Receipt upload directory is not writable', $directory);
        throw new UserFacingException('The file could not be saved. Please try again later.', 500);
    }

    $realDirectory = realpath($directory);
    $appRoot = realpath(__DIR__ . '/..');
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (
        $realDirectory === false
        || $appRoot === false
        || is_link($directory)
        || !pathIsWithinDirectory($realDirectory, $appRoot)
        || ($documentRoot !== false && !pathIsWithinDirectory($realDirectory, $documentRoot))
    ) {
        logAppError('Receipt upload directory is invalid', $directory);
        throw new UserFacingException('The file could not be saved. Please try again later.', 500);
    }

    return $realDirectory;
}

function receiptFilenameFromStoredPath($storedPath) {
    $prefix = 'assets/uploads/receipts/';
    if (!is_string($storedPath) || strpos($storedPath, $prefix) !== 0) {
        return null;
    }

    $filename = substr($storedPath, strlen($prefix));
    if (!preg_match('/\Agcash_[A-Za-z0-9_-]{1,120}\.(?:jpe?g|png|webp|heic|heif|avif|bmp|tiff)\z/i', $filename)) {
        return null;
    }

    return $filename;
}

function storeCheckedUpload(array $checked, $subDir, $prefix) {
    $relativeDir = 'assets/uploads/' . $subDir . '/';
    $isReceipt = $subDir === 'receipts';
    $absoluteDir = $isReceipt
        ? ensureReceiptUploadDirectory()
        : __DIR__ . '/../' . $relativeDir;
    $directoryMode = 0755;
    if (!is_dir($absoluteDir) && !@mkdir($absoluteDir, $directoryMode, true)) {
        logAppError('Upload directory not writable', $absoluteDir);
        throw new UserFacingException('The file could not be saved. Please try again later.', 500);
    }
    $filename = $prefix . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $checked['ext'];
    $absolutePath = rtrim($absoluteDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($checked['tmp'], $absolutePath)) {
        logAppError('move_uploaded_file failed', $absolutePath);
        throw new UserFacingException('The file could not be saved. Please try again later.', 500);
    }
    @chmod($absolutePath, 0644);
    return $relativeDir . $filename;
}

function deleteStoredUpload($relativePath) {
    $receiptFilename = receiptFilenameFromStoredPath($relativePath);
    if ($receiptFilename !== null) {
        $receiptDirectory = realpath(receiptUploadDirectory());
        $appRoot = realpath(__DIR__ . '/..');
        if (
            $receiptDirectory === false
            || $appRoot === false
            || is_link(receiptUploadDirectory())
            || !pathIsWithinDirectory($receiptDirectory, $appRoot)
        ) {
            return;
        }

        $absoluteReceiptPath = $receiptDirectory . DIRECTORY_SEPARATOR . $receiptFilename;
        $realReceiptPath = realpath($absoluteReceiptPath);
        if (
            $realReceiptPath !== false
            && is_file($realReceiptPath)
            && !is_link($absoluteReceiptPath)
            && pathIsWithinDirectory($realReceiptPath, $receiptDirectory)
        ) {
            @unlink($absoluteReceiptPath);
        }
        return;
    }

    if ($relativePath && strpos($relativePath, 'assets/uploads/') === 0 && strpos($relativePath, '..') === false) {
        $absolute = __DIR__ . '/../' . $relativePath;
        if (is_file($absolute)) {
            @unlink($absolute);
        }
    }
}

const LOGIN_MAX_ATTEMPTS   = 5;
const LOGIN_WINDOW_MINUTES = 15;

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
