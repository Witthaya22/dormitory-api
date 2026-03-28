<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../helpers/room_sync.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $user   = requireAuth();
    $where  = [];
    $params = [];

    if ($user['role'] !== 'admin') {
        // Tenants see only their own contracts
        $stmt = $pdo->prepare("SELECT id FROM tenants WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $t = $stmt->fetch();
        if (!$t) respond(false, 'No tenant record found', null, 404);
        $where[]  = 'c.tenant_id = ?';
        $params[] = $t['id'];
    } else {
        if (!empty($_GET['tenant_id'])) {
            $where[] = 'c.tenant_id = ?';
            $params[] = (int)$_GET['tenant_id'];
        }
        if (!empty($_GET['room_id'])) {
            $where[] = 'c.room_id = ?';
            $params[] = (int)$_GET['room_id'];
        }
        if (!empty($_GET['status'])) {
            $where[] = 'c.status = ?';
            $params[] = $_GET['status'];
        }
    }

    $sql = "
        SELECT c.*,
               CONCAT(t.first_name, ' ', t.last_name) AS tenant_name,
               t.phone AS tenant_phone,
               r.room_number
        FROM contracts c
        JOIN tenants t ON t.id = c.tenant_id
        JOIN rooms   r ON r.id = c.room_id
    ";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY c.created_at DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    respond(true, 'Contracts retrieved', $stmt->fetchAll());
}

if ($method === 'POST') {
    requireAdmin();
    $body = getRequestBody();

    $required = ['tenant_id', 'room_id', 'start_date', 'end_date', 'monthly_rent', 'deposit_amount'];
    foreach ($required as $f) {
        if (!isset($body[$f]) || $body[$f] === '') respond(false, "Field '{$f}' is required", null, 422);
    }

    // Validate dates
    if (strtotime($body['start_date']) >= strtotime($body['end_date'])) {
        respond(false, 'end_date must be after start_date', null, 422);
    }

    $stmt = $pdo->prepare("SELECT id FROM tenants WHERE id = ?");
    $stmt->execute([(int)$body['tenant_id']]);
    if (!$stmt->fetch()) respond(false, 'Tenant not found', null, 404);

    $stmt = $pdo->prepare("SELECT id FROM rooms WHERE id = ?");
    $stmt->execute([(int)$body['room_id']]);
    if (!$stmt->fetch()) respond(false, 'Room not found', null, 404);

    $tenantId = (int) $body['tenant_id'];
    $roomId   = (int) $body['room_id'];

    $stmt = $pdo->prepare('SELECT room_id FROM tenants WHERE id = ?');
    $stmt->execute([$tenantId]);
    $prevTenantRoom = $stmt->fetchColumn();
    $prevTenantRoom = $prevTenantRoom ? (int) $prevTenantRoom : null;

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            INSERT INTO contracts
                (tenant_id, room_id, start_date, end_date, monthly_rent, deposit_amount, deposit_paid, terms, status, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)
        ");
        $stmt->execute([
            $tenantId,
            $roomId,
            $body['start_date'],
            $body['end_date'],
            (float) $body['monthly_rent'],
            (float) $body['deposit_amount'],
            isset($body['deposit_paid']) ? (int) (bool) $body['deposit_paid'] : 0,
            $body['terms'] ?? null,
            $body['created_by'] ?? null,
        ]);
        $id = $pdo->lastInsertId();

        $pdo->prepare('UPDATE tenants SET room_id = ? WHERE id = ?')->execute([$roomId, $tenantId]);

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        respond(false, 'Failed to create contract: ' . $e->getMessage(), null, 500);
    }

    syncRoomStatusForRoom($pdo, $prevTenantRoom);
    syncRoomStatusForRoom($pdo, $roomId);

    $stmt = $pdo->prepare('SELECT c.*, r.room_number FROM contracts c JOIN rooms r ON r.id = c.room_id WHERE c.id = ?');
    $stmt->execute([$id]);
    respond(true, 'Contract created successfully', $stmt->fetch(), 201);
}

respond(false, 'Method not allowed', null, 405);
