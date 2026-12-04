<?php
// Copy this file to config/gemini.local.php and fill in your Gemini API key.
// gemini.local.php is ignored by git: never commit real keys.
// Key: Google AI Studio (https://aistudio.google.com) > Get API key.
// Hosts that use environment variables can set GEMINI_API_KEY and GEMINI_MODEL instead.
return [
    // Gemini API key. Server-side only: never put it in JavaScript.
    'api_key' => '',

    // Model ID. A fast, low-cost stable model is enough for a shop assistant.
    // Current models: https://ai.google.dev/gemini-api/docs/models
    'model' => 'gemini-3.5-flash-lite',

    // How much the model "thinks" before answering: 'minimal', 'low', 'medium' or 'high'.
    // Leave blank to use the model's default (needed for older models that do not support it).
    'thinking_level' => 'low',

    // Upper limit for one reply, in tokens (includes thinking tokens).
    'max_output_tokens' => 2048,

    // Timeout for one Gemini request, in seconds. A whole SMIS reply is capped at 25 seconds.
    'timeout' => 20,
];
