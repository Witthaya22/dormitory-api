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
        if (!$t) respond(false, 'No tenant record found', null, 404);
        $where[]  = 'p.tenant_id = ?';
        $params[] = $t['id'];
    } else {
        if (!empty($_GET['tenant_id'])) {
            $where[] = 'p.tenant_id = ?';
            $params[] = (int)$_GET['tenant_id'];
        }
        if (!empty($_GET['room_id'])) {
            $where[] = 'p.room_id = ?';
            $params[] = (int)$_GET['room_id'];
        }
        if (!empty($_GET['status'])) {
            $where[] = 'p.status = ?';
            $params[] = $_GET['status'];
        }
        if (!empty($_GET['month'])) {
            // Format: YYYY-MM
            $where[]  = "DATE_FORMAT(p.due_date, '%Y-%m') = ?";
            $params[] = $_GET['month'];
        }
    }

    $sql = "
        SELECT p.*,
               CONCAT(t.first_name,' ',t.last_name) AS tenant_name,
               r.room_number
        FROM payments p
        JOIN tenants t ON t.id = p.tenant_id
        JOIN rooms   r ON r.id = p.room_id
    ";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY p.due_date DESC';

    $page     = max(1, (int)($_GET['page'] ?? 1));
    $per_page = max(1, min(100, (int)($_GET['per_page'] ?? 20)));
    $offset   = ($page - 1) * $per_page;

    $countSql = "SELECT COUNT(*) FROM payments p JOIN tenants t ON t.id=p.tenant_id JOIN rooms r ON r.id=p.room_id"
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
    $cStmt = $pdo->prepare($countSql);
    $cStmt->execute($params);
    $total = (int)$cStmt->fetchColumn();

    $sql .= " LIMIT {$per_page} OFFSET {$offset}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    respond(true, 'Payments retrieved', [
        'payments'    => $stmt->fetchAll(),
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $per_page,
        'total_pages' => (int)ceil($total / $per_page),
    ]);
}

if ($method === 'POST') {
    requireAdmin();
    $body = getRequestBody();

    $required = ['tenant_id', 'room_id', 'amount', 'due_date'];
    foreach ($required as $f) {
        if (!isset($body[$f]) || $body[$f] === '') respond(false, "Field '{$f}' is required", null, 422);
    }

    $allowedMethods  = ['cash', 'transfer', 'cheque', 'online'];
    $allowedStatuses = ['pending', 'paid', 'overdue'];

    $stmt = $pdo->prepare("
        INSERT INTO payments
            (tenant_id, room_id, contract_id, amount, due_date, paid_date, payment_method, status, note, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        (int)$body['tenant_id'],
        (int)$body['room_id'],
        !empty($body['contract_id']) ? (int)$body['contract_id'] : null,
        (float)$body['amount'],
        $body['due_date'],
        !empty($body['paid_date']) ? $body['paid_date'] : null,
        in_array($body['payment_method'] ?? '', $allowedMethods) ? $body['payment_method'] : null,
        in_array($body['status'] ?? 'pending', $allowedStatuses) ? ($body['status'] ?? 'pending') : 'pending',
        $body['note'] ?? null,
        $body['created_by'] ?? null,
    ]);
    $id = $pdo->lastInsertId();

    $stmt = $pdo->prepare("SELECT p.*, r.room_number FROM payments p JOIN rooms r ON r.id=p.room_id WHERE p.id=?");
    $stmt->execute([$id]);
    respond(true, 'Payment created', $stmt->fetch(), 201);
}

respond(false, 'Method not allowed', null, 405);
