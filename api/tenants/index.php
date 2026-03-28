<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $user = requireAuth();

    if ($user['role'] === 'admin') {
        // Admin: list all tenants with filters + search
        $where  = [];
        $params = [];

        if (!empty($_GET['status'])) {
            $where[]  = 't.status = ?';
            $params[] = $_GET['status'];
        }
        if (!empty($_GET['room_id'])) {
            $where[]  = 't.room_id = ?';
            $params[] = (int)$_GET['room_id'];
        }
        if (!empty($_GET['search'])) {
            $where[]  = '(t.first_name LIKE ? OR t.last_name LIKE ? OR t.phone LIKE ? OR t.id_card LIKE ?)';
            $s        = '%' . $_GET['search'] . '%';
            $params[] = $s;
            $params[] = $s;
            $params[] = $s;
            $params[] = $s;
        }

        $sql = "
            SELECT t.*, r.room_number, r.room_type, r.monthly_rent
            FROM tenants t
            LEFT JOIN rooms r ON r.id = t.room_id
        ";
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY t.created_at DESC';

        // Pagination
        $page     = max(1, (int)($_GET['page'] ?? 1));
        $per_page = max(1, min(100, (int)($_GET['per_page'] ?? 20)));
        $offset   = ($page - 1) * $per_page;

        $countSql = "SELECT COUNT(*) FROM tenants t" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $cStmt    = $pdo->prepare($countSql);
        $cStmt->execute($params);
        $total = (int)$cStmt->fetchColumn();

        $sql .= " LIMIT {$per_page} OFFSET {$offset}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        respond(true, 'Tenants retrieved', [
            'tenants'     => $stmt->fetchAll(),
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $per_page,
            'total_pages' => (int)ceil($total / $per_page),
        ]);
    } else {
        // Tenant: get own record
        $stmt = $pdo->prepare("
            SELECT t.*, r.room_number, r.room_type, r.monthly_rent
            FROM tenants t
            LEFT JOIN rooms r ON r.id = t.room_id
            WHERE t.user_id = ?
        ");
        $stmt->execute([$user['id']]);
        $tenant = $stmt->fetch();
        if (!$tenant) respond(false, 'Tenant record not found', null, 404);
        respond(true, 'Tenant retrieved', $tenant);
    }
}

if ($method === 'POST') {
    requireAdmin();
    $body = getRequestBody();

    $required = ['first_name', 'last_name', 'id_card', 'phone', 'check_in_date'];
    foreach ($required as $f) {
        if (empty($body[$f])) respond(false, "Field '{$f}' is required", null, 422);
    }

    // Check duplicate id_card
    $stmt = $pdo->prepare("SELECT id FROM tenants WHERE id_card = ?");
    $stmt->execute([trim($body['id_card'])]);
    if ($stmt->fetch()) respond(false, 'ID card already registered', null, 409);

    // If room_id given, check room exists & available
    $roomId = !empty($body['room_id']) ? (int)$body['room_id'] : null;
    if ($roomId) {
        $stmt = $pdo->prepare("SELECT status FROM rooms WHERE id = ?");
        $stmt->execute([$roomId]);
        $room = $stmt->fetch();
        if (!$room) respond(false, 'Room not found', null, 404);
        if ($room['status'] !== 'available') respond(false, 'Room is not available', null, 409);
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            INSERT INTO tenants
                (user_id, first_name, last_name, id_card, phone, email,
                 emergency_contact_name, emergency_contact_phone,
                 check_in_date, room_id, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')
        ");
        $stmt->execute([
            $body['user_id'] ?? null,
            trim($body['first_name']),
            trim($body['last_name']),
            trim($body['id_card']),
            trim($body['phone']),
            $body['email'] ?? null,
            $body['emergency_contact_name'] ?? null,
            $body['emergency_contact_phone'] ?? null,
            $body['check_in_date'],
            $roomId,
        ]);
        $tenantId = $pdo->lastInsertId();

        // Update room status to occupied
        if ($roomId) {
            $pdo->prepare("UPDATE rooms SET status = 'occupied' WHERE id = ?")
                ->execute([$roomId]);
        }

        $pdo->commit();

        $stmt = $pdo->prepare("SELECT t.*, r.room_number FROM tenants t LEFT JOIN rooms r ON r.id = t.room_id WHERE t.id = ?");
        $stmt->execute([$tenantId]);
        respond(true, 'Tenant created successfully', $stmt->fetch(), 201);
    } catch (Exception $e) {
        $pdo->rollBack();
        respond(false, 'Failed to create tenant: ' . $e->getMessage(), null, 500);
    }
}

respond(false, 'Method not allowed', null, 405);
