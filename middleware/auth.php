<?php
require_once __DIR__ . '/../config/database.php';

function getAuthToken(): ?string {
    $headers = getallheaders();
    $auth = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
        return trim($m[1]);
    }
    return null;
}

function requireAuth(): array {
    $token = getAuthToken();
    if (!$token) {
        respond(false, 'Unauthorized: No token provided', null, 401);
    }

    $pdo = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT s.user_id, s.expires_at, u.id, u.username, u.email, u.role, u.is_active
        FROM sessions s
        JOIN users u ON u.id = s.user_id
        WHERE s.token = ? AND s.expires_at > NOW()
    ");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        respond(false, 'Unauthorized: Invalid or expired token', null, 401);
    }
    if (!$user['is_active']) {
        respond(false, 'Unauthorized: Account is disabled', null, 403);
    }

    return $user;
}

function requireAdmin(): array {
    $user = requireAuth();
    if ($user['role'] !== 'admin') {
        respond(false, 'Forbidden: Admin access required', null, 403);
    }
    return $user;
}

function generateToken(): string {
    return bin2hex(random_bytes(32));
}

function setCORSHeaders(): void {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}