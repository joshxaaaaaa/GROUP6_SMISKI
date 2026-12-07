<?php

$defaults = [
    'host' => 'smtp.gmail.com',
    'username' => '',
    'password' => '',
    'port' => 587,
    'from_email' => '',
    'from_name' => 'Project Smiski',
];

$localConfig = [];
$localConfigPath = __DIR__ . '/mail.local.php';
if (is_file($localConfigPath)) {
    $loadedConfig = require $localConfigPath;
    if (is_array($loadedConfig)) {
        $localConfig = $loadedConfig;
    }
}

$config = array_merge($defaults, $localConfig);
foreach ([
    'MAIL_HOST' => 'host',
    'MAIL_USERNAME' => 'username',
    'MAIL_PASSWORD' => 'password',
    'MAIL_PORT' => 'port',
    'MAIL_FROM_EMAIL' => 'from_email',
] as $environmentName => $configKey) {
    $environmentValue = getenv($environmentName);
    if ($environmentValue !== false) {
        $config[$configKey] = $environmentValue;
    }
}

if (!is_numeric($config['port'])) {
    throw new RuntimeException('Invalid SMTP port configuration.');
}
$config['port'] = (int)$config['port'];
if (is_string($config['password'])) {
    $config['password'] = trim($config['password']);
}

return $config;
