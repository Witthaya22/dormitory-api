<?php
/**
 * Keep rooms.status aligned with tenants: any active tenant with room_id => occupied, else available.
 * Rooms in maintenance are left unchanged.
 */
function syncRoomStatusForRoom(PDO $pdo, ?int $roomId): void
{
    if (!$roomId || $roomId <= 0) {
        return;
    }
    $stmt = $pdo->prepare('SELECT status FROM rooms WHERE id = ?');
    $stmt->execute([$roomId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return;
    }
    if (($row['status'] ?? '') === 'maintenance') {
        return;
    }
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM tenants WHERE room_id = ? AND status = 'active'"
    );
    $stmt->execute([$roomId]);
    $n = (int) $stmt->fetchColumn();
    $newStatus = $n > 0 ? 'occupied' : 'available';
    $pdo->prepare('UPDATE rooms SET status = ? WHERE id = ? AND status <> ?')
        ->execute([$newStatus, $roomId, 'maintenance']);
}

/** Recompute every non-maintenance room from tenant assignments (fixes historical drift). */
function syncAllRoomsFromTenants(PDO $pdo): void
{
    $ids = $pdo->query('SELECT id FROM rooms')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        syncRoomStatusForRoom($pdo, (int) $id);
    }
}
