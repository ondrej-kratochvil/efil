<?php
declare(strict_types=1);

/**
 * Reset password with token
 * POST /api/auth/reset-password.php
 * 
 * Body: { token, password }
 * 
 * Verifies JWT token and sets new password
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/jwt.php';

startAppSession($pdo);
requirePost();

header('Content-Type: application/json');

// Get request data
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Neplatný JSON']);
    exit;
}
$token = is_string($data['token'] ?? null) ? $data['token'] : '';
$password = is_string($data['password'] ?? null) ? $data['password'] : '';

// Validate input
if (!$token) {
    http_response_code(400);
    echo json_encode(['error' => 'Token chybí']);
    exit;
}

if (strlen($password) < 8) {
    http_response_code(400);
    echo json_encode(['error' => 'Heslo musí mít alespoň 8 znaků']);
    exit;
}

try {
    // Verify token
    $payload = verifyJWT($token, requireJwtSecret($jwtSecret));
    
    if (!$payload) {
        http_response_code(400);
        echo json_encode(['error' => 'Neplatný nebo expirovaný token']);
        exit;
    }
    
    // Check purpose (can be password_reset or setup_password)
    $validPurposes = ['password_reset', 'setup_password'];
    if (!isset($payload['purpose']) || !in_array($payload['purpose'], $validPurposes)) {
        http_response_code(400);
        echo json_encode(['error' => 'Neplatný token']);
        exit;
    }
    
    $email = $payload['email'] ?? '';
    
    if (!$email) {
        http_response_code(400);
        echo json_encode(['error' => 'Neplatný token']);
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT id, password_hash FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Odkaz platí jen pro heslo, ke kterému byl vydán, takže jde použít jednou
    if (!$user || !hash_equals(passwordFingerprint($user['password_hash']), (string) ($payload['fp'] ?? ''))) {
        http_response_code(400);
        echo json_encode(['error' => 'Neplatný nebo již použitý odkaz. Požádejte o nový.']);
        exit;
    }

    // Update password
    $passwordHash = password_hash($password, PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
    $stmt->execute([$passwordHash, $user['id']]);

    echo json_encode([
        'success' => true,
        'message' => 'Heslo bylo úspěšně změněno'
    ]);
    
} catch (PDOException $e) {
    error_log('eFil auth/reset-password: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Chyba serveru']);
}
