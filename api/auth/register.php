<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/auth.php';

setCORSHeaders();
header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Method not allowed', null, 405);
}

$body = getRequestBody();

// Validate required fields
$required = ['username', 'email', 'password'];
foreach ($required as $field) {
    if (empty($body[$field])) {
        respond(false, "Field '{$field}' is required", null, 422);
    }
}

$username = trim($body['username']);
$email    = trim($body['email']);
$password = $body['password'];
$role     = in_array($body['role'] ?? '', ['admin', 'tenant']) ? $body['role'] : 'tenant';

// Validate email format
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(false, 'Invalid email format', null, 422);
}

// Validate password strength
if (strlen($password) < 8) {
    respond(false, 'Password must be at least 8 characters', null, 422);
}

$pdo = Database::getInstance();

// Check duplicate username/email
$stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
$stmt->execute([$username, $email]);
if ($stmt->fetch()) {
    respond(false, 'Username or email already exists', null, 409);
}

// Hash password (bcrypt cost 12)
$hashedPassword = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

// Insert user
$stmt = $pdo->prepare("
    INSERT INTO users (username, email, password, role)
    VALUES (?, ?, ?, ?)
");
$stmt->execute([$username, $email, $hashedPassword, $role]);
$userId = $pdo->lastInsertId();

// If tenant register, also create tenant profile and (optionally) assign room
if ($role === 'tenant') {
    $tenantRequired = ['first_name', 'last_name', 'id_card', 'phone', 'check_in_date', 'room_number'];
    foreach ($tenantRequired as $field) {
        if (empty($body[$field])) {
            respond(false, "Field '{$field}' is required", null, 422);
        }
    }

    $firstName = trim($body['first_name']);
    $lastName  = trim($body['last_name']);
    $idCard    = trim($body['id_card']);
    $phone     = trim($body['phone']);
    $checkIn   = $body['check_in_date'];
    $roomNumber = trim($body['room_number']);

    // Check duplicate id_card
    $stmt = $pdo->prepare("SELECT id FROM tenants WHERE id_card = ?");
    $stmt->execute([$idCard]);
    if ($stmt->fetch()) {
        respond(false, 'ID card already registered', null, 409);
    }

    // Resolve room by room_number and ensure it's available
    $stmt = $pdo->prepare("SELECT id, status FROM rooms WHERE room_number = ?");
    $stmt->execute([$roomNumber]);
    $room = $stmt->fetch();
    if (!$room) {
        respond(false, 'Room not found', null, 404);
    }
    if ($room['status'] !== 'available') {
        respond(false, 'Room is not available', null, 409);
    }
    $roomId = (int)$room['id'];

    $pdo->beginTransaction();
    try {
        // Insert tenant record
        $stmt = $pdo->prepare("
            INSERT INTO tenants
              (user_id, first_name, last_name, id_card, phone, email,
               emergency_contact_name, emergency_contact_phone,
               check_in_date, room_id, status)
            VALUES
              (?, ?, ?, ?, ?, ?, ?, ?,
               ?, ?, 'active')
        ");
        $stmt->execute([
            (int)$userId,
            $firstName,
            $lastName,
            $idCard,
            $phone,
            $email,
            $body['emergency_contact_name'] ?? null,
            $body['emergency_contact_phone'] ?? null,
            $checkIn,
            $roomId,
        ]);

        // Mark room as occupied
        $pdo->prepare("UPDATE rooms SET status = 'occupied' WHERE id = ?")->execute([$roomId]);

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        respond(false, 'Failed to create tenant profile: ' . $e->getMessage(), null, 500);
    }
}

respond(true, 'User registered successfully', [
    'id'       => (int)$userId,
    'username' => $username,
    'email'    => $email,
    'role'     => $role,
], 201);
