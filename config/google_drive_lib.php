<?php
declare(strict_types=1);

/* Google Drive integration library (Master Drive Sekolah + isolasi folder per guru).
 * Keep google_drive.php server-only. */
require_once __DIR__ . '/database.php';
$storageCatalogFile = dirname(__DIR__) . '/includes/storage_folders_catalog.php';
if (is_file($storageCatalogFile)) {
    require_once $storageCatalogFile;
}
$googleDriveConfig = __DIR__ . '/google_drive.php';
if (!is_file($googleDriveConfig)) {
    throw new RuntimeException('config/google_drive.php belum dibuat, salin dari config/google_drive.example.php.');
}
require_once $googleDriveConfig;

if (!isset($pdo) || !($pdo instanceof PDO)) {
    throw new RuntimeException('Koneksi database PDO ($pdo) tidak tersedia dari config/config.php.');
}

function gdrive_is_placeholder(string $val): bool {
    $v = strtoupper(trim($val));
    if ($v === '') return true;
    foreach (['YOUR_', 'SET_THIS', 'GENERATE_RANDOM', 'ISI_CLIENT', 'ISI_TOKEN', 'ISI_SECRET', 'CHANGE_THIS'] as $prefix) {
        if (strpos($v, $prefix) === 0) return true;
    }
    return false;
}

function gdrive_is_configured(): bool {
    if (!defined('GOOGLE_DRIVE_CLIENT_ID') || !defined('GOOGLE_DRIVE_CLIENT_SECRET') || !defined('GOOGLE_DRIVE_REDIRECT_URI') || !defined('GOOGLE_DRIVE_TOKEN_KEY')) {
        return false;
    }
    if (gdrive_is_placeholder((string)GOOGLE_DRIVE_CLIENT_ID)) return false;
    if (gdrive_is_placeholder((string)GOOGLE_DRIVE_CLIENT_SECRET)) return false;
    if (gdrive_is_placeholder((string)GOOGLE_DRIVE_TOKEN_KEY)) return false;
    return trim((string)GOOGLE_DRIVE_REDIRECT_URI) !== '';
}

function gdrive_user_id(): int {
    foreach (['user_id', 'id_user', 'guru_id', 'id_guru', 'id'] as $key) {
        if (isset($_SESSION[$key]) && is_numeric($_SESSION[$key])) return (int)$_SESSION[$key];
    }
    foreach (['user', 'guru', 'pengguna'] as $key) {
        if (isset($_SESSION[$key]) && is_array($_SESSION[$key])) {
            foreach (['id', 'user_id', 'id_user', 'guru_id'] as $sub) {
                if (isset($_SESSION[$key][$sub]) && is_numeric($_SESSION[$key][$sub])) return (int)$_SESSION[$key][$sub];
            }
        }
    }
    return 0;
}

function gdrive_is_admin(): bool {
    $role = strtolower(trim((string)($_SESSION['role'] ?? '')));
    if (in_array($role, ['admin', 'administrator', 'operator'], true)) {
        return true;
    }
    return gdrive_user_id() === 1;
}

function gdrive_encrypt(string $plain): string {
    $key = hash('sha256', (string)GOOGLE_DRIVE_TOKEN_KEY, true);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) throw new RuntimeException('Enkripsi token Google Drive gagal.');
    return base64_encode($iv . $tag . $cipher);
}

function gdrive_decrypt(string $encoded): string {
    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Data token Google Drive tidak valid.');
    $key = hash('sha256', (string)GOOGLE_DRIVE_TOKEN_KEY, true);
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if (!is_string($plain)) throw new RuntimeException('Token Google Drive tidak dapat dibuka.');
    return $plain;
}

