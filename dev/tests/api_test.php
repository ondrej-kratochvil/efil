<?php
declare(strict_types=1);

/**
 * Testy API přes skutečný HTTP server (php -S) a testovací databázi z .env.
 * Spuštění: php dev/tests/api_test.php
 *
 * Databáze se SMAŽE a založí znovu, proto musí mít v názvu „test“ nebo „audit“.
 */

require __DIR__ . '/../../config.php';

$dbName = (string) ($_ENV['DB_NAME'] ?? '');
if (!preg_match('/test|audit/i', $dbName)) {
    fwrite(STDERR, "Databáze '$dbName' není testovací, test končí.\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/dev/sql/init_db.php'), $initOut, $initRc);
if ($initRc !== 0 || !str_contains(implode("\n", $initOut), 'initialized')) {
    fwrite(STDERR, implode("\n", $initOut) . "\n");
    exit(2);
}

$port = (int) (getenv('EFIL_TEST_PORT') ?: 8220);
$tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/efil_test_' . getmypid();
mkdir($tmp);
$mailFile = "$tmp/mail.txt";
$logFile = "$tmp/server.log";
$server = proc_open([
    PHP_BINARY,
    '-d', 'error_reporting=-1',
    '-d', 'log_errors=1',
    '-d', "error_log=$tmp/php.log",
    '-d', "sys_temp_dir=$tmp",
    '-d', "session.save_path=$tmp",
    '-d', 'sendmail_path=' . str_replace('\\', '/', PHP_BINARY) . " $root/dev/tests/support/mail_catcher.php $mailFile",
    '-S', "127.0.0.1:$port", '-t', $root,
], [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']], $pipes, $root);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

$failed = 0;
$passed = 0;

function check(string $name, bool $ok, mixed $detail = null): void
{
    global $failed, $passed;
    if ($ok) {
        $passed++;
        echo "[PASS] $name\n";
        return;
    }
    $failed++;
    echo "[FAIL] $name" . ($detail === null ? '' : ' | ' . json_encode($detail, JSON_UNESCAPED_UNICODE)) . "\n";
}

final class Client
{
    /** @var array<string, string> */
    public array $cookies = [];
    public string $rawHeaders = '';
    public string $body = '';

    /**
     * @param array<string, mixed>|null $json
     * @param string[] $headers
     * @return array{0: int, 1: mixed}
     */
    public function request(string $path, ?array $json = null, array $headers = [], ?string $method = null): array
    {
        global $port;
        $ch = curl_init("http://127.0.0.1:$port/$path");
        $cookie = implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CUSTOMREQUEST => $method ?? ($json === null ? 'GET' : 'POST'),
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $cookie === '' ? [] : ["Cookie: $cookie"], $headers),
        ]);
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
        }
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $this->rawHeaders = substr($raw, 0, $size);
        $this->body = substr($raw, $size);
        preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r\n]*)/mi', $this->rawHeaders, $m, PREG_SET_ORDER);
        foreach ($m as $c) {
            $this->cookies[$c[1]] = $c[2];
        }

        return [$code, json_decode($this->body, true)];
    }

    public static function user(string $email, string $password = 'Heslo-pro-test1'): self
    {
        $c = new self();
        $c->request('api/auth/register.php', ['email' => $email, 'password' => $password]);
        [$code] = $c->request('api/auth/login.php', ['email' => $email, 'password' => $password]);
        check("registrace a přihlášení $email", $code === 200, $code);
        return $c;
    }

    /** @param array<string, mixed> $extra */
    public function addFilament(array $extra = []): array
    {
        return $this->request('api/filaments/save.php', $extra + ['mat' => 'PLA', 'color' => 'Modrá', 'hex' => '#0000ff', 'g' => 1000]);
    }
}

function lastMailToken(): string
{
    global $mailFile;
    clearstatcache();
    $mail = is_file($mailFile) ? (string) file_get_contents($mailFile) : '';
    return preg_match_all('/reset-password\?token=([A-Za-z0-9_.\-]+)/', $mail, $m) ? end($m[1]) : '';
}

function mailCount(): int
{
    global $mailFile;
    clearstatcache();
    return is_file($mailFile) ? substr_count((string) file_get_contents($mailFile), '=====') : 0;
}

