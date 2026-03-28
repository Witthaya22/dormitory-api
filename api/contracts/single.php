<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../helpers/room_sync.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];
$id     = (int)($_GET['id'] ?? 0);

if ($id <= 0) respond(false, 'Invalid contract ID', null, 400);

function fetchContract(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare("
        SELECT c.*,
               CONCAT(t.first_name,' ',t.last_name) AS tenant_name,
               r.room_number
        FROM contracts c
        JOIN tenants t ON t.id = c.tenant_id
        JOIN rooms   r ON r.id = c.room_id
        WHERE c.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) respond(false, 'Contract not found', null, 404);
    return $row;
}

if ($method === 'GET') {
    requireAuth();
    respond(true, 'Contract retrieved', fetchContract($pdo, $id));
}

if ($method === 'PUT') {
    requireAdmin();
    $before = fetchContract($pdo, $id);
    $body   = getRequestBody();
    $allowed = ['start_date', 'end_date', 'monthly_rent', 'deposit_amount', 'deposit_paid', 'terms', 'status'];
    $fields  = [];
    $params  = [];

    foreach ($allowed as $f) {
        if (array_key_exists($f, $body)) {
            $fields[] = "{$f} = ?";
            $params[] = $body[$f];
        }
    }
    if (empty($fields)) {
        respond(false, 'No valid fields to update', null, 422);
    }
    $params[] = $id;
    $pdo->prepare('UPDATE contracts SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

    $newStatus = array_key_exists('status', $body) ? $body['status'] : $before['status'];
    if (in_array($newStatus, ['terminated', 'expired'], true)) {
        $tid = (int) $before['tenant_id'];
        $rid = (int) $before['room_id'];
        $pdo->prepare('UPDATE tenants SET room_id = NULL WHERE id = ? AND room_id = ?')->execute([$tid, $rid]);
        syncRoomStatusForRoom($pdo, $rid);
    }

    respond(true, 'Contract updated', fetchContract($pdo, $id));
}

if ($method === 'DELETE') {
    requireAdmin();
    $c  = fetchContract($pdo, $id);
    $tid = (int) $c['tenant_id'];
    $rid = (int) $c['room_id'];

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE contracts SET status = 'terminated' WHERE id = ?")->execute([$id]);
        $pdo->prepare('UPDATE tenants SET room_id = NULL WHERE id = ? AND room_id = ?')->execute([$tid, $rid]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        respond(false, 'Failed to terminate contract: ' . $e->getMessage(), null, 500);
    }

    syncRoomStatusForRoom($pdo, $rid);
    respond(true, 'Contract terminated');
}

respond(false, 'Method not allowed', null, 405);
