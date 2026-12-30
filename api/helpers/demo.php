<?php
declare(strict_types=1);

/**
 * Demo mode access: block write/update/delete in demo inventory unless user is admin_efil.
 * Centralizes MySQL TINYINT(1) normalization and admin check.
 *
 * @param PDO $pdo Database connection
 * @param int $userId Current user ID
 * @param mixed $isDemoRaw is_demo value from DB (TINYINT(1) may be int or string)
 * @param string|null $errorMessage Custom 403 message (default: generic demo restriction)
 * @return void Exits with 403 JSON if demo mode and user is not admin
 */
function checkDemoModeAccess(PDO $pdo, int $userId, $isDemoRaw, ?string $errorMessage = null): void
{
    $stmt = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $isAdmin = ($user && $user['role'] === 'admin_efil');

    // MySQL TINYINT(1) may be returned as int or string; use int comparison to avoid (bool)'0' quirks
    $isDemo = ((int)($isDemoRaw ?? 0) === 1);

    if ($isDemo && !$isAdmin) {
        http_response_code(403);
        echo json_encode([
            'error' => $errorMessage ?? 'V demo režimu nelze upravovat data. Vytvořte si vlastní účet pro plný přístup.'
        ]);
        exit;
    }
}

/**
 * Je uživatel sdílený demo účet (vlastník demo evidence, který není správce)?
 */
function isDemoUser(PDO $pdo, int $userId): bool
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM inventories i
        JOIN users u ON u.id = i.owner_id
        WHERE i.owner_id = ? AND i.is_demo = 1 AND u.role <> 'admin_efil'
        LIMIT 1
    ");
    $stmt->execute([$userId]);

    return $stmt->fetchColumn() !== false;
}

/**
 * Demo účet má veřejně známé heslo, proto nesmí měnit svůj účet ani společné číselníky.
 */
function denyDemoUser(PDO $pdo, int $userId): void
{
    if (isDemoUser($pdo, $userId)) {
        http_response_code(403);
        echo json_encode(['error' => 'V demo režimu nelze upravovat data. Vytvořte si vlastní účet pro plný přístup.']);
        exit;
    }
}
