<?php
/**
 * Chatbot endpoint: POST {"message": "...", "role": "student"|"faculty", "history": [...]} as JSON
 * with the X-CSRF-Token header from chatbot_widget.php. Returns a JSON reply.
 *
 * The user is identified only from the login session (registration_no for
 * students, fid for faculty); the "role" field just picks which session to
 * use when both are present, and is ignored if that session is missing.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function chatbot_respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    chatbot_respond(405, ['error' => 'Use POST.']);
}

$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['chatbot_csrf']) || !hash_equals($_SESSION['chatbot_csrf'], $token)) {
    chatbot_respond(403, ['error' => 'Your session has expired. Please reload the page.']);
}

$input = json_decode(file_get_contents('php://input'), true);
$message = is_array($input) ? trim((string) ($input['message'] ?? '')) : '';
$requested = is_array($input) ? (string) ($input['role'] ?? '') : '';
// Earlier turns of this chat (only used to give the LLM context for follow-up questions).
$history = [];
foreach (array_slice(is_array($input['history'] ?? null) ? $input['history'] : [], -6) as $turn) {
    if (is_array($turn) && is_string($turn['text'] ?? null)) {
        $history[] = ['from' => ($turn['from'] ?? '') === 'user' ? 'user' : 'bot', 'text' => mb_substr($turn['text'], 0, 400)];
    }
}

if ($message === '') {
    chatbot_respond(400, ['error' => 'Please type a question.']);
}
if (mb_strlen($message) > 300) {
    chatbot_respond(400, ['error' => 'Please keep questions under 300 characters.']);
}

// Which logged-in identity to answer for.
$roles = [];
if (!empty($_SESSION['registration_no'])) { $roles['student'] = (string) $_SESSION['registration_no']; }
if (!empty($_SESSION['fid']))             { $roles['faculty'] = (string) $_SESSION['fid']; }
if (!$roles) {
    chatbot_respond(401, ['error' => 'Please log in to use the assistant.']);
}
$role = isset($roles[$requested]) ? $requested : array_key_first($roles);

// Simple rate limit: 20 messages per minute per session.
$now = time();
$_SESSION['chatbot_hits'] = array_values(array_filter($_SESSION['chatbot_hits'] ?? [], fn ($t) => $t > $now - 60));
if (count($_SESSION['chatbot_hits']) >= 20) {
    chatbot_respond(429, ['error' => 'You are sending messages too quickly. Please wait a minute.']);
}
$_SESSION['chatbot_hits'][] = $now;
$user_id = $roles[$role];
session_write_close(); // don't block other page loads while we query

require_once __DIR__ . '/../connection/connection.php';
require_once __DIR__ . '/chatbot_engine.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $con->set_charset('utf8mb4');
    chatbot_respond(200, chatbot_reply($con, $role, $user_id, $message, $history));
} catch (Throwable $e) {
    error_log('Chatbot error: ' . $e->getMessage());
    chatbot_respond(500, ['error' => 'Something went wrong while looking that up. Please try again.']);
}
