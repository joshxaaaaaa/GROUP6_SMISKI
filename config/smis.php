<?php
require_once __DIR__ . '/gemini.php';

const SMIS_NAME = 'SMIS';
const SMIS_MAX_MESSAGE_LENGTH = 500;
const SMIS_MAX_NOTE_LENGTH = 500;
const SMIS_HISTORY_MESSAGES = 20;
const SMIS_MAX_TOOL_ROUNDS = 4;
const SMIS_MAX_REPLY_LENGTH = 2000;
const SMIS_MAX_CARDS = 4;
const SMIS_REPLY_DEADLINE_SECONDS = 25;
const SMIS_RATE_WINDOW_MINUTES = 10;
const SMIS_RATE_MAX_PER_WINDOW = 15;
const SMIS_RATE_MAX_PER_DAY = 100;
const SMIS_GLOBAL_DAILY_LIMIT = 2000;
const SMIS_DEFAULT_RETENTION_DAYS = 90;

const SMIS_MSG_UNAVAILABLE = 'SMIS is taking a break right now. Please try again in a little while, or use Contact Us to reach our team.';
const SMIS_MSG_SLOW = 'SMIS took too long to answer. Please try again, or ask in a simpler way.';
const SMIS_MSG_BUSY = 'SMIS is getting a lot of questions right now. Please wait a minute and try again.';
const SMIS_MSG_BLOCKED = "Sorry, I can't help with that. I can help with Smiski products, your orders, and store questions.";

class SmisException extends RuntimeException {}

require_once __DIR__ . '/smis/conversation.php';
require_once __DIR__ . '/smis/prompts.php';
require_once __DIR__ . '/smis/tool_declarations.php';
require_once __DIR__ . '/smis/product_tools.php';
require_once __DIR__ . '/smis/order_tools.php';
require_once __DIR__ . '/smis/recommendation_tools.php';
require_once __DIR__ . '/smis/customer_tools.php';
require_once __DIR__ . '/smis/support_tools.php';
require_once __DIR__ . '/smis/responses.php';
