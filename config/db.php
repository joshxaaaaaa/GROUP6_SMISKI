<?php


if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/store.php';

$dbLocalConfig = [];
$dbLocalConfigPath = __DIR__ . '/db.local.php';
if (is_file($dbLocalConfigPath)) {
    $loadedDbConfig = require $dbLocalConfigPath;
    if (is_array($loadedDbConfig)) {
        $dbLocalConfig = $loadedDbConfig;
    }
}
$dbConfigValue = static function (string $environmentName, string $localKey, string $default) use ($dbLocalConfig): string {
    $environmentValue = getenv($environmentName);
    if ($environmentValue !== false) {
        return $environmentValue;
    }
    $localValue = $dbLocalConfig[$localKey] ?? null;
    return is_scalar($localValue) ? (string)$localValue : $default;
};

define('DB_HOST', $dbConfigValue('DB_HOST', 'host', 'localhost'));
define('DB_PORT', $dbConfigValue('DB_PORT', 'port', '3306'));
define('DB_USER', $dbConfigValue('DB_USER', 'user', ''));
define('DB_PASS', $dbConfigValue('DB_PASS', 'pass', ''));
define('DB_NAME', $dbConfigValue('DB_NAME', 'name', 'db_smiski'));
define('DB_CHARSET', 'utf8mb4');

function seedMissingProductImages(PDO $db) {
    static $seeded = false;
    if ($seeded) {
        return;
    }
    $seeded = true;

    $directory = __DIR__ . '/../assets/uploads/products/';
    $files = glob($directory . '*.{png,jpg,jpeg,webp}', GLOB_BRACE);
    if (!is_array($files)) {
        return;
    }

    $normalize = function ($value) {
        $value = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        return preg_replace('/[^a-z0-9]/', '', $value) ?: '';
    };

    $imageByName = [];
    foreach ($files as $file) {
        $stem = pathinfo($file, PATHINFO_FILENAME);
        $imageByName[$normalize($stem)] = 'assets/uploads/products/' . basename($file);
    }

    try {
        $products = $db->query("SELECT id, name, image FROM products")->fetchAll(PDO::FETCH_ASSOC);
        $update = $db->prepare("UPDATE products SET image = ? WHERE id = ?");
        foreach ($products as $product) {
            if (!empty($product['image'])) {
                continue;
            }
            $key = $normalize($product['name']);
            if (isset($imageByName[$key])) {
                $update->execute([$imageByName[$key], (int)$product['id']]);
            }
        }
    } catch (PDOException $e) {
        logAppError('Product image association failed', $e);
    }
}

function ensureProductAvailabilityOverrideColumn(PDO $db): void {
    $column = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'availability_override'");
    $column->execute();
    if ((int)$column->fetchColumn() === 0) {
        $db->exec("ALTER TABLE products ADD COLUMN availability_override ENUM('pre_order', 'restocking') NULL DEFAULT NULL AFTER stock_quantity");
    }
}

function ensureOrderItemStockDeductedQuantityColumn(PDO $db): void {
    $column = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'stock_deducted_quantity'");
    $column->execute();
    if ((int)$column->fetchColumn() === 0) {
        $db->exec("ALTER TABLE order_items ADD COLUMN stock_deducted_quantity INT NULL DEFAULT NULL AFTER quantity");
    }
}

function ensureOrderCustomerReceivedAtColumn(PDO $db): void {
    $column = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'customer_received_at'");
    $column->execute();
    if ((int)$column->fetchColumn() === 0) {
        $db->exec("ALTER TABLE orders ADD COLUMN customer_received_at TIMESTAMP NULL DEFAULT NULL");
    }
}

