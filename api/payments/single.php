<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

$pdo    = Database::getInstance();
$method = $_SERVER['REQUEST_METHOD'];
$id     = (int)($_GET['id'] ?? 0);

if ($id <= 0) respond(false, 'Invalid payment ID', null, 400);

function fetchPayment(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare("
        SELECT p.*, CONCAT(t.first_name,' ',t.last_name) AS tenant_name, r.room_number
        FROM payments p JOIN tenants t ON t.id=p.tenant_id JOIN rooms r ON r.id=p.room_id
        WHERE p.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) respond(false, 'Payment not found', null, 404);
    return $row;
}

if ($method === 'GET') {
    $user = requireAuth();
    $row   = fetchPayment($pdo, $id);
    if ($user['role'] !== 'admin') {
        $stmt = $pdo->prepare("SELECT id FROM tenants WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $tenant = $stmt->fetch();
        if (!$tenant || (int)$row['tenant_id'] !== (int)$tenant['id']) {
            respond(false, 'Forbidden', null, 403);
        }
    }
    respond(true, 'Payment retrieved', $row);
}

if ($method === 'PUT') {
    $user = requireAuth();
    $row  = fetchPayment($pdo, $id);

    if ($user['role'] === 'admin') {
        $body    = getRequestBody();
        $allowed = ['amount', 'due_date', 'paid_date', 'payment_method', 'status', 'note'];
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
        $pdo->prepare("UPDATE payments SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
        respond(true, 'Payment updated', fetchPayment($pdo, $id));
    }

    // Tenant: mark own payment as paid (simulated QR / transfer / etc.)
    $stmt = $pdo->prepare("SELECT id FROM tenants WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $tenant = $stmt->fetch();
    if (!$tenant || (int)$row['tenant_id'] !== (int)$tenant['id']) {
        respond(false, 'Forbidden', null, 403);
    }
    if (!in_array($row['status'], ['pending', 'overdue'], true)) {
        respond(false, 'รายการนี้ชำระแล้วหรือไม่สามารถชำระผ่านระบบนี้', null, 409);
    }

    $body            = getRequestBody();
    $allowedMethods  = ['cash', 'transfer', 'cheque', 'online'];
    $paymentMethod   = in_array($body['payment_method'] ?? '', $allowedMethods, true)
        ? $body['payment_method']
        : 'online';
    $paidDate = !empty($body['paid_date']) ? $body['paid_date'] : date('Y-m-d');
    $note     = array_key_exists('note', $body) ? $body['note'] : $row['note'];

    $pdo->prepare("
        UPDATE payments
        SET status = 'paid', paid_date = ?, payment_method = ?, note = ?
        WHERE id = ?
    ")->execute([$paidDate, $paymentMethod, $note, $id]);

    respond(true, 'ชำระเงินสำเร็จ', fetchPayment($pdo, $id));
}

if ($method === 'DELETE') {
    requireAdmin();
    fetchPayment($pdo, $id);
    $pdo->prepare("DELETE FROM payments WHERE id = ?")->execute([$id]);
    respond(true, 'Payment deleted');
}

respond(false, 'Method not allowed', null, 405);
