<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/inventory.php';

startAppSession($pdo);

header('Content-Type: application/json');
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

try {
    $userId = (int) $_SESSION['user_id'];
    $inventoryId = getInventoryIdForUser($pdo, $userId);
    if ($inventoryId === null) {
        http_response_code(404);
        echo json_encode(['error' => 'No inventory found']);
        exit;
    }

    // Check if filtering by specific filament
    $filamentId = isset($_GET['filament_id']) ? intval($_GET['filament_id']) : null;

    // Build query
    if ($filamentId) {
        // Get consumption for specific filament
        // Use INNER JOIN to ensure filament exists and belongs to the inventory
        try {
            $stmt = $pdo->prepare("
                SELECT cl.id, cl.amount_grams, ABS(cl.amount_grams) as consumed_weight, cl.consumption_date, cl.description as note, cl.created_at,
                       COALESCE(m_proposal.name, m_approved.name) AS manufacturer, f.material, f.color_name as color, f.user_display_id, f.location,
                       u.email as created_by_email
                FROM consumption_log cl
                INNER JOIN filaments f ON cl.filament_id = f.id
                LEFT JOIN (SELECT manufacturer_id, MAX(id) AS mid FROM manufacturers WHERE approved = 1 AND invalidated_at IS NULL GROUP BY manufacturer_id) m_approved_ids ON f.manufacturer_id = m_approved_ids.manufacturer_id
                LEFT JOIN manufacturers m_approved ON m_approved.id = m_approved_ids.mid AND m_approved.manufacturer_id = m_approved_ids.manufacturer_id
                LEFT JOIN (SELECT manufacturer_id, created_by, MAX(id) AS mid FROM manufacturers WHERE approved = 0 AND invalidated_at IS NULL GROUP BY manufacturer_id, created_by) m_proposal_ids ON f.manufacturer_id = m_proposal_ids.manufacturer_id AND m_proposal_ids.created_by = ?
                LEFT JOIN manufacturers m_proposal ON m_proposal.id = m_proposal_ids.mid AND m_proposal.manufacturer_id = m_proposal_ids.manufacturer_id AND m_proposal.created_by = m_proposal_ids.created_by
                LEFT JOIN users u ON cl.created_by = u.id
                WHERE cl.filament_id = ? AND f.inventory_id = ?
                ORDER BY cl.consumption_date DESC, cl.created_at DESC
            ");
            $stmt->execute([$userId, $filamentId, $inventoryId]);
        } catch (PDOException $e) {
            error_log("SQL Error in consumption list (filament_id=$filamentId): " . $e->getMessage());
            throw $e;
        }
    } else {
        // Get consumption for entire inventory
        // Use INNER JOIN to ensure filament exists and belongs to the inventory
        try {
            $stmt = $pdo->prepare("
                SELECT cl.id, cl.amount_grams, ABS(cl.amount_grams) as consumed_weight, cl.consumption_date, cl.description as note, cl.created_at,
                       COALESCE(m_proposal.name, m_approved.name) AS manufacturer, f.material, f.color_name as color, f.user_display_id, f.location,
                       u.email as created_by_email
                FROM consumption_log cl
                INNER JOIN filaments f ON cl.filament_id = f.id
                LEFT JOIN (SELECT manufacturer_id, MAX(id) AS mid FROM manufacturers WHERE approved = 1 AND invalidated_at IS NULL GROUP BY manufacturer_id) m_approved_ids ON f.manufacturer_id = m_approved_ids.manufacturer_id
                LEFT JOIN manufacturers m_approved ON m_approved.id = m_approved_ids.mid AND m_approved.manufacturer_id = m_approved_ids.manufacturer_id
                LEFT JOIN (SELECT manufacturer_id, created_by, MAX(id) AS mid FROM manufacturers WHERE approved = 0 AND invalidated_at IS NULL GROUP BY manufacturer_id, created_by) m_proposal_ids ON f.manufacturer_id = m_proposal_ids.manufacturer_id AND m_proposal_ids.created_by = ?
                LEFT JOIN manufacturers m_proposal ON m_proposal.id = m_proposal_ids.mid AND m_proposal.manufacturer_id = m_proposal_ids.manufacturer_id AND m_proposal.created_by = m_proposal_ids.created_by
                LEFT JOIN users u ON cl.created_by = u.id
                WHERE f.inventory_id = ?
                ORDER BY cl.consumption_date DESC, cl.created_at DESC
                LIMIT 100
            ");
            $stmt->execute([$userId, $inventoryId]);
        } catch (PDOException $e) {
            error_log("SQL Error in consumption list (inventory_id=$inventoryId): " . $e->getMessage());
            throw $e;
        }
    }

    $consumptions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($consumptions);

} catch (Exception $e) {
    error_log('eFil consumption/list: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Server error']);
}
