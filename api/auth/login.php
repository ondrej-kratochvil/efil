<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../helpers/session.php';
require_once __DIR__ . '/../helpers/rate_limit.php';

startAppSession($pdo);

header('Content-Type: application/json');

function jsonResponse($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Method not allowed'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_string($input['email'] ?? null) || !is_string($input['password'] ?? null)) {
    jsonResponse(['error' => 'Missing credentials'], 400);
}

$email = $input['email'];
$password = $input['password'];

// Neúspěšné pokusy za 15 minut: 10 na účet z jedné adresy, 50 na účet celkem, 100 z jedné adresy
$window = 900;
$stmt = $pdo->prepare("SELECT id, email, password_hash, role FROM users WHERE email = ?");
$stmt->execute([$email]);
$user = $stmt->fetch();
// U existujícího účtu se pokusy počítají podle jeho ID
$account = $user ? 'id' . $user['id'] : strtolower(trim($email));
$limits = [
    'login|' . clientIp() . '|' . $account => 10,
    'login|' . $account => 50,
    'login|' . clientIp() => 100,
];
foreach ($limits as $key => $max) {
    if (rateLimitExceeded($key, $max, $window)) {
        jsonResponse(['error' => 'Příliš mnoho pokusů o přihlášení. Zkuste to znovu za 15 minut.'], 429);
    }
}

try {
    // Hash se ověřuje i u neznámého účtu, aby se z doby odpovědi nepoznalo, jestli existuje
    $hash = $user['password_hash'] ?? '$2y$10$c7Xw4B//24MSRAExVvqkJeDq5z/8xWfOeMXDG5Uxxspv1BpOFP.Ia';
    $passwordOk = password_verify($password, $hash);

    if ($user && $user['password_hash'] !== null && $passwordOk) {
        // Login success
        loginSession($user);
        rateLimitClear('login|' . clientIp() . '|' . $account);

        // Set default inventory_id if user has any inventory (owned first, then shared)
        $stmtInv = $pdo->prepare("
            SELECT inv.id, inv.is_demo, inv.role, inv._priority FROM (
                SELECT i.id, i.is_demo, 'owner' as role, 1 as _priority
                FROM inventories i
                WHERE i.owner_id = ?
                UNION
                SELECT i.id, i.is_demo, COALESCE(im.role, 'read') as role, 0 as _priority
                FROM inventories i
                JOIN inventory_members im ON i.id = im.inventory_id
                WHERE im.user_id = ?
            ) AS inv
            ORDER BY inv._priority DESC, inv.id ASC
            LIMIT 1
        ");
        $stmtInv->execute([$user['id'], $user['id']]);
        $inv = $stmtInv->fetch();
        
        if ($inv) {
            $_SESSION['inventory_id'] = $inv['id'];
            $_SESSION['inventory_role'] = $inv['role'];
            $_SESSION['is_demo'] = $inv['is_demo'];
        }

        jsonResponse([
            'message' => 'Login successful',
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
                'role' => $user['role']
            ]
        ]);
    } else {
        foreach (array_keys($limits) as $key) {
            rateLimitHit($key, $window);
        }
        jsonResponse(['error' => 'Invalid credentials'], 401);
    }

} catch (Exception $e) {
    error_log('eFil auth/login: ' . $e->getMessage());
    jsonResponse(['error' => 'Server error'], 500);
}
