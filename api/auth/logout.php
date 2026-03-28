<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Method not allowed', null, 405);
}

$token = getAuthToken();
if (!$token) {
    respond(false, 'No token provided', null, 401);
}

$pdo  = Database::getInstance();
$stmt = $pdo->prepare("DELETE FROM sessions WHERE token = ?");
$stmt->execute([$token]);

respond(true, 'Logged out successfully');
