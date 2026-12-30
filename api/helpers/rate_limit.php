<?php
declare(strict_types=1);

/**
 * Omezení počtu pokusů. Časy pokusů jsou v dočasných souborech, takže není potřeba
 * změna databáze. Když soubor nejde zapsat, pokus projde a chyba jde do logu.
 */

function rateLimitFile(string $key): string
{
    // __DIR__ odděluje víc instalací na jednom serveru
    return sys_get_temp_dir() . '/efil_rl_' . hash('sha256', __DIR__ . '|' . $key);
}

/**
 * @param array<mixed> $times
 * @return int[]
 */
function rateLimitRecent(array $times, int $windowSeconds, int $now): array
{
    return array_values(array_filter($times, static fn ($t) => is_int($t) && $t > $now - $windowSeconds));
}

/**
 * Je limit pro klíč vyčerpaný? Nic nezapisuje.
 */
function rateLimitExceeded(string $key, int $max, int $windowSeconds): bool
{
    $file = rateLimitFile($key);
    $raw = is_file($file) ? @file_get_contents($file) : false;
    $times = $raw === false ? [] : json_decode($raw, true);

    return count(rateLimitRecent(is_array($times) ? $times : [], $windowSeconds, time())) >= $max;
}

/**
 * Započítá pokus.
 */
function rateLimitHit(string $key, int $windowSeconds): void
{
    $handle = @fopen(rateLimitFile($key), 'c+');
    if ($handle === false) {
        error_log('eFil: omezení pokusů nejde zapsat do ' . sys_get_temp_dir());
        return;
    }
    flock($handle, LOCK_EX);
    $times = json_decode((string) stream_get_contents($handle), true);
    $times = rateLimitRecent(is_array($times) ? $times : [], $windowSeconds, time());
    $times[] = time();
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) json_encode(array_slice($times, -500)));
    flock($handle, LOCK_UN);
    fclose($handle);
}

function rateLimitClear(string $key): void
{
    $file = rateLimitFile($key);
    if (is_file($file)) {
        @unlink($file);
    }
}

function clientIp(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli');
}
