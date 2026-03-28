<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $user   = requireAuth();
    $where  = [];
    $params = [];

    if ($user['role'] !== 'admin') {
        $stmt = $pdo->prepare("SELECT id FROM tenants WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $t = $stmt->fetch();
        if (!$t) respond(false, 'No tenant record', null, 404);
        $where[]  = 'c.tenant_id = ?';
        $params[] = $t['id'];
    } else {
        if (!empty($_GET['status'])) {
            $where[] = 'c.status = ?';
            $params[] = $_GET['status'];
        }
        if (!empty($_GET['category'])) {
            $where[] = 'c.category = ?';
            $params[] = $_GET['category'];
        }
        if (!empty($_GET['tenant_id'])) {
            $where[] = 'c.tenant_id = ?';
            $params[] = (int)$_GET['tenant_id'];
        }
    }

    $sql = "
        SELECT c.*,
               CONCAT(t.first_name,' ',t.last_name) AS tenant_name,
               r.room_number
        FROM complaints c
        JOIN tenants t ON t.id = c.tenant_id
        LEFT JOIN rooms r ON r.id = c.room_id
    ";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY c.created_at DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    respond(true, 'Complaints retrieved', $stmt->fetchAll());
}

if ($method === 'POST') {
    $user = requireAuth();
    $body = getRequestBody();

    $required = ['subject', 'description', 'category'];
    foreach ($required as $f) {
        if (empty($body[$f])) respond(false, "Field '{$f}' is required", null, 422);
    }

    // Determine tenant_id
    $tenantId = null;
    if ($user['role'] === 'admin' && !empty($body['tenant_id'])) {
        $tenantId = (int)$body['tenant_id'];
    } else {
        $stmt = $pdo->prepare("SELECT id FROM tenants WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $t = $stmt->fetch();
        if (!$t) respond(false, 'No tenant record for this user', null, 404);
        $tenantId = $t['id'];
    }

    $allowedCategories = ['noise', 'repair', 'cleanliness', 'security', 'other'];
    $category = in_array($body['category'], $allowedCategories) ? $body['category'] : 'other';

    $stmt = $pdo->prepare("
        INSERT INTO complaints (tenant_id, room_id, subject, description, category, status)
        VALUES (?, ?, ?, ?, ?, 'open')
    ");
    $stmt->execute([
        $tenantId,
        !empty($body['room_id']) ? (int)$body['room_id'] : null,
        trim($body['subject']),
        trim($body['description']),
        $category,
    ]);
    $id = $pdo->lastInsertId();

    $stmt = $pdo->prepare("SELECT * FROM complaints WHERE id = ?");
    $stmt->execute([$id]);
    respond(true, 'Complaint submitted', $stmt->fetch(), 201);
}

respond(false, 'Method not allowed', null, 405);
