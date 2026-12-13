<?php
declare(strict_types=1);

/*
 * Database Absensi SDN Ciburayut 01 (fallback wrapper untuk modul Cloud Guru).
 * Kredensial asli disimpan di server via env var ABSENSI_DB_* atau database.local.php.
 */

$absEnv = static function (array $names): ?string {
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

$absLocalCfg = [];
$absLocalPath = __DIR__ . '/database.local.php';
if (is_file($absLocalPath)) {
    $loaded = require $absLocalPath;
    if (is_array($loaded)) {
        $absLocalCfg = $loaded;
    } else {
        error_log('absensi_sd/config/database.local.php must return an array.');
    }
}

$host     = $absEnv(['ABSENSI_DB_HOST', 'DB_HOST']) ?? (string)($absLocalCfg['host'] ?? 'localhost');
$user     = $absEnv(['ABSENSI_DB_USER', 'DB_USER']) ?? (string)($absLocalCfg['username'] ?? $absLocalCfg['user'] ?? '');
$password = $absEnv(['ABSENSI_DB_PASS', 'DB_PASS']) ?? (string)($absLocalCfg['password'] ?? $absLocalCfg['pass'] ?? '');
$database = $absEnv(['ABSENSI_DB_NAME', 'DB_NAME']) ?? (string)($absLocalCfg['database'] ?? $absLocalCfg['name'] ?? '');

if ($user === '' || $database === '') {
    http_response_code(500);
    exit('Konfigurasi database Absensi belum disetel pada server.');
}

$koneksi = false;
try {
    $koneksi = @mysqli_connect($host, $user, $password, $database);
} catch (Throwable $e) {
    error_log('Cloud Guru Absensi database exception: ' . $e->getMessage());
    $koneksi = false;
}

if (!$koneksi) {
    error_log('Cloud Guru Absensi database connection failed: ' . mysqli_connect_error());
    http_response_code(500);
    exit('Layanan database sementara tidak tersedia.');
}

mysqli_set_charset($koneksi, 'utf8mb4');
