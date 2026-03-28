<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Method not allowed', null, 405);
}

$body = getRequestBody();

if (empty($body['email']) || empty($body['password'])) {
    respond(false, 'Email and password are required', null, 422);
}

$pdo   = Database::getInstance();
$email = trim($body['email']);

// Find user
$stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND is_active = 1");
$stmt->execute([$email]);
$user = $stmt->fetch();

// Verify password
if (!$user || !password_verify($body['password'], $user['password'])) {
    respond(false, 'Invalid email or password', null, 401);
}

// Delete old sessions for this user
$pdo->prepare("DELETE FROM sessions WHERE user_id = ?")->execute([$user['id']]);

// Create new session token
$token     = generateToken();
$expiresAt = date('Y-m-d H:i:s', strtotime('+' . TOKEN_EXPIRE_HOURS . ' hours'));

$stmt = $pdo->prepare("INSERT INTO sessions (user_id, token, expires_at) VALUES (?, ?, ?)");
$stmt->execute([$user['id'], $token, $expiresAt]);

respond(true, 'Login successful', [
    'token'      => $token,
    'expires_at' => $expiresAt,
    'user' => [
        'id'       => (int)$user['id'],
        'username' => $user['username'],
        'email'    => $user['email'],
        'role'     => $user['role'],
    ],
]);
