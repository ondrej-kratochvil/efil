<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/demo.php';
require_once __DIR__ . '/../helpers/manufacturers.php';
require_once __DIR__ . '/../helpers/spool_types.php';
require_once __DIR__ . '/../helpers/inventory.php';
require_once __DIR__ . '/../helpers/date_validation.php';

startAppSession($pdo);

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

// Helper for JSON response
function jsonResponse($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

// Handle GET for single item details if needed (for edit)
// But for now, let's focus on POST for Create/Update
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Method not allowed'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    jsonResponse(['error' => 'Invalid JSON'], 400);
}
$userId = $_SESSION['user_id'];

// Zapisuje se do evidence, na kterou je uživatel přepnutý
$inventoryId = getInventoryIdForUser($pdo, (int) $userId);
$inv = $inventoryId !== null ? getInventoryAccess($pdo, $inventoryId, (int) $userId) : null;

if ($inv === null) {
    jsonResponse(['error' => 'No inventory found or insufficient permissions'], 404);
}
if ($inv['role'] === 'read') {
    jsonResponse(['error' => 'V této evidenci máte jen právo ke čtení.'], 403);
}

checkDemoModeAccess($pdo, (int) $userId, $inv['is_demo'] ?? null);

// Determine if Update or Create
$id = $input['id'] ?? null;
$userDisplayId = !empty($input['user_display_id']) ? (int)$input['user_display_id'] : null;
$mat = $input['mat'] ?? '';
$man = $input['man'] ?? '';
$manId = !empty($input['man_id']) ? (int) $input['man_id'] : null;
$color = $input['color'] ?? '';
$hex = $input['hex'] ?? '#000000';
$weight = (int)($input['g'] ?? 1000);
$loc = $input['loc'] ?? '';
$price = !empty($input['price']) ? (int)$input['price'] : null;
$seller = $input['seller'] ?? '';
$date = !empty($input['date']) ? $input['date'] : null;

$spoolId = !empty($input['spool_id']) ? (int)$input['spool_id'] : null;

// Basic validation
if (!$mat || !$color) {
    jsonResponse(['error' => 'Missing required fields'], 400);
}
if (!is_string($hex) || !preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) {
    jsonResponse(['error' => 'Neplatná barva. Použijte formát #RRGGBB.'], 400);
}
if ($weight < 0) {
    jsonResponse(['error' => 'Hmotnost nesmí být záporná.'], 400);
}
if ($date !== null) {
    $date = validateConsumptionDate((string) $date);
    if ($date === null) {
        jsonResponse(['error' => 'Neplatné datum nákupu.'], 400);
    }
}
foreach ([[$mat, 50], [$man, 255], [$color, 255], [$seller, 255]] as [$text, $maxLength]) {
    if (!is_scalar($text) || mb_strlen((string) $text) > $maxLength) {
        jsonResponse(['error' => 'Některý údaj je příliš dlouhý.'], 400);
    }
}

