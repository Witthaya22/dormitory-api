<?php
/**
 * Public list of available rooms (for registration page — no auth required).
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(false, 'Method not allowed', null, 405);
}

$pdo = Database::getInstance();
$stmt = $pdo->prepare("
    SELECT id, room_number, room_type, floor, monthly_rent, status
    FROM rooms
    WHERE status = 'available'
    ORDER BY floor ASC, room_number ASC
");
$stmt->execute();
$rooms = $stmt->fetchAll();

respond(true, 'Rooms retrieved', ['rooms' => $rooms]);
