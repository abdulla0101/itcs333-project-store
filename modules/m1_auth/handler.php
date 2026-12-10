<?php
declare(strict_types=1);

/**
 * m1_auth handler: register, login, logout, me.
 * Contract: contracts/auth.md
 */

$rest = trim($GLOBALS['__route']['rest'] ?? '', '/');
$method = $_SERVER['REQUEST_METHOD'];

if (!isset($_SESSION)) {
    session_start();
}

$pdo = db();

// Read the JSON body (Chapter 4.3: php://input + json_decode)
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}

// Small helper: send a JSON success response (Chapter 4.1: header + json_encode)
function reply($status, $data)
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// Only accept real strings; anything else (array, number, null) becomes ''
function m1_string($value, bool $trim = false): string
{
    if (!is_string($value)) {
        return '';
    }
    return $trim ? trim($value) : $value;
}

switch ($rest) {

    // ---------------- POST /api/auth/register ----------------
    case 'register':
        if ($method !== 'POST') {
            send_error(405, 'METHOD_NOT_ALLOWED');
        }

        $username = m1_string($input['username'] ?? null, true);
        $password = m1_string($input['password'] ?? null);
        $is_admin = (isset($input['is_admin']) && $input['is_admin'] == 1) ? 1 : 0;

        // Server-side validation -> 422 with per-field messages
        $fields = [];
        if ($username === '') {
            $fields['username'] = 'required';
        }
        if ($password === '') {
            $fields['password'] = 'required';
        }
        if (!empty($fields)) {
            send_error(422, 'VALIDATION', ['fields' => $fields]);
        }

        // Duplicate username -> 409
        $check = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $check->execute([$username]);
        if ($check->fetch()) {
            send_error(409, 'USERNAME_TAKEN');
        }

        // Insert (contract requires password_hash)
        $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, is_admin) VALUES (?, ?, ?)");
        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $is_admin]);

        // Fetch the new row (username is unique)
        $stmt = $pdo->prepare("SELECT id, username, is_admin FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        reply(201, [
            'id' => (int)$user['id'],
            'username' => $user['username'],
            'is_admin' => (int)$user['is_admin'],
        ]);
        break;

    // ---------------- POST /api/auth/login ----------------
    case 'login':
        if ($method !== 'POST') {
            send_error(405, 'METHOD_NOT_ALLOWED');
        }

        $username = m1_string($input['username'] ?? null, true);
        $password = m1_string($input['password'] ?? null);

        if ($username === '' || $password === '') {
            send_error(401, 'INVALID_CREDENTIALS');
        }

        $stmt = $pdo->prepare("SELECT id, username, password_hash, is_admin FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            send_error(401, 'INVALID_CREDENTIALS');
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['username'] = $user['username'];

        reply(200, [
            'id' => (int)$user['id'],
            'username' => $user['username'],
            'is_admin' => (int)$user['is_admin'],
            'token' => session_id(),
        ]);
        break;

    // ---------------- POST /api/auth/logout ----------------
    case 'logout':
        if ($method !== 'POST') {
            send_error(405, 'METHOD_NOT_ALLOWED');
        }
        session_destroy();
        reply(200, ['ok' => true]);
        break;

    // ---------------- GET /api/auth/me ----------------
    case 'me':
        if ($method !== 'GET') {
            send_error(405, 'METHOD_NOT_ALLOWED');
        }
        if (!isset($_SESSION['user_id'])) {
            send_error(401, 'AUTH_REQUIRED');
        }

        $stmt = $pdo->prepare("SELECT id, username, is_admin FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            send_error(401, 'AUTH_REQUIRED');
        }

        reply(200, [
            'id' => (int)$user['id'],
            'username' => $user['username'],
            'is_admin' => (int)$user['is_admin'],
        ]);
        break;

    default:
        send_error(404, 'NOT_FOUND', ['module' => 'm1_auth', 'rest' => $rest]);
}