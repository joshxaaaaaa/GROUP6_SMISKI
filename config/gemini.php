<?php
/**
 * Minimal Google Gemini API client (generateContent over REST, plain cURL).
 *
 * The API key lives in config/gemini.local.php (not committed; copy gemini.local.example.php)
 * or in the GEMINI_API_KEY environment variable. It is only ever used server-side.
 */

const GEMINI_API_BASE = 'https://generativelanguage.googleapis.com/v1beta/';
const GEMINI_DEFAULT_MODEL = 'gemini-3.5-flash-lite';

class GeminiException extends RuntimeException {
    /** HTTP status from Gemini (0 = network error). */
    public $httpStatus;

    public function __construct(string $message, int $httpStatus = 0) {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }

    public function isRateLimited(): bool {
        return $this->httpStatus === 429;
    }

    public function isTimeout(): bool {
        return $this->httpStatus === 408;
    }
}

function geminiConfig(): array {
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $local = [];
    $file = __DIR__ . '/gemini.local.php';
    if (is_file($file)) {
        $loaded = require $file;
        if (is_array($loaded)) {
            $local = $loaded;
        }
    }
    $pick = function ($key, $env, $default = '') use ($local) {
        $value = $local[$key] ?? '';
        if ((!is_string($value) || trim($value) === '') && $env !== null && getenv($env) !== false) {
            $value = getenv($env);
        }
        $value = is_string($value) ? trim($value) : '';
        return $value === '' ? $default : $value;
    };
    $model = $pick('model', 'GEMINI_MODEL', GEMINI_DEFAULT_MODEL);
    $thinking = strtolower($pick('thinking_level', null));
    $config = [
        'api_key' => $pick('api_key', 'GEMINI_API_KEY'),
        'model' => preg_match('/^[a-z0-9][a-z0-9.\-]{1,80}$/', $model) ? $model : GEMINI_DEFAULT_MODEL,
        'thinking_level' => in_array($thinking, ['minimal', 'low', 'medium', 'high'], true) ? $thinking : '',
        'max_output_tokens' => max(256, min(8192, (int)($local['max_output_tokens'] ?? 2048))),
        'timeout' => max(5, min(60, (int)($local['timeout'] ?? 20))),
        // Testing only: point the client at a local Gemini mock. Ignored unless it is a localhost URL.
        'api_base' => preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?/#', (string)($local['api_base'] ?? '')) ? (string)$local['api_base'] : '',
    ];
    return $config;
}

function geminiEnabled(): bool {
    return (bool)preg_match('/^[A-Za-z0-9_\-]{20,}$/', geminiConfig()['api_key']);
}

/**
 * Calls models/{model}:generateContent and returns the decoded response.
 *
 * @param array $contents  Conversation turns: [['role' => 'user'|'model', 'parts' => [...]], ...]
 * @throws GeminiException
 */
function geminiGenerateContent(array $contents, string $systemInstruction = '', array $functionDeclarations = [], string $toolMode = 'AUTO', ?int $timeout = null): array {
    $config = geminiConfig();
    if (!geminiEnabled()) {
        throw new GeminiException('Gemini is not configured.');
    }

    $body = ['contents' => $contents];
    if ($systemInstruction !== '') {
        $body['systemInstruction'] = ['parts' => [['text' => $systemInstruction]]];
    }
    if ($functionDeclarations) {
        $body['tools'] = [['functionDeclarations' => $functionDeclarations]];
        // AUTO lets the model call tools; NONE forces a plain-text answer.
        $body['toolConfig'] = ['functionCallingConfig' => ['mode' => $toolMode === 'NONE' ? 'NONE' : 'AUTO']];
    }
    $generation = ['maxOutputTokens' => $config['max_output_tokens']];
    if ($config['thinking_level'] !== '') {
        $generation['thinkingConfig'] = ['thinkingLevel' => strtoupper($config['thinking_level'])];
    }
    $body['generationConfig'] = $generation;

    $url = ($config['api_base'] ?: GEMINI_API_BASE) . 'models/' . rawurlencode($config['model']) . ':generateContent';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $config['api_key'],
        ],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => max(3, min($config['timeout'], $timeout ?? $config['timeout'])),
        CURLOPT_USERAGENT => 'ProjectSmiski-SMIS/1.0',
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);
    curl_close($ch);

    if ($raw === false) {
        // 408 = Gemini did not answer in time; 0 = could not connect (DNS, SSL, network).
        throw new GeminiException('Gemini request failed: ' . $curlError, $curlErrno === CURLE_OPERATION_TIMEDOUT ? 408 : 0);
    }
    $json = json_decode((string)$raw, true);
    if ($status < 200 || $status >= 300 || !is_array($json)) {
        $detail = is_array($json) && isset($json['error']['message'])
            ? ($json['error']['status'] ?? '') . ' ' . $json['error']['message']
            : substr((string)$raw, 0, 300);
        throw new GeminiException('Gemini returned HTTP ' . $status . ': ' . trim($detail), $status);
    }
    return $json;
}
