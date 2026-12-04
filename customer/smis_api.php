<?php
/**
 * JSON endpoint for the SMIS chat widget.
 *
 * GET  ?action=history          -> the visitor's current conversation
 * POST action=send, message     -> SMIS's reply (POSTs need the CSRF token, checked in config/db.php)
 * POST action=reset             -> start a new conversation
 * POST action=handoff, note     -> send the chat to the store team (signed-in customers)
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/smis.php';

if (!smisAvailableHere()) {
    jsonResponse(503, ['success' => false, 'disabled' => true, 'message' => SMIS_MSG_UNAVAILABLE]);
}

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($method === 'POST' ? ($_POST['action'] ?? '') : ($_GET['action'] ?? ''));
$userId = smisCurrentUserId();

function smisPublicMessage(array $row): array {
    return ['role' => $row['role'], 'text' => (string)$row['content'], 'error' => (bool)(int)$row['is_error']];
}

try {
    if ($method === 'GET' && $action === 'history') {
        $conv = smisLoadConversation($db, false);
        jsonResponse(200, [
            'success' => true,
            'signed_in' => $userId !== null,
            'handed_off' => $conv !== null && $conv['handed_off_message_id'] !== null,
            'messages' => $conv ? array_map('smisPublicMessage', smisTranscript($db, (int)$conv['id'])) : [],
        ]);
    }

    if ($method !== 'POST') {
        jsonResponse(405, ['success' => false, 'message' => MSG_INVALID_OPERATION]);
    }

    if ($action === 'reset') {
        unset($_SESSION['smis_conversation_id']);
        jsonResponse(200, ['success' => true]);
    }

    if ($action === 'handoff') {
        if ($userId === null) {
            jsonResponse(401, ['success' => false, 'message' => 'Please log in so our team can reply to you, or use the Contact Us form.']);
        }
        $note = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)($_POST['note'] ?? '')) ?? '');
        if (mb_strlen($note) > SMIS_MAX_NOTE_LENGTH) {
            jsonResponse(422, ['success' => false, 'message' => 'Please keep your note under ' . SMIS_MAX_NOTE_LENGTH . ' characters.']);
        }
        $conv = smisLoadConversation($db, true);
        if ($conv['handed_off_message_id'] !== null && $note === '') {
            jsonResponse(200, ['success' => true, 'message' => 'Our team already has this chat. Their reply will appear in My Messages.']);
        }
        try {
            smisHandOff($db, $conv, $userId, $note);
        } catch (SmisException $e) {
            jsonResponse(429, ['success' => false, 'message' => $e->getMessage()]);
        }
        jsonResponse(200, ['success' => true, 'message' => 'Done! Our team has your chat and will reply in My Messages, usually within a day.']);
    }

    if ($action !== 'send') {
        jsonResponse(400, ['success' => false, 'message' => MSG_INVALID_OPERATION]);
    }

    $message = (string)($_POST['message'] ?? '');
    $message = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? '');
    if ($message === '') {
        jsonResponse(422, ['success' => false, 'message' => 'Please type a message for SMIS.']);
    }
    if (mb_strlen($message) > SMIS_MAX_MESSAGE_LENGTH) {
        jsonResponse(422, ['success' => false, 'message' => 'Please keep your message under ' . SMIS_MAX_MESSAGE_LENGTH . ' characters.']);
    }

    $limitError = smisRateLimitError($db, $userId);
    if ($limitError !== null) {
        jsonResponse(429, ['success' => false, 'message' => $limitError]);
    }

    $conv = smisLoadConversation($db, true);
    $conversationId = (int)$conv['id'];
    $userMessageId = smisSaveMessage($db, $conversationId, 'user', $message);
    $history = smisModelHistory($db, $conversationId, $userMessageId);

    // Gemini can take several seconds: release the session lock so the rest of the site stays responsive,
    // allow enough PHP time for the reply deadline, and finish saving even if the visitor leaves the page.
    session_write_close();
    @set_time_limit(SMIS_REPLY_DEADLINE_SECONDS + 20);
    ignore_user_abort(true);

    if (random_int(1, 50) === 1) {
        try {
            smisPurgeExpired($db);
        } catch (Exception $e) {
            logAppError('SMIS retention purge failed', $e);
        }
    }

    try {
        $reply = smisGenerateReply($db, $history, $message, $userId);
    } catch (Throwable $e) {
        // Any failure (Gemini down, slow, rate-limited, or a bug) ends as a friendly message in the chat;
        // the failed question is marked so it is not sent to Gemini as memory later.
        logAppError('SMIS Gemini request failed', $e);
        $status = $e instanceof GeminiException ? $e->httpStatus : -1;
        if ($e instanceof GeminiException && ($e->isRateLimited() || $e->httpStatus === 503)) {
            $friendly = SMIS_MSG_BUSY;
        } elseif ($e instanceof GeminiException && $e->isTimeout()) {
            $friendly = SMIS_MSG_SLOW;
        } else {
            $friendly = SMIS_MSG_UNAVAILABLE;
        }
        $db->prepare('UPDATE smis_messages SET is_error = 1 WHERE id = ?')->execute([$userMessageId]);
        smisSaveMessage($db, $conversationId, 'assistant', $friendly, ['is_error' => true]);
        logActivity($userId, 'SMIS_ERROR', mb_substr('SMIS reply failed (' . ($status === -1 ? get_class($e) : 'HTTP ' . $status) . ')', 0, 255));
        jsonResponse($status === 429 ? 429 : ($status === 408 ? 504 : 502), ['success' => false, 'message' => $friendly]);
    }

    smisSaveMessage($db, $conversationId, 'assistant', $reply['text'], [
        'tools' => $reply['tools'],
        'prompt_tokens' => $reply['prompt_tokens'],
        'output_tokens' => $reply['output_tokens'],
    ]);

    jsonResponse(200, [
        'success' => true,
        'reply' => ['text' => $reply['text'], 'cards' => $reply['cards'], 'links' => $reply['links']],
    ]);
} catch (Throwable $e) {
    logAppError('SMIS endpoint failed', $e);
    jsonResponse(500, ['success' => false, 'message' => SMIS_MSG_UNAVAILABLE]);
}
