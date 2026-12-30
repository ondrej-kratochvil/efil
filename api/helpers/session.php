<?php
declare(strict_types=1);

/**
 * Společný začátek API endpointů: zpracování neočekávaných chyb, kontrola původu
 * požadavku, nastavení session cookie a ověření přihlášeného uživatele proti DB.
 */

require_once __DIR__ . '/headers.php';

/**
 * Odešle JSON odpověď a ukončí skript.
 *
 * @param array<string, mixed> $data
 */
function sendJson(array $data, int $code = 200): never
{
    http_response_code($code);
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode($data);
    exit;
}

/**
 * Spustí session endpointu. Volat hned po načtení config.php.
 */
function startAppSession(PDO $pdo): void
{
    set_exception_handler(static function (Throwable $e): void {
        error_log('eFil API: ' . $e);
        sendJson(['error' => 'Chyba serveru'], 500);
    });

    sendSecurityHeaders();

    if (!isSameOriginRequest($_SERVER)) {
        sendJson(['error' => 'Požadavek z cizího webu byl odmítnut'], 403);
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => str_starts_with(getFullBaseUrl(), 'https://'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    refreshSessionUser($pdo);
}

/**
 * Zápisové požadavky přijímá jen z vlastní stránky. Rozhoduje Sec-Fetch-Site, u starších
 * prohlížečů Origin. Klient bez obou hlaviček není prohlížeč a cizí cookie poslat neumí.
 *
 * @param array<string, mixed> $server Obsah $_SERVER
 */
function isSameOriginRequest(array $server): bool
{
    if (in_array($server['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'OPTIONS'], true)) {
        return true;
    }
    $site = (string) ($server['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($site !== '') {
        return in_array($site, ['same-origin', 'none'], true);
    }
    $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return true;
    }
    $host = preg_replace('/:\d+$/', '', (string) ($server['HTTP_HOST'] ?? ''));

    return strcasecmp((string) parse_url($origin, PHP_URL_HOST), (string) $host) === 0;
}

/**
 * Zápisové endpointy přijímají jen POST.
 */
function requirePost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        sendJson(['error' => 'Method not allowed'], 405);
    }
}

/**
 * Otisk hesla: po změně hesla přestanou platit ostatní přihlášení i vydané odkazy.
 */
function passwordFingerprint(?string $passwordHash): string
{
    return substr(hash('sha256', 'efil|' . ($passwordHash ?? '')), 0, 32);
}

/**
 * Přihlásí uživatele do čisté session s novým ID.
 *
 * @param array<string, mixed> $user Řádek users (id, email, role, password_hash)
 */
function loginSession(array $user): void
{
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['email'] = $user['email'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['pwd'] = passwordFingerprint($user['password_hash']);
}

/**
 * Srovná session s databází: smazaný účet nebo změněné heslo přihlášení ukončí,
 * role a e-mail se převezmou z databáze.
 */
function refreshSessionUser(PDO $pdo): void
{
    if (!isset($_SESSION['user_id'])) {
        return;
    }
    $stmt = $pdo->prepare('SELECT id, email, role, password_hash FROM users WHERE id = ?');
    $stmt->execute([(int) $_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !hash_equals(passwordFingerprint($user['password_hash']), (string) ($_SESSION['pwd'] ?? ''))) {
        $_SESSION = [];
        return;
    }
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['email'] = $user['email'];
    $_SESSION['role'] = $user['role'];
}