function getDB() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            logAppError('Database connection failed', $e);
            if (isApiRequest()) {
                jsonResponse(503, ['success' => false, 'message' => MSG_SERVER_ERROR]);
            }
            renderErrorPage(503, MSG_SERVER_ERROR);
            exit;
        }
        try {
            $column = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'profile_picture'")->fetchColumn();
            if ((int)$column === 0) {
                $pdo->exec("ALTER TABLE users ADD COLUMN profile_picture VARCHAR(255) NULL AFTER address");
            }
        } catch (PDOException $e) {
            logAppError('Profile picture schema check failed', $e);
        }
        try {
            ensureProductAvailabilityOverrideColumn($pdo);
        } catch (PDOException $e) {
            logAppError('Product availability schema migration failed', $e);
            throw $e;
        }
        try {
            ensureOrderItemStockDeductedQuantityColumn($pdo);
        } catch (PDOException $e) {
            logAppError('Order inventory schema migration failed', $e);
            throw $e;
        }
        try {
            ensureOrderCustomerReceivedAtColumn($pdo);
        } catch (PDOException $e) {
            logAppError('Order receipt schema migration failed', $e);
            throw $e;
        }
        seedMissingProductImages($pdo);
    }
    return $pdo;
}


function logActivity($userId, $action, $description) {
    try {
        $db = getDB();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $db->prepare("INSERT INTO activity_logs (user_id, action, description, ip_address) VALUES (?, ?, ?, ?)");
        $stmt->execute([$userId, $action, $description, $ip]);
    } catch (Exception $e) {
        logAppError('Activity log write failed', $e);
    }
}


function isCustomerLoggedIn() {
    return isset($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'customer';
}


function isAdminLoggedIn() {
    return isset($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'admin';
}


function sanitize($data) {
    return htmlspecialchars(trim($data ?? ''), ENT_QUOTES, 'UTF-8');
}


function isValidPhone($phone) {
    return is_string($phone) && preg_match('/^[0-9]{7,15}$/', $phone) === 1;
}


function generateFormToken($form) {
    $token = bin2hex(random_bytes(16));
    if (!isset($_SESSION['form_tokens'][$form]) || !is_array($_SESSION['form_tokens'][$form])) {
        $_SESSION['form_tokens'][$form] = [];
    }
    $_SESSION['form_tokens'][$form][] = $token;
    $_SESSION['form_tokens'][$form] = array_slice($_SESSION['form_tokens'][$form], -10);
    return $token;
}

function consumeFormToken($form, $token) {
    $token = (string)$token;
    $tokens = $_SESSION['form_tokens'][$form] ?? [];
    if ($token === '' || !is_array($tokens)) {
        return false;
    }
    $index = array_search($token, $tokens, true);
    if ($index === false) {
        return false;
    }
    unset($tokens[$index]);
    $_SESSION['form_tokens'][$form] = array_values($tokens);
    return true;
}


require_once __DIR__ . '/cart.php';

function enforceCurrentPolicyConsent(): void
{
    if (PHP_SAPI === 'cli' || !isCustomerLoggedIn() || isAdminLoggedIn()) {
        return;
    }

    $scriptPath = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    $customerPath = realpath(__DIR__ . '/../customer');
    if ($scriptPath === false || $customerPath === false) {
        return;
    }

    $scriptPath = strtolower(str_replace('\\', '/', $scriptPath));
    $customerPrefix = rtrim(strtolower(str_replace('\\', '/', $customerPath)), '/') . '/';
    if (strpos($scriptPath, $customerPrefix) !== 0) {
        return;
    }

    $page = basename($scriptPath);
    if (in_array($page, ['consent.php', 'terms.php', 'privacy.php', 'logout.php'], true)) {
        return;
    }

    require_once __DIR__ . '/policy_consent.php';

    try {
        if (!hasCurrentPolicyConsent(getDB(), (int)$_SESSION['user_id'])) {
            if (isApiRequest()) {
                jsonResponse(403, [
                    'success' => false,
                    'message' => 'Please review and accept the current Terms of Service and Privacy Policy to continue.',
                    'redirect' => 'consent.php'
                ]);
            }

            header('Location: consent.php');
            exit;
        }
    } catch (Throwable $e) {
        error_log('Policy consent gate failed (' . get_class($e) . ').');
        renderErrorPage(503, MSG_SERVER_ERROR);
        exit;
    }
}

enforceRequestAuthorization();

enforceCurrentPolicyConsent();

enforceCsrfOnPost();
