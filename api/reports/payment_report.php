<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') respond(false, 'Method not allowed', null, 405);

requireAdmin();
$pdo = Database::getInstance();

$report = [];

// Monthly Summary
if (!empty($_GET['month'])) {
    $month = $_GET['month']; // YYYY-MM
    $stmt  = $pdo->prepare("
        SELECT
            COUNT(*) AS total_records,
            SUM(CASE WHEN status = 'paid'    THEN 1 ELSE 0 END) AS paid_count,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN status = 'overdue' THEN 1 ELSE 0 END) AS overdue_count,
            SUM(CASE WHEN status = 'paid'    THEN amount ELSE 0 END) AS total_paid,
            SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END) AS total_pending,
            SUM(CASE WHEN status = 'overdue' THEN amount ELSE 0 END) AS total_overdue
        FROM payments
        WHERE DATE_FORMAT(due_date, '%Y-%m') = ?
    ");
    $stmt->execute([$month]);
    $summary = $stmt->fetch();

    $detail = $pdo->prepare("
        SELECT p.*,
               CONCAT(t.first_name,' ',t.last_name) AS tenant_name,
               r.room_number
        FROM payments p
        JOIN tenants t ON t.id = p.tenant_id
        JOIN rooms   r ON r.id = p.room_id
        WHERE DATE_FORMAT(p.due_date, '%Y-%m') = ?
        ORDER BY p.status ASC, r.room_number ASC
    ");
    $detail->execute([$month]);

    $report = ['month' => $month, 'summary' => $summary, 'payments' => $detail->fetchAll()];
}

// Yearly Summary
elseif (!empty($_GET['year'])) {
    $year = (int)$_GET['year'];
    $stmt = $pdo->prepare("
        SELECT
            DATE_FORMAT(due_date, '%Y-%m') AS month,
            COUNT(*) AS total_records,
            SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END) AS total_paid,
            SUM(CASE WHEN status IN('pending','overdue') THEN amount ELSE 0 END) AS total_unpaid
        FROM payments
        WHERE YEAR(due_date) = ?
        GROUP BY DATE_FORMAT(due_date, '%Y-%m')
        ORDER BY month ASC
    ");
    $stmt->execute([$year]);
    $report = ['year' => $year, 'monthly_breakdown' => $stmt->fetchAll()];
}

// Tenant Payment History
elseif (!empty($_GET['tenant_id'])) {
    $tid  = (int)$_GET['tenant_id'];
    $stmt = $pdo->prepare("
        SELECT p.*, r.room_number
        FROM payments p
        JOIN rooms r ON r.id = p.room_id
        WHERE p.tenant_id = ?
        ORDER BY p.due_date DESC
    ");
    $stmt->execute([$tid]);
    $payments = $stmt->fetchAll();

    $total_paid = array_sum(array_map(
        fn($p) => $p['status'] === 'paid' ? (float)$p['amount'] : 0,
        $payments
    ));

    $report = ['tenant_id' => $tid, 'total_paid' => $total_paid, 'payments' => $payments];
} else {
    respond(false, 'Please provide month, year, or tenant_id parameter', null, 400);
}

respond(true, 'Payment report generated', $report);
