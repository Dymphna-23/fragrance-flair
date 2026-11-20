<?php
/**
 * Shared PDO connection for the CRM.
 * Use FF_DB_* environment variables or a private database.local.php config on shared hosting.
 */
declare(strict_types=1);

function db(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $production = strtolower((string) (getenv('FF_ENV') ?: 'local')) === 'production';
    $localFile = __DIR__ . '/database.local.php';
    $local = is_file($localFile) ? require $localFile : [];
    $local = is_array($local) ? $local : [];
    $value = static function (string $environmentName, string $key, string $fallback = '') use ($local): string {
        $environmentValue = getenv($environmentName);
        if ($environmentValue !== false && $environmentValue !== '') {
            return (string) $environmentValue;
        }
        return (string) ($local[$key] ?? $fallback);
    };

    $host = $value('FF_DB_HOST', 'host', $production ? '' : '127.0.0.1');
    $database = $value('FF_DB_NAME', 'database', $production ? '' : 'fragrance_flair_crm');
    $username = $value('FF_DB_USER', 'username', $production ? '' : 'root');
    $password = $value('FF_DB_PASS', 'password', '');
    if ($host === '' || $database === '' || $username === '' || ($production && $password === '')) {
        throw new RuntimeException('Database credentials are not configured. Set FF_DB_* or backend/config/database.local.php.');
    }

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $database);
    $connection = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $connection;
}
