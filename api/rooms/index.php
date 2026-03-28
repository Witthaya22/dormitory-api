<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../helpers/room_sync.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];

// GET — List all rooms (public, but auth required for details)
if ($method === 'GET') {
    $user = requireAuth();
    if ($user['role'] === 'admin') {
        syncAllRoomsFromTenants($pdo);
    }

    $where  = [];
    $params = [];

    // Optional filters
    if (!empty($_GET['status'])) {
        $where[]  = 'r.status = ?';
        $params[] = $_GET['status'];
    }
    if (!empty($_GET['room_type'])) {
        $where[]  = 'r.room_type = ?';
        $params[] = $_GET['room_type'];
    }
    if (!empty($_GET['floor'])) {
        $where[]  = 'r.floor = ?';
        $params[] = (int)$_GET['floor'];
    }
    if (!empty($_GET['search'])) {
        $where[]  = '(r.room_number LIKE ? OR r.description LIKE ?)';
        $params[] = '%' . $_GET['search'] . '%';
        $params[] = '%' . $_GET['search'] . '%';
    }

    $sql = "
        SELECT
            r.*,
            COALESCE(t.first_name, '') AS tenant_first_name,
            COALESCE(t.last_name,  '') AS tenant_last_name,
            COALESCE(t.phone,      '') AS tenant_phone
        FROM rooms r
        LEFT JOIN tenants t ON t.room_id = r.id AND t.status = 'active'
    ";

    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY r.floor ASC, r.room_number ASC';

    // Pagination
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $per_page = max(1, min(100, (int)($_GET['per_page'] ?? 20)));
    $offset   = ($page - 1) * $per_page;

    // Count total
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM rooms r" . ($where ? ' WHERE ' . implode(' AND ', $where) : ''));
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $sql .= " LIMIT {$per_page} OFFSET {$offset}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rooms = $stmt->fetchAll();

    respond(true, 'Rooms retrieved', [
        'rooms'       => $rooms,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $per_page,
        'total_pages' => (int)ceil($total / $per_page),
    ]);
}

// POST — Create new room (admin only)
if ($method === 'POST') {
    requireAdmin();
    $body = getRequestBody();

    $required = ['room_number', 'room_type', 'floor', 'monthly_rent'];
    foreach ($required as $f) {
        if (!isset($body[$f]) || $body[$f] === '') {
            respond(false, "Field '{$f}' is required", null, 422);
        }
    }

    // Check duplicate room number
    $stmt = $pdo->prepare("SELECT id FROM rooms WHERE room_number = ?");
    $stmt->execute([trim($body['room_number'])]);
    if ($stmt->fetch()) {
        respond(false, 'Room number already exists', null, 409);
    }

    $allowedTypes    = ['standard', 'deluxe', 'suite'];
    $allowedStatuses = ['available', 'occupied', 'maintenance'];

    $stmt = $pdo->prepare("
        INSERT INTO rooms (room_number, room_type, floor, monthly_rent, status, description)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        trim($body['room_number']),
        in_array($body['room_type'], $allowedTypes) ? $body['room_type'] : 'standard',
        (int)$body['floor'],
        (float)$body['monthly_rent'],
        in_array($body['status'] ?? 'available', $allowedStatuses) ? ($body['status'] ?? 'available') : 'available',
        $body['description'] ?? null,
    ]);

    $id   = $pdo->lastInsertId();
    $room = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
    $room->execute([$id]);

    respond(true, 'Room created successfully', $room->fetch(), 201);
}

respond(false, 'Method not allowed', null, 405);
