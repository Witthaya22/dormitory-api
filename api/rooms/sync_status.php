<?php
/**
 * Admin: reconcile rooms.status from tenant assignments (fixes drift).
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../helpers/room_sync.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(false, 'Method not allowed', null, 405);
}

requireAdmin();
$pdo = Database::getInstance();
syncAllRoomsFromTenants($pdo);
respond(true, 'Room statuses synchronized', ['ok' => true]);
