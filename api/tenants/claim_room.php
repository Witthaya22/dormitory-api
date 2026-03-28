<?php
/**
 * Tenant selects an available room when they have no room (e.g. after contract ended).
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../helpers/room_sync.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Method not allowed', null, 405);
}

$user = requireAuth();
if ($user['role'] !== 'tenant') {
    respond(false, 'Forbidden', null, 403);
}

$body   = getRequestBody();
$roomId = (int) ($body['room_id'] ?? 0);
if ($roomId <= 0) {
    respond(false, 'room_id is required', null, 422);
}

$pdo = Database::getInstance();

$stmt = $pdo->prepare('SELECT id, room_id, status FROM tenants WHERE user_id = ?');
$stmt->execute([$user['id']]);
$t = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$t) {
    respond(false, 'No tenant record', null, 404);
}
if (!empty($t['room_id'])) {
    respond(false, 'คุณมีห้องพักแล้ว', null, 409);
}
if (($t['status'] ?? '') !== 'active') {
    respond(false, 'บัญชีผู้เช่าไม่พร้อมใช้งาน', null, 409);
}

$stmt = $pdo->prepare('SELECT id, status FROM rooms WHERE id = ?');
$stmt->execute([$roomId]);
$r = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$r) {
    respond(false, 'Room not found', null, 404);
}
if (($r['status'] ?? '') === 'maintenance') {
    respond(false, 'ห้องนี้ปิดปรับปรุง', null, 409);
}
if (($r['status'] ?? '') === 'occupied') {
    respond(false, 'ห้องนี้มีผู้พักแล้ว', null, 409);
}

$pdo->prepare('UPDATE tenants SET room_id = ? WHERE id = ?')->execute([$roomId, $t['id']]);
syncRoomStatusForRoom($pdo, $roomId);

$stmt = $pdo->prepare("
    SELECT t.*, r.room_number, r.room_type, r.monthly_rent, r.floor
    FROM tenants t
    LEFT JOIN rooms r ON r.id = t.room_id
    WHERE t.id = ?
");
$stmt->execute([$t['id']]);
respond(true, 'เลือกห้องสำเร็จ', $stmt->fetch());
