<?php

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
    $appRoot = realpath(__DIR__ . '/../..');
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
