<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../helpers/room_sync.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') respond(false, 'Method not allowed', null, 405);

requireAdmin();
$pdo = Database::getInstance();

if (!empty($_GET['summary'])) {
    syncAllRoomsFromTenants($pdo);

    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_tenants,
            SUM(CASE WHEN status = 'active'      THEN 1 ELSE 0 END) AS active_tenants,
            SUM(CASE WHEN status = 'checked_out' THEN 1 ELSE 0 END) AS checked_out_tenants,
            SUM(CASE WHEN status = 'inactive'    THEN 1 ELSE 0 END) AS inactive_tenants
        FROM tenants
    ");
    $stmt->execute();
    $tenantStats = $stmt->fetch();

    $stmt = $pdo->query("
        SELECT
            COUNT(*) AS total_rooms,
            SUM(CASE WHEN status = 'maintenance' THEN 1 ELSE 0 END) AS maintenance_rooms
        FROM rooms
    ");
    $baseRooms = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->query("
        SELECT COUNT(DISTINCT room_id) AS occupied_rooms
        FROM tenants
        WHERE status = 'active' AND room_id IS NOT NULL
    ");
    $occupiedFromTenants = (int) $stmt->fetchColumn();

    $totalRooms       = (int) ($baseRooms['total_rooms'] ?? 0);
    $maintenanceRooms = (int) ($baseRooms['maintenance_rooms'] ?? 0);
    $availableRooms   = max(0, $totalRooms - $occupiedFromTenants - $maintenanceRooms);

    $roomStats = [
        'total_rooms'       => $totalRooms,
        'occupied_rooms'    => $occupiedFromTenants,
        'available_rooms'   => $availableRooms,
        'maintenance_rooms' => $maintenanceRooms,
    ];

    respond(true, 'Summary report', [
        'tenants' => $tenantStats,
        'rooms'   => $roomStats,
    ]);
} elseif (!empty($_GET['checkins'])) {
    $stmt = $pdo->prepare("
        SELECT
            t.id, t.first_name, t.last_name, t.phone, t.id_card,
            t.check_in_date, t.check_out_date, t.status,
            r.room_number, r.room_type
        FROM tenants t
        LEFT JOIN rooms r ON r.id = t.room_id
        ORDER BY t.check_in_date DESC
        LIMIT 100
    ");
    $stmt->execute();
    respond(true, 'Check-in/out report', $stmt->fetchAll());
} else {
    respond(false, 'Specify summary=1 or checkins=1', null, 400);
}
