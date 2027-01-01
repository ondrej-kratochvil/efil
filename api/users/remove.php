<?php
declare(strict_types=1);

/**
 * Remove user from inventory
 * POST /api/users/remove.php
 *
 * Body: { user_id }
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/inventory.php';
require_once __DIR__ . '/../helpers/demo.php';
require_once __DIR__ . '/../helpers/email.php';

startAppSession($pdo);
requirePost();

header('Content-Type: application/json');

// Check authentication
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Nepřihlášen']);
    exit;
}

$userId = (int) $_SESSION['user_id'];
$inventoryId = $_SESSION['inventory_id'] ?? null;

if (!$inventoryId) {
    http_response_code(400);
    echo json_encode(['error' => 'Žádná aktivní evidence']);
    exit;
}

// Get request data
$data = json_decode(file_get_contents('php://input'), true);
$targetUserId = intval($data['user_id'] ?? 0);

// Validate input
if (!$targetUserId) {
    http_response_code(400);
    echo json_encode(['error' => 'Neplatné ID uživatele']);
    exit;
}

try {
    $inventory = requireInventoryManageAccess($pdo, (int) $inventoryId, $userId);
    checkDemoModeAccess($pdo, $userId, $inventory['is_demo'] ?? null, 'V demo režimu nelze upravovat přístupy uživatelů.');

    // Cannot remove owner
    if ($targetUserId === (int) $inventory['owner_id']) {
        http_response_code(400);
        echo json_encode(['error' => 'Nelze odebrat vlastníka evidence']);
        exit;
    }

    // Cannot remove yourself (unless admin)
    if ($targetUserId === $userId && !$inventory['is_admin']) {
        http_response_code(400);
        echo json_encode(['error' => 'Nelze odebrat sám sebe']);
        exit;
    }

    // Get target user email for notification
    $stmt = $pdo->prepare("SELECT email FROM users WHERE id = ?");
    $stmt->execute([$targetUserId]);
    $targetUser = $stmt->fetch();

    // Remove from inventory
    $stmt = $pdo->prepare("DELETE FROM inventory_members WHERE inventory_id = ? AND user_id = ?");
    $stmt->execute([$inventoryId, $targetUserId]);

    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['error' => 'Uživatel nenalezen v evidenci']);
        exit;
    }

    // Odebraný člen mohl znát kód sdílení nebo mít druhou, nepřijatou pozvánku. Zruší se všechny.
    $stmt = $pdo->prepare("DELETE FROM inventory_access WHERE inventory_id = ?");
    $stmt->execute([$inventoryId]);

    // Send notification email
    if ($targetUser) {
        sendRemovalEmail($targetUser['email'], $inventory['name'], $smtpConfig);
    }

    echo json_encode([
        'success' => true,
        'message' => 'Uživatel odebrán'
    ]);

} catch (PDOException $e) {
    error_log('eFil users/remove: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Chyba databáze']);
}