function gdrive_require_tables(): void {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS google_drive_connections (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id BIGINT UNSIGNED NOT NULL UNIQUE,
      google_email VARCHAR(255) DEFAULT NULL,
      google_name VARCHAR(255) DEFAULT NULL,
      refresh_token_enc MEDIUMTEXT DEFAULT NULL,
      access_token_enc MEDIUMTEXT DEFAULT NULL,
      access_token_expires_at DATETIME DEFAULT NULL,
      token_expires_at DATETIME DEFAULT NULL,
      root_folder_id VARCHAR(255) DEFAULT NULL,
      administrasi_folder_id VARCHAR(255) DEFAULT NULL,
      perencanaan_folder_id VARCHAR(255) DEFAULT NULL,
      asesmen_folder_id VARCHAR(255) DEFAULT NULL,
      school_root_folder_id VARCHAR(255) DEFAULT NULL,
      extra_folders_json TEXT DEFAULT NULL,
      is_master TINYINT(1) NOT NULL DEFAULT 0,
      uses_master TINYINT(1) NOT NULL DEFAULT 0,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      INDEX idx_gdrive_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $requiredCols = [
        'google_email'            => 'VARCHAR(255) DEFAULT NULL',
        'google_name'             => 'VARCHAR(255) DEFAULT NULL',
        'access_token_expires_at' => 'DATETIME DEFAULT NULL',
        'token_expires_at'        => 'DATETIME DEFAULT NULL',
        'root_folder_id'          => 'VARCHAR(255) DEFAULT NULL',
        'administrasi_folder_id'  => 'VARCHAR(255) DEFAULT NULL',
        'perencanaan_folder_id'   => 'VARCHAR(255) DEFAULT NULL',
        'asesmen_folder_id'       => 'VARCHAR(255) DEFAULT NULL',
        'school_root_folder_id'   => 'VARCHAR(255) DEFAULT NULL',
        'extra_folders_json'      => 'TEXT DEFAULT NULL',
        'is_master'               => 'TINYINT(1) NOT NULL DEFAULT 0',
        'uses_master'             => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];
    $columns = $pdo->query("SHOW COLUMNS FROM google_drive_connections")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($requiredCols as $column => $definition) {
        if (!in_array($column, $columns, true)) {
            try {
                $pdo->exec("ALTER TABLE google_drive_connections ADD COLUMN `$column` $definition");
            } catch (PDOException $migrationError) {
                $verified = $pdo->query("SHOW COLUMNS FROM google_drive_connections")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array($column, $verified, true)) {
                    throw $migrationError;
                }
            }
        }
    }
    $pdo->exec("UPDATE google_drive_connections SET access_token_expires_at=COALESCE(access_token_expires_at,token_expires_at), token_expires_at=COALESCE(token_expires_at,access_token_expires_at)");
}

function gdrive_master_connection(): ?array {
    global $pdo;
    gdrive_require_tables();
    $st = $pdo->query("SELECT * FROM google_drive_connections WHERE is_master = 1 AND refresh_token_enc IS NOT NULL AND refresh_token_enc <> '' ORDER BY user_id ASC LIMIT 1");
    $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
    if (is_array($row) && !empty($row['refresh_token_enc'])) {
        return $row;
    }

    /* Fallback bila master lama tersimpan untuk user admin sebelum kolom is_master ada */
    try {
        $uCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
        $uIdCol = in_array('id_user', $uCols, true) ? 'id_user' : (in_array('id', $uCols, true) ? 'id' : '');
        if ($uIdCol !== '') {
            $stAdm = $pdo->query(
                "SELECT g.* FROM google_drive_connections g
                 LEFT JOIN users u ON u.`$uIdCol` = g.user_id
                 WHERE g.refresh_token_enc IS NOT NULL AND g.refresh_token_enc <> ''
                   AND (g.user_id = 1 OR LOWER(COALESCE(u.role, '')) IN ('admin', 'administrator', 'operator'))
                 ORDER BY (g.user_id = 1) DESC, g.user_id ASC LIMIT 1"
            );
            $admRow = $stAdm ? $stAdm->fetch(PDO::FETCH_ASSOC) : false;
            if (is_array($admRow) && !empty($admRow['refresh_token_enc'])) {
                $pdo->prepare('UPDATE google_drive_connections SET is_master = 1 WHERE user_id = ?')->execute([(int)$admRow['user_id']]);
                $admRow['is_master'] = 1;
                return $admRow;
            }
        }
    } catch (Throwable $e) {
        error_log('gdrive_master_connection fallback: ' . $e->getMessage());
    }
    return null;
}

