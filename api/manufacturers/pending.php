<?php
declare(strict_types=1);

/**
 * Seznam čekajících návrhů na změnu výrobců (approved=0, invalidated_at IS NULL).
 * Pouze pro admin_efil.
 * GET /api/manufacturers/pending.php
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';

startAppSession($pdo);

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Nepřihlášen']);
    exit;
}

if (($_SESSION['role'] ?? '') !== 'admin_efil') {
    http_response_code(403);
    echo json_encode(['error' => 'Pouze pro administrátora']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT
            m.manufacturer_id AS id,
            m.name AS proposed_name,
            m.created_at AS proposed_at,
            m.created_by AS proposed_by_user_id,
            u.email AS proposed_by_email,
            m_approved.name AS current_approved_name
        FROM manufacturers m
        JOIN users u ON u.id = m.created_by
        LEFT JOIN (SELECT manufacturer_id, MAX(id) AS mid FROM manufacturers WHERE approved = 1 AND invalidated_at IS NULL GROUP BY manufacturer_id) m_approved_ids ON m.manufacturer_id = m_approved_ids.manufacturer_id
        LEFT JOIN manufacturers m_approved ON m_approved.id = m_approved_ids.mid AND m_approved.manufacturer_id = m_approved_ids.manufacturer_id
        WHERE m.approved = 0 AND m.invalidated_at IS NULL
        ORDER BY m.created_at ASC
    ");
    $stmt->execute();
    $list = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($list);
} catch (PDOException $e) {
    error_log('eFil manufacturers/pending: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Chyba databáze']);
}
