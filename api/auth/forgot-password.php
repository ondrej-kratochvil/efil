<?php
declare(strict_types=1);

/**
 * Request password reset
 * POST /api/auth/forgot-password.php
 *
 * Body: { email }
 *
 * Sends password reset email with JWT token
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/jwt.php';
require_once __DIR__ . '/../helpers/email.php';
require_once __DIR__ . '/../helpers/demo.php';
require_once __DIR__ . '/../helpers/rate_limit.php';

startAppSession($pdo);
requirePost();

header('Content-Type: application/json');

// Get request data
$data = json_decode(file_get_contents('php://input'), true);
$email = is_string($data['email'] ?? null) ? trim($data['email']) : '';

// Validate input
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['error' => 'Neplatná emailová adresa']);
    exit;
}

// Klíč se kontroluje před dotazem na účet, aby odpověď neprozradila, jestli účet existuje
requireJwtSecret($jwtSecret);

if (rateLimitExceeded('forgot|' . clientIp(), 20, 3600)) {
    sendJson(['error' => 'Příliš mnoho požadavků. Zkuste to znovu za hodinu.'], 429);
}
rateLimitHit('forgot|' . clientIp(), 3600);

$accountKey = 'forgot|' . strtolower($email);
$tooManyForAccount = rateLimitExceeded($accountKey, 3, 3600);
rateLimitHit($accountKey, 3600);

try {
    // Check if user exists
    $stmt = $pdo->prepare("SELECT id, email, password_hash FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Always return success to prevent email enumeration
    // but only send email if user exists
    if ($user && !$tooManyForAccount && !isDemoUser($pdo, (int) $user['id'])) {
        // Generate password reset token (1 hour)
        $token = generateJWT([
            'email' => $user['email'],
            'purpose' => 'password_reset',
            'fp' => passwordFingerprint($user['password_hash'])
        ], $jwtSecret, 3600);

        // Build reset URL - get root of application (not /api)
        $baseUrl = getFullBaseUrl();
        $resetUrl = $baseUrl . '/reset-password?token=' . $token;

        // Send email; on failure still return success to prevent email enumeration
        $emailSent = sendPasswordResetEmail($user['email'], $resetUrl, $smtpConfig);
        if (!$emailSent) {
            // Log for debugging; do not expose to client (same response as when user missing)
            error_log('Forgot-password: failed to send reset email to ' . $email);
        }
    }

    echo json_encode([
        'success' => true,
        'message' => 'Pokud účet existuje, byl odeslán email s instrukcemi'
    ]);

} catch (PDOException $e) {
    error_log('eFil auth/forgot-password: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Chyba serveru']);
}
