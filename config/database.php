<?php
declare(strict_types=1);

/**
 * Cloud Guru database configuration.
 *
 * Reads CLOUD_DB_* / DB_* environment variables first, then falls back
 * to server-only config/database.local.php if present.
 */

$cgEnv = static function (array $names): ?string {
    foreach ($names as $name) {
        $val = getenv($name);
        if ($val === false || $val === '') {
            $val = $_ENV[$name] ?? ($_SERVER[$name] ?? '');
        }
        if (is_string($val) && $val !== '') {
            return $val;
        }
    }
    return null;
};

$localCfg = [];
$localPath = __DIR__ . '/database.local.php';
if (is_file($localPath)) {
    $loaded = require $localPath;
    if (is_array($loaded)) {
        $localCfg = $loaded;
    } else {
        error_log('config/database.local.php must return an array.');
    }
}

$host     = $cgEnv(['CLOUD_DB_HOST', 'DB_HOST']) ?? (string)($localCfg['host'] ?? 'localhost');
$database = $cgEnv(['CLOUD_DB_NAME', 'DB_NAME']) ?? (string)($localCfg['database'] ?? $localCfg['name'] ?? '');
$user     = $cgEnv(['CLOUD_DB_USER', 'DB_USER']) ?? (string)($localCfg['username'] ?? $localCfg['user'] ?? '');
$password = $cgEnv(['CLOUD_DB_PASS', 'DB_PASS']) ?? (string)($localCfg['password'] ?? $localCfg['pass'] ?? '');

if ($database === '' || $user === '') {
    error_log('Konfigurasi database Cloud Guru belum disetel (CLOUD_DB_* / config/database.local.php).');
    http_response_code(500);
    throw new RuntimeException('Konfigurasi database Cloud Guru belum disetel pada server.');
}

if (!defined('DB_HOST')) define('DB_HOST', $host);
if (!defined('DB_NAME')) define('DB_NAME', $database);
if (!defined('DB_USER')) define('DB_USER', $user);
if (!defined('DB_PASS')) define('DB_PASS', $password);

if (!defined('ABSENSI_DB_HOST') && ($cgEnv(['ABSENSI_DB_HOST', 'DB_HOST']) !== null)) {
    define('ABSENSI_DB_HOST', $cgEnv(['ABSENSI_DB_HOST', 'DB_HOST']) ?? $host);
}
if (!defined('ABSENSI_DB_NAME') && ($cgEnv(['ABSENSI_DB_NAME', 'DB_NAME']) !== null)) {
    define('ABSENSI_DB_NAME', $cgEnv(['ABSENSI_DB_NAME', 'DB_NAME']) ?? $database);
}
if (!defined('ABSENSI_DB_USER') && ($cgEnv(['ABSENSI_DB_USER', 'DB_USER']) !== null)) {
    define('ABSENSI_DB_USER', $cgEnv(['ABSENSI_DB_USER', 'DB_USER']) ?? $user);
}
if (!defined('ABSENSI_DB_PASS') && ($cgEnv(['ABSENSI_DB_PASS', 'DB_PASS']) !== null)) {
    define('ABSENSI_DB_PASS', $cgEnv(['ABSENSI_DB_PASS', 'DB_PASS']) ?? $password);
}

try {
    $pdo = new PDO(
        'mysql:host=' . $host . ';dbname=' . $database . ';charset=utf8mb4',
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    error_log('Cloud Guru database connection failed: ' . $e->getMessage());
    http_response_code(500);
    throw new RuntimeException('Layanan database sementara tidak tersedia.', 0, $e);
}