function gdrive_effective_connection(int $userId): array {
    global $pdo;
    gdrive_require_tables();
    $masterRow = gdrive_master_connection();

    $st = $pdo->prepare('SELECT * FROM google_drive_connections WHERE user_id = ? LIMIT 1');
    $st->execute([$userId]);
    $userRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($masterRow && !empty($masterRow['refresh_token_enc'])) {
        return [
            'connected'      => true,
            'mode'           => 'master',
            'email'          => (string)($masterRow['google_email'] ?? ''),
            'name'           => (string)($masterRow['google_name'] ?? ''),
            'token_owner_id' => (int)$masterRow['user_id'],
            'user_row'       => $userRow,
            'master_row'     => $masterRow,
        ];
    }

    if ($userRow && !empty($userRow['refresh_token_enc'])) {
        return [
            'connected'      => true,
            'mode'           => 'personal',
            'email'          => (string)($userRow['google_email'] ?? ''),
            'name'           => (string)($userRow['google_name'] ?? ''),
            'token_owner_id' => $userId,
            'user_row'       => $userRow,
            'master_row'     => null,
        ];
    }

    return [
        'connected'      => false,
        'mode'           => 'none',
        'email'          => '',
        'name'           => '',
        'token_owner_id' => 0,
        'user_row'       => $userRow,
        'master_row'     => null,
    ];
}

function gdrive_store_tokens(int $userId, array $tokens, bool $asMaster = false): void {
    global $pdo;
    gdrive_require_tables();
    $expires = date('Y-m-d H:i:s', time() + max(60, (int)($tokens['expires_in'] ?? 3600) - 60));
    $stmt = $pdo->prepare('SELECT refresh_token_enc FROM google_drive_connections WHERE user_id=? LIMIT 1');
    $stmt->execute([$userId]);
    $old = $stmt->fetch(PDO::FETCH_ASSOC);
    $refresh = !empty($tokens['refresh_token']) ? gdrive_encrypt((string)$tokens['refresh_token']) : ($old['refresh_token_enc'] ?? null);
    if (!$refresh) throw new RuntimeException('Google tidak mengirim refresh token. Cabut akses aplikasi dari akun Google lalu hubungkan ulang.');
    if (empty($tokens['access_token'])) throw new RuntimeException('Google tidak mengirim access token.');
    $access = gdrive_encrypt((string)$tokens['access_token']);

    if ($asMaster) {
        $pdo->prepare('UPDATE google_drive_connections SET is_master = 0 WHERE user_id <> ?')->execute([$userId]);
    }

    $columns = $pdo->query("SHOW COLUMNS FROM google_drive_connections")->fetchAll(PDO::FETCH_COLUMN);
    $values = [
        'user_id'           => $userId,
        'refresh_token_enc' => $refresh,
        'access_token_enc'  => $access,
    ];
    if (in_array('access_token_expires_at', $columns, true)) $values['access_token_expires_at'] = $expires;
    if (in_array('token_expires_at', $columns, true)) $values['token_expires_at'] = $expires;
    if (in_array('is_master', $columns, true)) $values['is_master'] = $asMaster ? 1 : 0;
    if (in_array('uses_master', $columns, true)) $values['uses_master'] = $asMaster ? 0 : 0;

    $names = array_keys($values);
    $quoted = implode(',', array_map(static fn($name) => '`' . $name . '`', $names));
    $marks = implode(',', array_fill(0, count($names), '?'));
    $updates = [];
    foreach (array_slice($names, 1) as $name) {
        $updates[] = '`' . $name . '`=VALUES(`' . $name . '`)';
    }
    $sql = 'INSERT INTO google_drive_connections (' . $quoted . ') VALUES (' . $marks . ') ON DUPLICATE KEY UPDATE ' . implode(',', $updates);
    $pdo->prepare($sql)->execute(array_values($values));
}