try {
    // Resolve manufacturer_id: z man_id nebo z man (název – najít / vytvořit)
    $manufacturerId = null;
    if ($manId !== null) {
        if (!isManufacturerAvailable($pdo, $manId, (int) $userId, $inventoryId)) {
            jsonResponse(['error' => 'Výrobce s tímto ID neexistuje nebo není k dispozici.'], 400);
        }
        $manufacturerId = $manId;
    } elseif (trim((string) $man) !== '') {
        $manName = trim($man);
        $stmtFind = $pdo->prepare("
            SELECT manufacturer_id FROM manufacturers
            WHERE approved = 1 AND invalidated_at IS NULL AND LOWER(TRIM(name)) = LOWER(?)
              AND (public = 1 OR (public = 0 AND created_by = ?))
            LIMIT 1
        ");
        $stmtFind->execute([$manName, $userId]);
        $existing = $stmtFind->fetchColumn();
        if ($existing !== false) {
            $manufacturerId = (int) $existing;
        } else {
            if (manufacturerNameDuplicateExists($pdo, $manName, $userId, null)) {
                jsonResponse(['error' => 'Výrobce s tímto názvem již existuje (veřejný nebo ve vašem seznamu).'], 400);
            }
            $pdo->beginTransaction();
            try {
                $nextId = getNextManufacturerId($pdo);
                $stmtInsert = $pdo->prepare("
                    INSERT INTO manufacturers (manufacturer_id, name, public, approved, created_at, created_by)
                    VALUES (?, ?, 0, 1, NOW(), ?)
                ");
                $stmtInsert->execute([$nextId, $manName, $userId]);
                $pdo->commit();
                $manufacturerId = $nextId;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
    }

    if ($spoolId !== null && !isSpoolTypeAvailable($pdo, $spoolId, (int) $userId, $inventoryId)) {
        jsonResponse(['error' => 'Typ cívky s tímto ID neexistuje nebo není k dispozici.'], 400);
    }

    if ($id) {
        // UPDATE
        // Verify ownership
        $check = $pdo->prepare("SELECT id FROM filaments WHERE id = ? AND inventory_id = ?");
        $check->execute([$id, $inventoryId]);
        if (!$check->fetch()) {
            jsonResponse(['error' => 'Filament not found or access denied'], 403);
        }

        // Logic for weight update is tricky because of consumption logs.
        // For simple edit, we update 'initial_weight_grams' but we must account for existing logs?
        // Actually, 'initial_weight_grams' usually means weight when spool was added.
        // If user edits "Current Weight" in form, we might need to adjust initial or add a "correction" log.
        // For simplicity in Phase 2, let's assume the form edits static properties.
        // Changing weight directly is usually an "inventory correction" -> consumption_log.
        // Let's assume input['g'] is the NEW Initial Weight if we are editing properties,
        // OR we just update the static fields.
        // BUT Blueprint says: "Aktuální zůstatek (Netto) = initial + SUM(log)".
        // If user edits the "Weight" field in editor, they probably mean "This was the initial weight".

        // Check for duplicate user_display_id if provided
        if ($userDisplayId !== null) {
            $checkDup = $pdo->prepare("SELECT id FROM filaments WHERE inventory_id = ? AND user_display_id = ? AND id != ?");
            $checkDup->execute([$inventoryId, $userDisplayId, $id]);
            if ($checkDup->fetch()) {
                jsonResponse(['error' => 'Číslo filamentu již existuje v této evidenci. Zvolte jiné číslo.'], 400);
            }
        }

        $sql = "UPDATE filaments SET
                user_display_id = COALESCE(?, user_display_id),
                material = ?, manufacturer_id = ?, color_name = ?, color_hex = ?,
                location = ?, price = ?, seller = ?, purchase_date = ?, initial_weight_grams = ?, spool_type_id = ?
                WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userDisplayId, $mat, $manufacturerId, $color, $hex, $loc, $price, $seller, $date, $weight, $spoolId, $id]);

        jsonResponse(['message' => 'Updated', 'id' => $id]);

    } else {
        // CREATE
        // Determine user_display_id: use provided or generate next available
        if ($userDisplayId !== null) {
            // Check for duplicate
            $checkDup = $pdo->prepare("SELECT id FROM filaments WHERE inventory_id = ? AND user_display_id = ?");
            $checkDup->execute([$inventoryId, $userDisplayId]);
            if ($checkDup->fetch()) {
                jsonResponse(['error' => 'Číslo filamentu již existuje v této evidenci. Zvolte jiné číslo.'], 400);
            }
            $finalDisplayId = $userDisplayId;
        } else {
            // Generate user_display_id automatically
            $stmtMax = $pdo->prepare("SELECT MAX(user_display_id) as maxid FROM filaments WHERE inventory_id = ?");
            $stmtMax->execute([$inventoryId]);
            $finalDisplayId = ($stmtMax->fetch()['maxid'] ?? 0) + 1;
        }

        $sql = "INSERT INTO filaments (
                    inventory_id, user_display_id, material, manufacturer_id,
                    color_name, color_hex, initial_weight_grams, location,
                    price, seller, purchase_date, spool_type_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$inventoryId, $finalDisplayId, $mat, $manufacturerId, $color, $hex, $weight, $loc, $price, $seller, $date, $spoolId]);

        jsonResponse(['message' => 'Created', 'id' => $pdo->lastInsertId()], 201);
    }

} catch (Exception $e) {
    error_log('eFil filaments/save: ' . $e->getMessage());
    jsonResponse(['error' => 'Server error'], 500);
}
