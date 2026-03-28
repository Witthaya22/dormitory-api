<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];
$id     = (int)($_GET['id'] ?? 0);

if ($id <= 0) respond(false, 'Invalid complaint ID', null, 400);

function fetchComplaint(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare("
        SELECT c.*, CONCAT(t.first_name,' ',t.last_name) AS tenant_name, r.room_number
        FROM complaints c
        JOIN tenants t ON t.id=c.tenant_id
        LEFT JOIN rooms r ON r.id=c.room_id
        WHERE c.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) respond(false, 'Complaint not found', null, 404);
    return $row;
}

if ($method === 'GET') {
    requireAuth();
    respond(true, 'Complaint retrieved', fetchComplaint($pdo, $id));
}

if ($method === 'PUT') {
    $user = requireAuth();
    $comp = fetchComplaint($pdo, $id);

    // Tenant can only update if it's theirs and only subject/description while open
    $body    = getRequestBody();
    $fields  = [];
    $params  = [];

    if ($user['role'] === 'admin') {
        $allowed = ['status', 'admin_note', 'subject', 'description', 'category'];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $body)) {
                $fields[] = "{$f} = ?";
                $params[] = $body[$f];
            }
        }
        // Auto set resolved_at
        if (isset($body['status']) && $body['status'] === 'resolved') {
            $fields[] = 'resolved_at = NOW()';
        }
    } else {
        if ($comp['status'] !== 'open') {
            respond(false, 'Cannot edit complaint that is no longer open', null, 403);
        }
        foreach (['subject', 'description'] as $f) {
            if (array_key_exists($f, $body)) {
                $fields[] = "{$f} = ?";
                $params[] = $body[$f];
            }
        }
    }

    if (empty($fields)) respond(false, 'No valid fields to update', null, 422);
    $params[] = $id;
    $pdo->prepare("UPDATE complaints SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
    respond(true, 'Complaint updated', fetchComplaint($pdo, $id));
}

if ($method === 'DELETE') {
    requireAdmin();
    fetchComplaint($pdo, $id);
    $pdo->prepare("DELETE FROM complaints WHERE id = ?")->execute([$id]);
    respond(true, 'Complaint deleted');
}

respond(false, 'Method not allowed', null, 405);