function gdrive_access_token(int $userId): string {
    global $pdo;
    $eff = gdrive_effective_connection($userId);
    if (!$eff['connected']) {
        throw new RuntimeException('Penyimpanan pusat Google Drive belum terhubung. Hubungi Admin Sekolah.');
    }
    $tokenOwnerId = (int)$eff['token_owner_id'];
    $row = ($eff['mode'] === 'master') ? $eff['master_row'] : $eff['user_row'];
    if (!$row || empty($row['refresh_token_enc'])) {
        throw new RuntimeException('Akun Google Drive belum terhubung.');
    }
    if (!empty($row['access_token_enc']) && !empty($row['access_token_expires_at']) && strtotime((string)$row['access_token_expires_at']) > time() + 60) {
        return gdrive_decrypt((string)$row['access_token_enc']);
    }
    $post = http_build_query([
        'client_id'     => GOOGLE_DRIVE_CLIENT_ID,
        'client_secret' => GOOGLE_DRIVE_CLIENT_SECRET,
        'refresh_token' => gdrive_decrypt((string)$row['refresh_token_enc']),
        'grant_type'    => 'refresh_token',
    ]);
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $post,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if ($err || $status < 200 || $status >= 300 || !is_array($data) || empty($data['access_token'])) {
        throw new RuntimeException('Pembaruan token Google gagal. Periksa izin Drive dan konfigurasi OAuth.');
    }
    $access = gdrive_encrypt((string)$data['access_token']);
    $expiry = date('Y-m-d H:i:s', time() + max(60, (int)($data['expires_in'] ?? 3600) - 60));
    $pdo->prepare('UPDATE google_drive_connections SET access_token_enc=?, access_token_expires_at=?, token_expires_at=? WHERE user_id=?')
        ->execute([$access, $expiry, $expiry, $tokenOwnerId]);
    return (string)$data['access_token'];
}

function gdrive_api(int $userId, string $method, string $url, ?array $json = null, ?string $uploadPath = null, ?string $mime = null) {
    $token = gdrive_access_token($userId);
    $ch = curl_init($url);
    $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
    $opts = [CURLOPT_CUSTOMREQUEST => strtoupper($method), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120];
    if ($uploadPath !== null) {
        $boundary = 'gdrive' . bin2hex(random_bytes(12));
        $meta = json_encode($json ?? [], JSON_UNESCAPED_SLASHES);
        $file = file_get_contents($uploadPath);
        if ($file === false) throw new RuntimeException('File upload tidak dapat dibaca.');
        $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n$meta\r\n--$boundary\r\nContent-Type: " . ($mime ?: 'application/octet-stream') . "\r\n\r\n" . $file . "\r\n--$boundary--";
        $headers[] = 'Content-Type: multipart/related; boundary=' . $boundary;
        $opts[CURLOPT_POSTFIELDS] = $body;
    } elseif ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opts);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (!is_string($raw) || $err) throw new RuntimeException('Koneksi Google Drive gagal.');
    if ($status < 200 || $status >= 300) {
        $d = json_decode($raw, true);
        throw new RuntimeException('Google Drive API HTTP ' . $status . ': ' . substr((string)($d['error']['message'] ?? $raw), 0, 240));
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $raw;
}

function gdrive_about(int $userId): array {
    $r = gdrive_api($userId, 'GET', 'https://www.googleapis.com/drive/v3/about?fields=user(displayName,emailAddress)');
    return is_array($r) ? $r : [];
}

function gdrive_decode_extra_folders(?string $raw): array {
    $raw = trim((string)$raw);
    if ($raw === '') return [];
    $dec = json_decode($raw, true);
    if (!is_array($dec)) return [];
    $clean = [];
    foreach ($dec as $k => $v) {
        if (is_string($k) && is_string($v) && trim($v) !== '') {
            $clean[$k] = trim($v);
        }
    }
    return $clean;
}

function gdrive_allowed_folder_keys(): array {
    if (function_exists('cg_storage_folders_catalog')) {
        return array_keys(cg_storage_folders_catalog());
    }
    return ['root_folder_id', 'administrasi_folder_id', 'perencanaan_folder_id', 'asesmen_folder_id'];
}