try {
    // --- Stránky a neplatné vstupy ---
    $anon = new Client();
    foreach (['', 'index.php', 'wizard/mat', 'help', 'reset-password?token=x'] as $page) {
        [$code] = $anon->request($page);
        check("stránka /$page", $code === 200 && str_contains($anon->body, '</html>') && !preg_match('/(Warning|Notice|Deprecated|Fatal error):/', $anon->body), $code);
    }
    check('bezpečnostní hlavičky', (bool) preg_match('/Content-Security-Policy: .*frame-ancestors/i', $anon->rawHeaders) && str_contains($anon->rawHeaders, 'nosniff'));
    check('stránka nenačítá cizí skripty', !preg_match('#<script[^>]+src="https?://#', $anon->body));
    $endpoints = [];
    foreach (glob("$root/api/*/*.php") as $file) {
        $name = str_replace('\\', '/', substr($file, strlen($root) + 1));
        if (!preg_match('#^api/(helpers|vendor|auth)/#', $name)) {
            $endpoints[] = $name;
        }
    }
    check('nalezeno dost endpointů', count($endpoints) > 30, count($endpoints));
    foreach ($endpoints as $endpoint) {
        [$code] = $anon->request($endpoint, []);
        check("bez přihlášení 401: $endpoint", $code === 401, [$code, $anon->body]);
    }

    // --- Přihlášení ---
    $a = Client::user('a@example.com');
    check('cookie je HttpOnly a SameSite', (bool) preg_match('/Set-Cookie: PHPSESSID=.*HttpOnly.*SameSite=Lax/i', $a->rawHeaders), $a->rawHeaders);
    $fix = new Client();
    $fix->request('api/auth/me.php');
    $before = $fix->cookies['PHPSESSID'] ?? '';
    $fix->request('api/auth/login.php', ['email' => 'a@example.com', 'password' => 'Heslo-pro-test1']);
    check('po přihlášení nové ID session', $before !== '' && $before !== ($fix->cookies['PHPSESSID'] ?? ''));
    [$code] = $anon->request('api/auth/login.php', ['email' => ['x'], 'password' => ['y']]);
    check('pole místo textu = 400', $code === 400, $code);
    [$code] = $anon->request('api/auth/register.php', ['email' => 'a@example.com', 'password' => 'Heslo-pro-test1']);
    check('dvojí registrace = 409', $code === 409, $code);

    foreach ($endpoints as $endpoint) {
        if (preg_match('#(account/delete|logout)#', $endpoint)) {
            continue;
        }
        [$code] = $a->request($endpoint, ['id' => ['x'], 'name' => ['y']]);
        check("nesmyslný vstup bez výpisu chyby: $endpoint", !str_contains($a->body, 'SQLSTATE') && !str_contains($a->body, 'Stack trace') && json_decode($a->body) !== null, [$code, substr($a->body, 0, 200)]);
    }

    // --- Požadavky z cizích stránek ---
    [$code] = $a->request('api/manufacturers/create.php', ['name' => 'CSRF'], ['Sec-Fetch-Site: cross-site']);
    check('cizí stránka (Sec-Fetch-Site) = 403', $code === 403, $code);
    [$code] = $a->request('api/manufacturers/create.php', ['name' => 'CSRF'], ['Origin: https://jinde.example']);
    check('cizí stránka (Origin) = 403', $code === 403, $code);
    [$code] = $a->request('api/manufacturers/create.php', ['name' => 'Vlastní A'], ['Sec-Fetch-Site: same-origin', "Origin: http://127.0.0.1:$port"]);
    check('vlastní stránka projde', $code === 200, $code);
    $privateA = (int) (json_decode($a->body, true)['id'] ?? 0);
    [$code] = $a->request('api/inventory/share.php');
    check('zápis přes GET = 405', $code === 405, $code);

    // --- Filamenty a čerpání ---
    [$code, $res] = $a->addFilament(['man_id' => $privateA, 'loc' => '01', 'price' => 500]);
    check('vytvoření filamentu', $code === 201, [$code, $res]);
    $filA = (int) ($res['id'] ?? 0);
    [$code] = $a->request('api/filaments/consume.php', ['filament_id' => $filA, 'amount_grams' => -100, 'consumption_date' => '2026-12-01']);
    check('čerpání', $code === 200, $code);
    [, $list] = $a->request('api/filaments/list.php');
    check('zůstatek 900 g a název výrobce', (int) ($list[0]['g'] ?? 0) === 900 && ($list[0]['man'] ?? '') === 'Vlastní A', $list);
    [, $opts] = $a->request('api/data/options.php');
    check('umístění „01“ zůstává textem', ($opts['locations'] ?? null) === ['01'], $opts['locations'] ?? null);
    [, $stats] = $a->request('api/dashboard/stats.php');
    check('hodnota skladu 450 Kč', (int) ($stats['total_value_czk'] ?? 0) === 450, $stats);
    foreach (['hex' => 'red" onload="x', 'date' => '2026-02-31', 'g' => -5, 'mat' => str_repeat('x', 51)] as $field => $value) {
        [$code] = $a->addFilament([$field => $value]);
        check("neplatné pole $field = 400", $code === 400, $code);
    }

    // --- Cizí data ---
    $b = Client::user('b@example.com');
    [$code] = $b->request('api/filaments/consume.php', ['filament_id' => $filA, 'amount_grams' => -10]);
    check('cizí filament nejde čerpat', $code === 403, $code);
    [$code] = $b->addFilament(['id' => $filA]);
    check('cizí filament nejde upravit', $code === 403, $code);
    [$code] = $b->request('api/filaments/delete.php', ['id' => $filA]);
    check('cizí filament nejde smazat', $code === 404 || $code === 400, $code);
    [$code] = $b->addFilament(['man_id' => $privateA]);
    check('cizí soukromý výrobce nejde použít', $code === 400, $code);
    [$code] = $b->request('api/spools/create.php', ['color' => 'x', 'material' => 'y', 'manufacturer_ids' => [$privateA]]);
    check('cizí soukromý výrobce nejde dát k cívce', $code === 400, $code);
    [, $s] = $a->request('api/spools/create.php', ['color' => 'černá', 'material' => 'plast', 'weight_grams' => 200]);
    $spoolA = (int) ($s['id'] ?? 0);
    [$code] = $b->addFilament(['spool_id' => $spoolA]);
    check('cizí soukromá cívka nejde použít', $spoolA > 0 && $code === 400, $code);
    $invA = (int) $pdo->query("SELECT i.id FROM inventories i JOIN users u ON u.id = i.owner_id WHERE u.email = 'a@example.com'")->fetchColumn();
    [$code] = $b->request('api/inventory/switch.php', ['inventory_id' => $invA]);
    check('do cizí evidence nejde přepnout', $code === 403, $code);
    [$code] = $b->request('api/admin/stats.php');
    check('statistiky jen pro správce', $code === 403, $code);

    // --- Sdílení: zápis do aktivní evidence, konec přístupu po odebrání ---
    [, $share] = $a->request('api/inventory/share.php', []);
    [$code] = $b->request('api/inventory/join.php', ['code' => $share['code'] ?? '']);
    check('připojení kódem', $code === 200, $code);
    $b->request('api/inventory/switch.php', ['inventory_id' => $invA]);
    [$code, $res] = $b->addFilament(['color' => 'Od B']);
    $inv = (int) $pdo->query('SELECT inventory_id FROM filaments WHERE id = ' . (int) ($res['id'] ?? 0))->fetchColumn();
    check('nový filament patří do přepnuté evidence', $code === 201 && $inv === $invA, [$code, $inv, $invA]);
    [$code] = $b->addFilament(['id' => $filA, 'man_id' => $privateA, 'color' => 'Upraveno', 'loc' => '01']);
    check('člen se zápisem upraví sdílený filament i s výrobcem vlastníka', $code === 200, $code);
    [, $opts] = $b->request('api/data/options.php');
    check('nabídky jsou z přepnuté evidence', in_array('01', $opts['locations'] ?? [], true), $opts['locations'] ?? null);

    $idB = (int) $pdo->query("SELECT id FROM users WHERE email = 'b@example.com'")->fetchColumn();
    $a->request('api/users/update-role.php', ['user_id' => $idB, 'role' => 'read']);
    [$code] = $b->addFilament();
    check('člen jen se čtením nezapíše', $code === 403, $code);
    [$code] = $a->request('api/users/remove.php', ['user_id' => $idB]);
    check('odebrání člena', $code === 200, $code);
    [, $list] = $b->request('api/filaments/list.php');
    check('odebraný člen už data nevidí', $list === [], $list);
    [$code] = $b->request('api/inventory/join.php', ['code' => $share['code'] ?? '']);
    check('starý kód pozvánky po odebrání neplatí', $code === 404, $code);

    // --- Kód pro sdílení: nový zruší starý, po 7 dnech neplatí ---
    $a->request('api/inventory/switch.php', ['inventory_id' => $invA]);
    [, $old] = $a->request('api/inventory/share.php', []);
    [, $new] = $a->request('api/inventory/share.php', []);
    check('nové sdílení vydá nový kód', is_string($old['code'] ?? null) && is_string($new['code'] ?? null) && $old['code'] !== $new['code'], [$old, $new]);
    [$code] = $b->request('api/inventory/join.php', ['code' => $old['code'] ?? '']);
    check('předchozí kód sdílení neplatí', $code === 404, $code);
    $pdo->exec('UPDATE inventory_access SET created_at = NOW() - INTERVAL 8 DAY');
    [$code] = $b->request('api/inventory/join.php', ['code' => $new['code'] ?? '']);
    check('kód sdílení po 7 dnech neplatí', $code === 404, $code);

    // --- Číselníky: návrh nemění společná data ---
    $pdo->exec("INSERT INTO spool_types (spool_type_id, color, material, weight_grams, public, approved, created_by) VALUES (900, 'bílá', 'karton', 150, 1, 1, 1)");
    $pdo->exec('INSERT INTO spool_manufacturer (spool_id, manufacturer_id) VALUES (900, 1)');
    [$code] = $b->request('api/spools/update.php', ['id' => 900, 'color' => 'jiná', 'manufacturer_ids' => []]);
    $links = (int) $pdo->query('SELECT COUNT(*) FROM spool_manufacturer WHERE spool_id = 900')->fetchColumn();
    check('návrh nechá vazby na výrobce', $code === 200 && $links === 1, [$code, $links]);

    // --- Role se čte z databáze ---
    $pdo->exec("UPDATE users SET role = 'admin_efil' WHERE email = 'a@example.com'");
    [$code] = $a->request('api/admin/stats.php');
    check('správce vidí statistiky', $code === 200, $code);
    [$code] = $a->request('api/spools/approve.php', ['id' => 900]);
    check('správce schválí návrh', $code === 200, $code);
    $pdo->exec("UPDATE users SET role = 'user' WHERE email = 'a@example.com'");
    [$code] = $a->request('api/manufacturers/pending.php');
    check('odebraná role správce platí hned', $code === 403, $code);

    // --- Demo účet ---
    $demo = new Client();
    [$code] = $demo->request('api/auth/login.php', ['email' => 'demo@efil.cz', 'password' => 'demo1234']);
    check('demo se přihlásí', $code === 200, $code);
    [, $list] = $demo->request('api/filaments/list.php');
    check('demo vidí data', is_array($list) && count($list) === 7, is_array($list) ? count($list) : $list);
    foreach ([
        'account/change-password' => ['current_password' => 'demo1234', 'new_password' => 'jineheslo1'],
        'account/change-email' => ['new_email' => 'jiny@example.com', 'password' => 'demo1234'],
        'account/delete' => ['password' => 'demo1234', 'confirmation' => 'SMAZAT'],
        'manufacturers/create' => ['name' => 'Z dema'],
        'filaments/save' => ['mat' => 'PLA', 'color' => 'x', 'hex' => '#000000'],
    ] as $endpoint => $body) {
        [$code] = $demo->request("api/$endpoint.php", $body);
        check("demo nesmí $endpoint", $code === 403, $code);
    }

    // --- Obnova hesla ---
    $evil = ['Host: utocnik.example'];
    [$code] = $anon->request('api/auth/forgot-password.php', ['email' => 'b@example.com'], $evil);
    $mail = (string) @file_get_contents($mailFile);
    check('odkaz v e-mailu nevychází z hlavičky Host', $code === 200 && lastMailToken() !== '' && !str_contains($mail, 'utocnik.example'), $code);
    $token = lastMailToken();
    [$code] = $anon->request('api/auth/reset-password.php', ['token' => $token, 'password' => 'Nove-heslo-1']);
    check('nastavení nového hesla', $code === 200, $code);
    [$code] = $anon->request('api/auth/reset-password.php', ['token' => $token, 'password' => 'Nove-heslo-2']);
    check('odkaz jde použít jen jednou', $code === 400, $code);
    [$code] = $b->request('api/filaments/list.php');
    check('změna hesla ukončí ostatní přihlášení', $code === 401, $code);
    [$code] = $anon->request('api/auth/reset-password.php', ['token' => $token . 'x', 'password' => 'Nove-heslo-2']);
    check('upravený token neprojde', $code === 400, $code);
    $count = mailCount();
    for ($i = 0; $i < 4; $i++) {
        $anon->request('api/auth/forgot-password.php', ['email' => 'a@example.com']);
    }
    check('na jeden účet nejvýš 3 e-maily za hodinu', mailCount() - $count === 3, mailCount() - $count);
    $count = mailCount();
    $anon->request('api/auth/forgot-password.php', ['email' => 'demo@efil.cz']);
    check('demo účtu se obnova neposílá', mailCount() === $count);

    // --- Pozvání nového člověka ---
    [$code] = $a->request('api/users/add.php', ['email' => 'novy@example.com', 'role' => 'read']);
    check('pozvání nového uživatele', $code === 200, [$code, $a->body]);
    [$code] = $anon->request('api/auth/reset-password.php', ['token' => lastMailToken(), 'password' => 'Nove-heslo-3']);
    check('pozvaný si nastaví heslo', $code === 200, $code);
    $n = new Client();
    [$code] = $n->request('api/auth/login.php', ['email' => 'novy@example.com', 'password' => 'Nove-heslo-3']);
    [, $list] = $n->request('api/filaments/list.php');
    check('pozvaný vidí sdílenou evidenci', $code === 200 && is_array($list) && count($list) >= 2, $code);
    [$code] = $n->request('api/filaments/delete.php', ['id' => $filA]);
    check('pozvaný se čtením nesmaže filament', $code === 403 || $code === 400, $code);

    // --- Pozvání člověka, který už účet má: přístup začne až přijetím odkazu z e-mailu ---
    $inviteCode = static function () use ($mailFile): string {
        clearstatcache();
        return preg_match_all('/\?invite=(inv-[0-9a-f]+)/', (string) @file_get_contents($mailFile), $m) ? end($m[1]) : '';
    };
    $invCount = static fn (Client $c): int => count((array) $c->request('api/inventory/list.php')[1]);
    $e = Client::user('pozvany@example.com');
    $before = $invCount($e);
    [$code] = $a->request('api/users/add.php', ['email' => 'pozvany@example.com', 'role' => 'manage']);
    $invite = $inviteCode();
    check('pozvánka odejde e-mailem', $code === 200 && $invite !== '', [$code, $a->body]);
    check('odpověď kód pozvánky neprozradí', !str_contains($a->body, 'inv-'));
    check('bez přijetí pozvaný evidenci nevidí', $invCount($e) === $before, $invCount($e));
    [, $share] = $a->request('api/inventory/share.php', []);
    // Že nové sdílení nezruší čekající pozvánku, ověří její přijetí níže
    check('sdílení nevydá kód z pozvánky', is_string($share['code'] ?? null) && !str_starts_with($share['code'], 'inv-'), $share);
    [$code] = $anon->request('api/inventory/join.php', ['code' => $invite]);
    check('pozvánku nejde přijmout bez přihlášení', $code === 401, $code);
    [$code] = $e->request('api/inventory/join.php', ['code' => $invite]);
    check('přijetí pozvánky', $code === 200 && $invCount($e) === $before + 1, [$code, $e->body]);
    $stmt = $pdo->prepare('SELECT m.role FROM inventory_members m JOIN users u ON u.id = m.user_id WHERE u.email = ?');
    $stmt->execute(['pozvany@example.com']);
    check('role odpovídá pozvánce', $stmt->fetchColumn() === 'manage');
    $f = Client::user('druhy@example.com');
    [$code] = $f->request('api/inventory/join.php', ['code' => $invite]);
    check('pozvánka jde použít jen jednou', $code === 404, $code);
    $a->request('api/users/add.php', ['email' => 'druhy@example.com', 'role' => 'read']);
    $pdo->exec("UPDATE inventory_access SET created_at = NOW() - INTERVAL 8 DAY WHERE access_code LIKE 'inv-%'");
    [$code] = $f->request('api/inventory/join.php', ['code' => $inviteCode()]);
    check('pozvánka po 7 dnech neplatí', $code === 404, $code);
    $a->request('api/users/add.php', ['email' => 'druhy@example.com', 'role' => 'read']);
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute(['pozvany@example.com']);
    [$code] = $a->request('api/users/remove.php', ['user_id' => (int) $stmt->fetchColumn()]);
    [$code2] = $f->request('api/inventory/join.php', ['code' => $inviteCode()]);
    check('odebrání člena zruší čekající pozvánky', $code === 200 && $code2 === 404, [$code, $code2]);
    [$code] = $f->request('api/auth/logout.php');
    [, $me] = $f->request('api/auth/me.php');
    check('odhlášení přes GET neprojde', $code === 405 && ($me['authenticated'] ?? null) === true, $code);

    // --- Změna hesla, omezení pokusů, smazání účtu, odhlášení ---
    [$code] = $a->request('api/account/change-password.php', ['current_password' => 'Heslo-pro-test1', 'new_password' => 'Heslo-pro-test2']);
    [$code2] = $a->request('api/filaments/list.php');
    check('změna hesla nechá vlastní přihlášení', $code === 200 && $code2 === 200, [$code, $code2]);
    [$code] = $fix->request('api/filaments/list.php');
    check('druhé přihlášení změnou hesla skončí', $code === 401, $code);
    $codes = [];
    for ($i = 0; $i < 11; $i++) {
        [$codes[]] = $anon->request('api/auth/login.php', ['email' => 'a@example.com', 'password' => 'spatne']);
    }
    check('po 10 chybných pokusech 429', $codes[9] === 401 && $codes[10] === 429, $codes);
    [$code] = $anon->request('api/auth/login.php', ['email' => 'á@example.com', 'password' => 'spatne']);
    check('jiný zápis téhož e-mailu má společný limit', $code === 429, $code);
    [$code] = $n->request('api/account/delete.php', ['password' => 'Nove-heslo-3', 'confirmation' => 'SMAZAT']);
    check('smazání účtu', $code === 200, $code);
    [$code] = $a->request('api/auth/logout.php', []);
    [, $me] = $a->request('api/auth/me.php');
    check('odhlášení', $code === 200 && ($me['authenticated'] ?? null) === false, $me);

    // --- Tajný klíč ---
    require_once "$root/api/helpers/jwt.php";
    foreach (['', 'kratky', 'your-secret-key-change-this-in-production', 'default-insecure-secret-change-in-production'] as $secret) {
        $refused = false;
        try {
            requireJwtSecret($secret);
        } catch (RuntimeException) {
            $refused = true;
        }
        check('zástupný klíč odmítnut (délka ' . strlen($secret) . ')', $refused);
    }

    // --- Pravidla .htaccess (vestavěný server je nepoužívá, proto se ověřují samotné vzory) ---
    preg_match_all('/^\s*RewriteRule (\S+) - \[(NC,)?F,L\]/m', (string) file_get_contents("$root/.htaccess"), $rules, PREG_SET_ORDER);
    $denied = static function (string $path) use ($rules): bool {
        foreach ($rules as $rule) {
            if (preg_match('#' . $rule[1] . '#' . (($rule[2] ?? '') !== '' ? 'i' : ''), $path) === 1) {
                return true;
            }
        }
        return false;
    };
    foreach (['config.php', 'init_db.php', 'init_db.php/', 'init_db.php/x', 'update_schema2.php', 'database/schema.sql', 'api/helpers/session.php', '.env'] as $path) {
        check("zakázaná cesta $path", $denied($path));
    }
    foreach (['index.php', 'api/auth/login.php', 'api/users/update-role.php', 'assets/js/app.js', 'wizard/mat'] as $path) {
        check("povolená cesta $path", !$denied($path));
    }
    [$code] = $anon->request('dev/sql/init_db.php');
    check('inicializace databáze jen z příkazové řádky', $code === 403, $code);

    $phpLog = is_file("$tmp/php.log") ? (string) file_get_contents("$tmp/php.log") : '';
    preg_match_all('/PHP (Warning|Notice|Deprecated|Fatal error).*/', $phpLog, $m);
    check('v logu nejsou varování PHP', $m[0] === [], array_slice(array_unique($m[0]), 0, 5));
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (glob("$tmp/*") as $file) {
        @unlink($file);
    }
    @rmdir($tmp);
}

echo "\nPHP " . PHP_VERSION . ": prošlo $passed, selhalo $failed\n";
exit($failed > 0 ? 1 : 0);
