<?php
declare(strict_types=1);

/**
 * Change user email
 * POST /api/account/change-email.php
 * 
 * Body: { new_email, password }
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/demo.php';

startAppSession($pdo);
requirePost();

header('Content-Type: application/json');

// Check authentication
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Nepřihlášen']);
    exit;
}

$userId = $_SESSION['user_id'];

// Get request data
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Neplatný JSON']);
    exit;
}
$newEmail = is_string($data['new_email'] ?? null) ? trim($data['new_email']) : '';
$password = is_string($data['password'] ?? null) ? $data['password'] : '';

// Validate input
if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['error' => 'Neplatná emailová adresa']);
    exit;
}

try {
    denyDemoUser($pdo, (int) $userId);

    // Get current user data
    $stmt = $pdo->prepare("SELECT email, password_hash FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    
    if (!$user) {
        http_response_code(404);
        echo json_encode(['error' => 'Uživatel nenalezen']);
        exit;
    }
    
    if ($user['password_hash'] === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Účet nemá nastavené heslo. Použijte odkaz z e-mailu pro první nastavení hesla.']);
        exit;
    }
    
    // Check if email is the same
    if ($user['email'] === $newEmail) {
        http_response_code(400);
        echo json_encode(['error' => 'Nový email je stejný jako současný']);
        exit;
    }
    
    // Verify password
    if (!password_verify($password, $user['password_hash'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Nesprávné heslo']);
        exit;
    }
    
    // Check if new email already exists
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
    $stmt->execute([$newEmail, $userId]);
    
    if ($stmt->fetch()) {
        http_response_code(400);
        echo json_encode(['error' => 'Tento email je již používán']);
        exit;
    }
    
    // Update email
    $stmt = $pdo->prepare("UPDATE users SET email = ? WHERE id = ?");
    $stmt->execute([$newEmail, $userId]);
    
    $_SESSION['email'] = $newEmail;
    
    echo json_encode([
        'success' => true,
        'message' => 'Email byl změněn'
    ]);
    
} catch (PDOException $e) {
    error_log('eFil account/change-email: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Chyba serveru']);
}