function gdrive_resolved_folders_map(int $userId, ?array $eff = null): array {
    if ($eff === null) {
        $eff = gdrive_effective_connection($userId);
    }
    $userRow = $eff['user_row'] ?? null;
    $masterRow = $eff['master_row'] ?? null;
    $map = [];
    if (is_array($userRow)) {
        foreach (['root_folder_id', 'administrasi_folder_id', 'perencanaan_folder_id', 'asesmen_folder_id'] as $col) {
            $val = trim((string)($userRow[$col] ?? ''));
            if ($val !== '') $map[$col] = $val;
        }
    }
    $masterExtra = is_array($masterRow) ? gdrive_decode_extra_folders($masterRow['extra_folders_json'] ?? null) : [];
    $userExtra = is_array($userRow) ? gdrive_decode_extra_folders($userRow['extra_folders_json'] ?? null) : [];
    foreach (array_merge($userExtra, $masterExtra) as $k => $v) {
        if ($v !== '') $map[$k] = $v;
    }
    return $map;
}

function gdrive_folder_accessible(int $userId, string $targetId, array $allowedRoots): bool {
    if ($targetId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $targetId)) return false;
    $allowedSet = [];
    foreach ($allowedRoots as $r) {
        $r = trim((string)$r);
        if ($r !== '') $allowedSet[$r] = true;
    }
    if (!$allowedSet) return false;
    if (isset($allowedSet[$targetId])) return true;

    $curId = $targetId;
    for ($hop = 0; $hop < 4; $hop++) {
        $meta = gdrive_api(
            $userId,
            'GET',
            'https://www.googleapis.com/drive/v3/files/' . rawurlencode($curId) . '?fields=id,parents&supportsAllDrives=true'
        );
        if (!is_array($meta) || (string)($meta['id'] ?? '') !== $curId) return false;
        $parents = (array)($meta['parents'] ?? []);
        if (!$parents) return false;
        foreach ($parents as $parentId) {
            if (isset($allowedSet[(string)$parentId])) return true;
        }
        $curId = (string)$parents[0];
    }
    return false;
}

function gdrive_file_belongs_to_user(int $userId, string $fileId): bool {
    if ($fileId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $fileId)) return false;
    $eff = gdrive_effective_connection($userId);
    if (!$eff['connected']) return false;
    $resolved = gdrive_resolved_folders_map($userId, $eff);
    if (!$resolved) return false;
    return gdrive_folder_accessible($userId, $fileId, array_values($resolved));
}

