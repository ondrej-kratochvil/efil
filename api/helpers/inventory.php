<?php
declare(strict_types=1);

/**
 * Inventory helper: resolve active inventory and manage-access for the current user.
 */

/** Začátek kódu jednorázové pozvánky z e-mailu. Kódy pro sdílení (share.php) ho nemají. */
const INVITE_PREFIX = 'inv-';

/** Jak dlouho platí pozvánka z e-mailu i kód pro sdílení (dny). */
const INVITE_DAYS = 7;

/**
 * Ensures the user has manage access to the inventory (owner, manage role, or admin_efil).
 * Sends 404/403 JSON response and exits on failure.
 *
 * @param PDO $pdo Database connection
 * @param int $inventoryId Inventory ID
 * @param int $userId Current user ID
 * @return array Inventory row (id, owner_id, name, is_admin) for use by caller
 */
function requireInventoryManageAccess(PDO $pdo, int $inventoryId, int $userId): array
{
    $stmt = $pdo->prepare("
        SELECT i.id, i.owner_id, i.name, i.is_demo, im.role AS member_role
        FROM inventories i
        LEFT JOIN inventory_members im ON im.inventory_id = i.id AND im.user_id = ?
        WHERE i.id = ?
    ");
    $stmt->execute([$userId, $inventoryId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(404);
        echo json_encode(['error' => 'Evidence nenalezena']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $isAdmin = $user && $user['role'] === 'admin_efil';
    $isOwner = (int) $row['owner_id'] === $userId;
    $isManage = $row['member_role'] === 'manage';

    if (!$isOwner && !$isAdmin && !$isManage) {
        http_response_code(403);
        echo json_encode(['error' => 'Nedostatečná oprávnění']);
        exit;
    }

    return [
        'id' => (int) $row['id'],
        'owner_id' => (int) $row['owner_id'],
        'name' => $row['name'],
        'is_demo' => $row['is_demo'] ?? null,
        'is_admin' => $isAdmin,
    ];
}

/**
 * Aktuální oprávnění uživatele k evidenci: owner, manage, write, read. Správce má manage všude.
 *
 * @return array{id: int, role: string, is_demo: int}|null Null, když přístup nemá
 */
function getInventoryAccess(PDO $pdo, int $inventoryId, int $userId): ?array
{
    $stmt = $pdo->prepare("
        SELECT i.owner_id, i.is_demo, im.role AS member_role, u.role AS user_role
        FROM inventories i
        JOIN users u ON u.id = ?
        LEFT JOIN inventory_members im ON im.inventory_id = i.id AND im.user_id = u.id
        WHERE i.id = ?
    ");
    $stmt->execute([$userId, $inventoryId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    if ((int) $row['owner_id'] === $userId) {
        $role = 'owner';
    } elseif ($row['user_role'] === 'admin_efil') {
        $role = 'manage';
    } else {
        $role = $row['member_role'];
    }

    return $role === null ? null : ['id' => $inventoryId, 'role' => $role, 'is_demo' => (int) $row['is_demo']];
}

/**
 * Returns the active inventory ID for the given user.
 * Uses $_SESSION['inventory_id'] if set and the user still has access to it; otherwise selects the first available
 * inventory (owned or shared) and optionally stores it in session.
 *
 * @param PDO $pdo Database connection
 * @param int $userId Current user ID
 * @param bool $updateSession If true, set $_SESSION['inventory_id'] when resolving from DB
 * @return int|null Inventory ID or null if user has no inventory
 */
function getInventoryIdForUser(PDO $pdo, int $userId, bool $updateSession = false): ?int
{
    $inventoryId = $_SESSION['inventory_id'] ?? null;
    if ($inventoryId !== null && $inventoryId !== '') {
        if (getInventoryAccess($pdo, (int) $inventoryId, $userId) !== null) {
            return (int) $inventoryId;
        }
        // Přístup mezitím skončil (odebrání z evidence, smazaná evidence)
        unset($_SESSION['inventory_id'], $_SESSION['inventory_role'], $_SESSION['is_demo']);
    }

    // Prefer owned inventory over shared (same logic as login.php)
    $stmtInv = $pdo->prepare("
        SELECT inv.id FROM (
            SELECT i.id, 1 AS _priority
            FROM inventories i
            WHERE i.owner_id = ?
            UNION
            SELECT i.id, 0 AS _priority
            FROM inventories i
            JOIN inventory_members im ON i.id = im.inventory_id
            WHERE im.user_id = ?
        ) AS inv
        ORDER BY inv._priority DESC, inv.id ASC
        LIMIT 1
    ");
    $stmtInv->execute([$userId, $userId]);
    $inv = $stmtInv->fetch(PDO::FETCH_ASSOC);

    if (!$inv) {
        return null;
    }

    $id = (int) $inv['id'];
    if ($updateSession) {
        $_SESSION['inventory_id'] = $id;
    }
    return $id;
}
