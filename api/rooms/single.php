<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];
$id     = (int)($_GET['id'] ?? 0);

if ($id <= 0) respond(false, 'Invalid room ID', null, 400);

// Helper: fetch room or 404
function fetchRoom(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare("
        SELECT r.*,
               COALESCE(t.first_name, '') AS tenant_first_name,
               COALESCE(t.last_name,  '') AS tenant_last_name
        FROM rooms r
        LEFT JOIN tenants t ON t.room_id = r.id AND t.status = 'active'
        WHERE r.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) respond(false, 'Room not found', null, 404);
    return $row;
}


// GET — Single room

if ($method === 'GET') {
    requireAuth();
    respond(true, 'Room retrieved', fetchRoom($pdo, $id));
}


// PUT — Update room (admin)

if ($method === 'PUT') {
    requireAdmin();
    fetchRoom($pdo, $id); // ensure exists

    $body = getRequestBody();
    if (empty($body)) respond(false, 'No data provided', null, 422);

    $allowed = ['room_number', 'room_type', 'floor', 'monthly_rent', 'status', 'description'];
    $fields  = [];
    $params  = [];

    foreach ($allowed as $field) {
        if (array_key_exists($field, $body)) {
            $fields[] = "{$field} = ?";
            $params[] = $body[$field];
        }
    }

    if (empty($fields)) respond(false, 'No valid fields to update', null, 422);

    $params[] = $id;
    $pdo->prepare("UPDATE rooms SET " . implode(', ', $fields) . " WHERE id = ?")
        ->execute($params);

    respond(true, 'Room updated successfully', fetchRoom($pdo, $id));
}


// DELETE — Delete room (admin)

if ($method === 'DELETE') {
    requireAdmin();
    fetchRoom($pdo, $id);

    // Check if room has active tenants
    $check = $pdo->prepare("SELECT COUNT(*) FROM tenants WHERE room_id = ? AND status = 'active'");
    $check->execute([$id]);
    if ((int)$check->fetchColumn() > 0) {
        respond(false, 'Cannot delete room with active tenants', null, 409);
    }

    $pdo->prepare("DELETE FROM rooms WHERE id = ?")->execute([$id]);
    respond(true, 'Room deleted successfully');
}

respond(false, 'Method not allowed', null, 405);