function gdrive_user_folder_label(int $userId): string {
    global $pdo;
    $name = '';
    try {
        $uCols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
        $uIdCol = in_array('id_user', $uCols, true) ? 'id_user' : (in_array('id', $uCols, true) ? 'id' : '');
        $uNameCol = in_array('nama', $uCols, true) ? 'nama' : (in_array('name', $uCols, true) ? 'name' : 'username');
        if ($uIdCol !== '') {
            $st = $pdo->prepare("SELECT `$uNameCol` AS nama_disp, username FROM users WHERE `$uIdCol` = ? LIMIT 1");
            $st->execute([$userId]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if ($u) {
                $name = trim((string)($u['nama_disp'] ?: $u['username'] ?: ''));
            }
        }
    } catch (Throwable $e) {
    }
    if ($name === '') {
        $name = trim((string)($_SESSION['user_name'] ?? $_SESSION['nama'] ?? $_SESSION['username'] ?? 'Guru'));
    }
    $clean = preg_replace('/[^\p{L}\p{N}\s\.\-_]/u', '', $name) ?: 'Guru';
    $clean = trim(preg_replace('/\s+/', ' ', $clean) ?: 'Guru');
    if (function_exists('mb_substr')) {
        $clean = mb_substr($clean, 0, 50, 'UTF-8');
    } else {
        $clean = substr($clean, 0, 50);
    }
    return $clean . ' (#' . $userId . ')';
}

function gdrive_find_folder_by_aliases(int $userId, array $aliases, string $parentId = ''): ?string {
    $clean = [];
    foreach ($aliases as $a) {
        $t = trim((string)$a);
        if ($t !== '') $clean[] = $t;
    }
    if (!$clean) return null;
    $nameParts = [];
    foreach ($clean as $a) {
        $esc = str_replace(["\\", "'"], ["\\\\", "\\'"], $a);
        $nameParts[] = "name='" . $esc . "'";
    }
    $q = '(' . implode(' or ', $nameParts) . ") and mimeType='application/vnd.google-apps.folder' and trashed=false";
    if ($parentId !== '') {
        $q .= " and '" . str_replace(["\\", "'"], ["\\\\", "\\'"], $parentId) . "' in parents";
    }
    $res = gdrive_api(
        $userId,
        'GET',
        'https://www.googleapis.com/drive/v3/files?q=' . rawurlencode($q) . '&fields=files(id,name)&pageSize=10&supportsAllDrives=true&includeItemsFromAllDrives=true'
    );
    if (!empty($res['files'][0]['id'])) {
        return (string)$res['files'][0]['id'];
    }
    return null;
}

function gdrive_ensure_structure(int $userId, bool $forceRefreshExtra = false): void {
    global $pdo;
    $eff = gdrive_effective_connection($userId);
    if (!$eff['connected']) return;

    $row = $eff['user_row'];
    if (!$row) {
        $pdo->prepare('INSERT INTO google_drive_connections (user_id, uses_master) VALUES (?, 1) ON DUPLICATE KEY UPDATE uses_master = 1')
            ->execute([$userId]);
        $st = $pdo->prepare('SELECT * FROM google_drive_connections WHERE user_id = ? LIMIT 1');
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row) return;

    $schoolRootId = '';
    if ($eff['mode'] === 'master') {
        $masterRow = $eff['master_row'];
        $masterId = (int)$masterRow['user_id'];
        if (empty($row['uses_master']) && $userId !== $masterId) {
            $pdo->prepare('UPDATE google_drive_connections SET uses_master = 1 WHERE user_id = ?')->execute([$userId]);
        }

        /* 1. Pastikan folder induk sekolah ada di Master Drive */
        $schoolRootId = trim((string)($masterRow['school_root_folder_id'] ?? ''));
        if ($schoolRootId === '') {
            $schoolName = defined('GOOGLE_DRIVE_ROOT_FOLDER') ? GOOGLE_DRIVE_ROOT_FOLDER : 'Cloud Guru - SDN Ciburayut 01';
            $foundSchoolId = gdrive_find_folder_by_aliases($userId, [$schoolName]);
            if (!$foundSchoolId) {
                $createdSchool = gdrive_api($userId, 'POST', 'https://www.googleapis.com/drive/v3/files?supportsAllDrives=true', [
                    'name'     => $schoolName,
                    'mimeType' => 'application/vnd.google-apps.folder',
                ]);
                $schoolRootId = (string)$createdSchool['id'];
            } else {
                $schoolRootId = $foundSchoolId;
            }
            $pdo->prepare('UPDATE google_drive_connections SET school_root_folder_id = ? WHERE user_id = ?')
                ->execute([$schoolRootId, $masterId]);
        }

        /* 2. Pastikan tiap guru punya folder pribadi terisolasi di dalam folder induk sekolah */
        $root = trim((string)($row['root_folder_id'] ?? ''));
        if ($root === '' || $root === $schoolRootId) {
            $guruFolderName = gdrive_user_folder_label($userId);
            $foundUserId = gdrive_find_folder_by_aliases($userId, [$guruFolderName], $schoolRootId);
            if (!$foundUserId) {
                $createdUser = gdrive_api($userId, 'POST', 'https://www.googleapis.com/drive/v3/files?supportsAllDrives=true', [
                    'name'     => $guruFolderName,
                    'mimeType' => 'application/vnd.google-apps.folder',
                    'parents'  => [$schoolRootId],
                ]);
                $root = (string)$createdUser['id'];
            } else {
                $root = $foundUserId;
            }
            $pdo->prepare('UPDATE google_drive_connections SET root_folder_id = ?, administrasi_folder_id = NULL, perencanaan_folder_id = NULL, asesmen_folder_id = NULL WHERE user_id = ?')
                ->execute([$root, $userId]);
            $row['administrasi_folder_id'] = null;
            $row['perencanaan_folder_id'] = null;
            $row['asesmen_folder_id'] = null;
        }
    } else {
        $root = trim((string)($row['root_folder_id'] ?? ''));
        if ($root === '') {
            $name = defined('GOOGLE_DRIVE_ROOT_FOLDER') ? GOOGLE_DRIVE_ROOT_FOLDER : 'Cloud Guru - SDN Ciburayut 01';
            $foundId = gdrive_find_folder_by_aliases($userId, [$name]);
            if (!$foundId) {
                $created = gdrive_api($userId, 'POST', 'https://www.googleapis.com/drive/v3/files?supportsAllDrives=true', ['name' => $name, 'mimeType' => 'application/vnd.google-apps.folder']);
                $root = (string)$created['id'];
            } else {
                $root = $foundId;
            }
            $pdo->prepare('UPDATE google_drive_connections SET root_folder_id = ? WHERE user_id = ?')->execute([$root, $userId]);
        }
    }

    foreach (['administrasi_folder_id' => 'Administrasi Guru', 'perencanaan_folder_id' => 'Perencanaan', 'asesmen_folder_id' => 'Asesmen'] as $column => $name) {
        if (!empty($row[$column])) continue;
        $foundId = gdrive_find_folder_by_aliases($userId, [$name], $root);
        if (!$foundId) {
            $folder = gdrive_api($userId, 'POST', 'https://www.googleapis.com/drive/v3/files?supportsAllDrives=true', [
                'name'     => $name,
                'mimeType' => 'application/vnd.google-apps.folder',
                'parents'  => [$root],
            ]);
            $foundId = (string)$folder['id'];
        }
        $pdo->prepare("UPDATE google_drive_connections SET `$column` = ? WHERE user_id = ?")->execute([$foundId, $userId]);
    }

    /* 3. Pastikan folder program & mutu sekolah tersedia (cocokkan folder bersama di Drive lebih dulu sebelum membuat) */
    if (function_exists('cg_storage_folders_catalog')) {
        $isMasterMode = ($eff['mode'] === 'master');
        $targetOwnerId = $isMasterMode ? (int)$eff['master_row']['user_id'] : $userId;
        $targetRow = $isMasterMode ? $eff['master_row'] : $row;
        $extraMap = $forceRefreshExtra ? [] : gdrive_decode_extra_folders($targetRow['extra_folders_json'] ?? null);
        $extraChanged = false;
        $schoolCreateParent = ($isMasterMode && $schoolRootId !== '') ? $schoolRootId : $root;

        foreach (cg_storage_folders_catalog() as $fKey => $meta) {
            if (($meta['scope'] ?? 'personal') !== 'school') continue;
            if (!empty($extraMap[$fKey])) continue;
            $aliases = !empty($meta['aliases']) ? (array)$meta['aliases'] : [(string)$meta['drive_name']];
            // Cek dalam folder induk sekolah, lalu di seluruh Drive (termasuk folder yang dibagikan / Shared with me)
            $foundExtra = ($schoolCreateParent !== '') ? gdrive_find_folder_by_aliases($userId, $aliases, $schoolCreateParent) : null;
            if (!$foundExtra) {
                $foundExtra = gdrive_find_folder_by_aliases($userId, $aliases, '');
            }
            if (!$foundExtra && $schoolCreateParent !== '') {
                $createdExtra = gdrive_api($userId, 'POST', 'https://www.googleapis.com/drive/v3/files?supportsAllDrives=true', [
                    'name'     => (string)($meta['drive_name'] ?: $meta['label']),
                    'mimeType' => 'application/vnd.google-apps.folder',
                    'parents'  => [$schoolCreateParent],
                ]);
                $foundExtra = (string)($createdExtra['id'] ?? '');
            }
            if (!empty($foundExtra) && is_string($foundExtra)) {
                $extraMap[$fKey] = $foundExtra;
                $extraChanged = true;
            }
        }

        if ($extraChanged || $forceRefreshExtra) {
            $jsonVal = json_encode($extraMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($jsonVal !== false) {
                $pdo->prepare('UPDATE google_drive_connections SET extra_folders_json = ? WHERE user_id = ?')
                    ->execute([$jsonVal, $targetOwnerId]);
            }
        }
    }
}
