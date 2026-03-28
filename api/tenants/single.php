<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../helpers/room_sync.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];
$id     = (int)($_GET['id'] ?? 0);

if ($id <= 0) respond(false, 'Invalid tenant ID', null, 400);

function fetchTenant(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare("
        SELECT t.*, r.room_number, r.room_type, r.monthly_rent, r.floor
        FROM tenants t
        LEFT JOIN rooms r ON r.id = t.room_id
        WHERE t.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) respond(false, 'Tenant not found', null, 404);
    return $row;
}

if ($method === 'GET') {
    $user   = requireAuth();
    $tenant = fetchTenant($pdo, $id);
    // Tenant can only view own record
    if ($user['role'] !== 'admin' && (int)$tenant['user_id'] !== (int)$user['id']) {
        respond(false, 'Forbidden', null, 403);
    }
    respond(true, 'Tenant retrieved', $tenant);
}

if ($method === 'PUT') {
    requireAdmin();
    $tenant = fetchTenant($pdo, $id);
    $body   = getRequestBody();

    if (array_key_exists('status', $body) && in_array($body['status'], ['checked_out', 'inactive'], true)) {
        $body['room_id'] = null;
    }

    $allowed = [
        'first_name', 'last_name', 'phone', 'email',
        'emergency_contact_name', 'emergency_contact_phone',
        'check_in_date', 'check_out_date', 'room_id', 'status'
    ];
    $fields  = [];
    $params  = [];

    $oldRoomId = isset($tenant['room_id']) ? (int) $tenant['room_id'] : null;
    $newRoomId = null;
    $roomIdChanging = array_key_exists('room_id', $body);

    foreach ($allowed as $field) {
        if (!array_key_exists($field, $body)) {
            continue;
        }
        if ($field === 'room_id') {
            $v = $body['room_id'];
            if ($v === null || $v === '' || $v === false) {
                $newRoomId = null;
            } else {
                $newRoomId = (int) $v;
            }
            $fields[] = 'room_id = ?';
            $params[] = $newRoomId;
            continue;
        }
        $fields[] = "{$field} = ?";
        $params[] = $body[$field];
    }

    if (empty($fields)) {
        respond(false, 'No valid fields to update', null, 422);
    }

    if ($roomIdChanging && $newRoomId !== null && $newRoomId !== $oldRoomId) {
        $stmt = $pdo->prepare('SELECT id, status FROM rooms WHERE id = ?');
        $stmt->execute([$newRoomId]);
        $nr = $stmt->fetch();
        if (!$nr) {
            respond(false, 'Room not found', null, 404);
        }
        if (($nr['status'] ?? '') === 'maintenance') {
            respond(false, 'Room is under maintenance', null, 409);
        }
        if (($nr['status'] ?? '') === 'occupied') {
            $stmt = $pdo->prepare(
                "SELECT id FROM tenants WHERE room_id = ? AND status = 'active' AND id <> ?"
            );
            $stmt->execute([$newRoomId, $id]);
            if ($stmt->fetch()) {
                respond(false, 'Room is occupied by another tenant', null, 409);
            }
        }
    }

    $pdo->beginTransaction();
    try {
        $params[] = $id;
        $pdo->prepare('UPDATE tenants SET ' . implode(', ', $fields) . ' WHERE id = ?')
            ->execute($params);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        respond(false, 'Failed to update tenant: ' . $e->getMessage(), null, 500);
    }

    $tAfter = fetchTenant($pdo, $id);
    $rAfter = !empty($tAfter['room_id']) ? (int) $tAfter['room_id'] : null;
    syncRoomStatusForRoom($pdo, $oldRoomId ?: null);
    syncRoomStatusForRoom($pdo, $rAfter ?: null);

    respond(true, 'Tenant updated', $tAfter);
}

if ($method === 'DELETE') {
    requireAdmin();
    $tenant = fetchTenant($pdo, $id);
    $rid    = $tenant['room_id'] ? (int) $tenant['room_id'] : null;

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            UPDATE tenants
            SET status = 'checked_out', check_out_date = CURDATE(), room_id = NULL
            WHERE id = ?
        ")->execute([$id]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        respond(false, 'Failed to check out: ' . $e->getMessage(), null, 500);
    }

    syncRoomStatusForRoom($pdo, $rid);
    respond(true, 'Tenant checked out successfully');
}

respond(false, 'Method not allowed', null, 405);