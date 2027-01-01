<?php
declare(strict_types=1);

/**
 * Add user to inventory
 * POST /api/users/add.php
 *
 * Body: { email, role }
 *
 * If user exists: sends an invitation link, access starts after the invited person accepts it
 * If user doesn't exist: creates account without password and sends setup email
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/inventory.php';
require_once __DIR__ . '/../helpers/demo.php';
require_once __DIR__ . '/../helpers/jwt.php';
require_once __DIR__ . '/../helpers/email.php';
require_once __DIR__ . '/../helpers/rate_limit.php';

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
$inventoryId = $_SESSION['inventory_id'] ?? null;

if (!$inventoryId) {
    http_response_code(400);
    echo json_encode(['error' => 'Žádná aktivní evidence']);
    exit;
}

// Get request data
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Neplatná nebo prázdná data (očekává se JSON objekt)']);
    exit;
}
$email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
$role = $data['role'] ?? 'read';

// Validate input
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['error' => 'Neplatná emailová adresa']);
    exit;
}

if (!in_array($role, ['read', 'write', 'manage'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Neplatná role']);
    exit;
}

try {
    $inventory = requireInventoryManageAccess($pdo, (int) $inventoryId, (int) $userId);
    checkDemoModeAccess($pdo, (int) $userId, $inventory['is_demo'] ?? null, 'V demo režimu nelze upravovat přístupy uživatelů.');

    // Pozvánka posílá e-mail na libovolnou adresu
    if (rateLimitExceeded('invite|' . $userId, 20, 3600)) {
        http_response_code(429);
        echo json_encode(['error' => 'Příliš mnoho pozvánek. Zkuste to znovu za hodinu.']);
        exit;
    }
    rateLimitHit('invite|' . $userId, 3600);

    // Check if user exists
    $stmt = $pdo->prepare("SELECT id, email, password_hash FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $targetUser = $stmt->fetch();

    if ($targetUser) {
        // User exists - check if already in inventory (as member)
        $stmt = $pdo->prepare("SELECT id FROM inventory_members WHERE inventory_id = ? AND user_id = ?");
        $stmt->execute([$inventoryId, $targetUser['id']]);

        if ($stmt->fetch()) {
            http_response_code(400);
            echo json_encode(['error' => 'Uživatel je již v evidenci']);
            exit;
        }

        // Check if user is the owner of this inventory
        if ((int) $inventory['owner_id'] === (int) $targetUser['id']) {
            http_response_code(400);
            echo json_encode(['error' => 'Vlastník inventáře nemůže být přidán jako člen']);
            exit;
        }

        // Přístup začne až přijetím pozvánky z e-mailu (api/inventory/join.php)
        $pdo->beginTransaction();
        try {
            $code = INVITE_PREFIX . bin2hex(random_bytes(16));
            $stmt = $pdo->prepare("INSERT INTO inventory_access (inventory_id, access_code, permission) VALUES (?, ?, ?)");
            $stmt->execute([$inventoryId, $code, $role]);

            $acceptUrl = getFullBaseUrl() . '/?invite=' . $code;
            $emailSent = sendInventoryInvitationEmail($email, $inventory['name'], $acceptUrl, $smtpConfig);
            if (!$emailSent) {
                $pdo->rollBack();
                http_response_code(503);
                echo json_encode([
                    'error' => 'Nepodařilo se odeslat e-mail s pozvánkou. Pozvánka neplatí. Zkontrolujte konfiguraci SMTP a zkuste to znovu.'
                ]);
                exit;
            }

            $pdo->commit();
            echo json_encode([
                'success' => true,
                'message' => 'Pozvánka odeslána. Uživatel se v seznamu objeví, až ji přijme.',
                'user_existed' => true
            ]);
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }

    } else {
        // User doesn't exist - create account without password (transaction: rollback if email fails)
        requireJwtSecret($jwtSecret);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("INSERT INTO users (email, password_hash, role) VALUES (?, NULL, 'user')");
            $stmt->execute([$email]);
            $newUserId = $pdo->lastInsertId();
            $newUserId = $newUserId !== false && $newUserId !== '' ? (int) $newUserId : 0;
            if ($newUserId <= 0) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['error' => 'Vytvoření uživatele se nezdařilo']);
                exit;
            }

            $stmt = $pdo->prepare("INSERT INTO inventory_members (inventory_id, user_id, role) VALUES (?, ?, ?)");
            $stmt->execute([$inventoryId, $newUserId, $role]);

            $token = generateJWT(['email' => $email, 'purpose' => 'setup_password', 'fp' => passwordFingerprint(null)], $jwtSecret, 86400);
            $baseUrl = getFullBaseUrl();
            $setupUrl = $baseUrl . '/reset-password?token=' . $token;

            $emailSent = sendNewAccountEmail($email, $inventory['name'], $setupUrl, $smtpConfig);
            if (!$emailSent) {
                $pdo->rollBack();
                http_response_code(503);
                echo json_encode([
                    'error' => 'Nepodařilo se odeslat e-mail s odkazem pro nastavení hesla. Účet nebyl vytvořen. Zkontrolujte konfiguraci SMTP a zkuste to znovu.'
                ]);
                exit;
            }

            $pdo->commit();
            echo json_encode([
                'success' => true,
                'message' => 'Účet vytvořen a uživatel přidán',
                'user_existed' => false
            ]);
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

} catch (PDOException $e) {
    error_log('eFil users/add: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Chyba databáze']);
}
