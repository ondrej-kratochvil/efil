<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/demo.php';
require_once __DIR__ . '/../helpers/inventory.php';

startAppSession($pdo);
requirePost();

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit;
}

$userId = $_SESSION['user_id'];
$input = json_decode(file_get_contents('php://input'), true);
$code = is_string($input['code'] ?? null) ? trim($input['code']) : '';

if (!$code) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing code']);
    exit;
}

try {
    denyDemoUser($pdo, (int) $userId);

    // Find invitation
    $oneTime = str_starts_with($code, INVITE_PREFIX);
    $stmt = $pdo->prepare("SELECT id, inventory_id, permission FROM inventory_access
        WHERE access_code = ?" . ($oneTime ? " AND created_at > NOW() - INTERVAL " . INVITE_DAYS . " DAY" : ""));
    $stmt->execute([$code]);
    $invite = $stmt->fetch();
    
    if (!$invite) {
        http_response_code(404);
        echo json_encode(['error' => 'Invalid code']);
        exit;
    }
    
    // Add member
    // Check if already member or owner
    $stmtCheck = $pdo->prepare("SELECT id FROM inventories WHERE id = ? AND owner_id = ?");
    $stmtCheck->execute([$invite['inventory_id'], $userId]);
    if ($stmtCheck->fetch()) {
        echo json_encode(['message' => 'You are already the owner']);
        exit;
    }
    
    // Pozvánka z e-mailu platí jednou. Kdo ji smaže, ten ji přijal (dva požadavky naráz).
    $pdo->beginTransaction();
    if ($oneTime) {
        $stmt = $pdo->prepare("DELETE FROM inventory_access WHERE id = ?");
        $stmt->execute([$invite['id']]);
        if ($stmt->rowCount() === 0) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['error' => 'Invalid code']);
            exit;
        }
    }

    // Insert into members (ignore if exists)
    $stmt = $pdo->prepare("INSERT IGNORE INTO inventory_members (inventory_id, user_id, role) VALUES (?, ?, ?)");
    $stmt->execute([$invite['inventory_id'], $userId, $invite['permission']]);
    $pdo->commit();

    echo json_encode(['message' => 'Joined successfully']);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('eFil inventory/join: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Server error']);
}
