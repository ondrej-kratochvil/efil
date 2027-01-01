<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/inventory.php';

startAppSession($pdo);
requirePost();

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit;
}

$userId = $_SESSION['user_id'];
$inventoryId = $_SESSION['inventory_id'] ?? null;
$input = json_decode(file_get_contents('php://input'), true);

if (!$inventoryId) {
    http_response_code(400);
    echo json_encode(['error' => 'Žádná aktivní evidence']);
    exit;
}

// Create a new share link for the currently active inventory
try {
    // Use active inventory and verify current user is owner
    $stmt = $pdo->prepare("SELECT id FROM inventories WHERE id = ? AND owner_id = ?");
    $stmt->execute([$inventoryId, $userId]);
    $inv = $stmt->fetch();
    if (!$inv) {
        http_response_code(403);
        echo json_encode(['error' => 'Můžete sdílet pouze vlastní evidenci']);
        exit;
    }
    
    // Nový kód pokaždé nahradí předchozí. Vlastník tak zruší kód, který se dostal do cizích rukou.
    $code = bin2hex(random_bytes(8)); // 16 chars
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("DELETE FROM inventory_access WHERE inventory_id = ? AND access_code NOT LIKE ?");
    $stmt->execute([$inv['id'], INVITE_PREFIX . '%']);
    $stmt = $pdo->prepare("INSERT INTO inventory_access (inventory_id, access_code, permission) VALUES (?, ?, 'write')");
    $stmt->execute([$inv['id'], $code]);
    $pdo->commit();
    echo json_encode(['code' => $code, 'valid_days' => INVITE_DAYS]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('eFil inventory/share: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Server error']);
}
