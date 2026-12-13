<?php
declare(strict_types=1);

/**
 * Helper sinkronisasi akun & role tunggal antara /absensi_sd (SICIBU)
 * dan database internal Cloud Guru.
 */

if (!function_exists('cg_table_exists')) {
    function cg_table_exists(PDO $pdo, string $table): bool
    {
        try {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $st->execute([$table]);
            return (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('cg_table_columns')) {
    function cg_table_columns(PDO $pdo, string $table): array
    {
        $cols = [];
        try {
            $st = $pdo->query("SHOW COLUMNS FROM `$table`");
            foreach ($st ?: [] as $r) {
                $cols[(string)$r['Field']] = true;
            }
        } catch (Throwable $e) {
        }
        return $cols;
    }
}

if (!function_exists('cg_portal_role')) {
    function cg_portal_role(string $role): string
    {
        $norm = strtolower(trim($role));
        if (in_array($norm, ['admin', 'administrator', 'administrator sistem'], true)) {
            return 'Admin';
        }
        if (in_array($norm, ['operator', 'operator sekolah'], true)) {
            return 'Operator';
        }
        if (in_array($norm, ['siswa', 'student', 'murid', 'peserta didik'], true)) {
            return 'Siswa';
        }
        return 'Guru';
    }
}

if (!function_exists('cg_ensure_portal_users')) {
    function cg_ensure_portal_users(PDO $pdo): array
    {
        if (!cg_table_exists($pdo, 'users')) {
            $pdo->exec("
                CREATE TABLE users (
                    id_user INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    username VARCHAR(100) NOT NULL UNIQUE,
                    password VARCHAR(255) NOT NULL,
                    nama VARCHAR(150) NOT NULL,
                    role VARCHAR(30) NOT NULL DEFAULT 'Guru',
                    id_guru INT NULL,
                    id_siswa INT NULL,
                    status VARCHAR(30) NOT NULL DEFAULT 'Aktif',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_users_guru (id_guru)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }
        return cg_table_columns($pdo, 'users');
    }
}

if (!function_exists('cg_sync_portal_user')) {
    function cg_sync_portal_user(PDO $pdo, array $absUser): array
    {
        $cols = cg_ensure_portal_users($pdo);

        $username = (string)($absUser['username'] ?? $absUser['user'] ?? '');
        $name = (string)($absUser['nama'] ?? $absUser['nama_user'] ?? $absUser['name'] ?? $username);
        $role = cg_portal_role((string)($absUser['role'] ?? $absUser['level'] ?? 'Guru'));
        $status = (string)($absUser['status'] ?? 'Aktif');
        $passwordHash = (string)($absUser['password'] ?? '');
        $idGuru = isset($absUser['id_guru']) && $absUser['id_guru'] !== null && $absUser['id_guru'] !== ''
            ? (int)$absUser['id_guru'] : null;
        $idSiswa = isset($absUser['id_siswa']) && $absUser['id_siswa'] !== null && $absUser['id_siswa'] !== ''
            ? (int)$absUser['id_siswa'] : null;

        $st = $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $st->execute([$username]);
        $local = $st->fetch(PDO::FETCH_ASSOC);

        if ($local) {
            $sets = [];
            $params = [];

            if (isset($cols['password']) && $passwordHash !== '') {
                $sets[] = 'password = ?';
                $params[] = $passwordHash;
            }
            if (isset($cols['nama'])) {
                $sets[] = 'nama = ?';
                $params[] = $name;
            } elseif (isset($cols['name'])) {
                $sets[] = 'name = ?';
                $params[] = $name;
            }
            if (isset($cols['role'])) {
                $sets[] = 'role = ?';
                $params[] = $role;
            }
            if (isset($cols['status'])) {
                $sets[] = 'status = ?';
                $params[] = $status;
            }
            if (isset($cols['id_guru'])) {
                $sets[] = 'id_guru = ?';
                $params[] = $idGuru;
            }
            if (isset($cols['id_siswa'])) {
                $sets[] = 'id_siswa = ?';
                $params[] = $idSiswa;
            }

            $idCol = isset($cols['id_user']) ? 'id_user' : (isset($cols['id']) ? 'id' : null);
            if ($sets && $idCol) {
                $params[] = (int)$local[$idCol];
                $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . " WHERE `$idCol` = ? LIMIT 1")
                    ->execute($params);
            }
            $localId = $idCol ? (int)$local[$idCol] : 0;
        } else {
            $fields = [];
            $marks = [];
            $params = [];

            if (isset($cols['username'])) { $fields[] = 'username'; $marks[] = '?'; $params[] = $username; }
            if (isset($cols['password'])) { $fields[] = 'password'; $marks[] = '?'; $params[] = $passwordHash; }
            if (isset($cols['nama'])) { $fields[] = 'nama'; $marks[] = '?'; $params[] = $name; }
            elseif (isset($cols['name'])) { $fields[] = 'name'; $marks[] = '?'; $params[] = $name; }
            if (isset($cols['role'])) { $fields[] = 'role'; $marks[] = '?'; $params[] = $role; }
            if (isset($cols['status'])) { $fields[] = 'status'; $marks[] = '?'; $params[] = $status; }
            if (isset($cols['id_guru'])) { $fields[] = 'id_guru'; $marks[] = '?'; $params[] = $idGuru; }
            if (isset($cols['id_siswa'])) { $fields[] = 'id_siswa'; $marks[] = '?'; $params[] = $idSiswa; }

            if (!$fields) {
                throw new RuntimeException('Struktur tabel users Cloud Guru tidak dapat digunakan.');
            }

            $pdo->prepare(
                'INSERT INTO users (`' . implode('`,`', $fields) . '`) VALUES (' . implode(',', $marks) . ')'
            )->execute($params);

            $localId = (int)$pdo->lastInsertId();
        }

        return [
            'id'       => $localId,
            'name'     => $name,
            'role'     => $role,
            'id_guru'  => $idGuru,
            'id_siswa' => $idSiswa,
        ];
    }
}

if (!function_exists('cg_sync_teacher_profile')) {
    function cg_sync_teacher_profile(PDO $pdo, int $portalUserId, ?int $idGuru, string $name, $koneksiArg = null): void
    {
        if (!$idGuru || !cg_table_exists($pdo, 'teachers')) {
            return;
        }

        $cols = cg_table_columns($pdo, 'teachers');
        if (!isset($cols['user_id'])) {
            return;
        }

        global $koneksi;
        $dbAbs = ($koneksiArg instanceof mysqli) ? $koneksiArg : ($koneksi ?? null);
        if (!($dbAbs instanceof mysqli)) {
            return;
        }

        $guru = null;
        $st = mysqli_prepare($dbAbs, 'SELECT * FROM guru WHERE id_guru = ? LIMIT 1');
        if ($st) {
            mysqli_stmt_bind_param($st, 'i', $idGuru);
            mysqli_stmt_execute($st);
            $rs = mysqli_stmt_get_result($st);
            $guru = $rs ? mysqli_fetch_assoc($rs) : null;
            mysqli_stmt_close($st);
        }
        if (!$guru) {
            return;
        }

        $existing = null;
        $st = $pdo->prepare('SELECT * FROM teachers WHERE user_id = ? LIMIT 1');
        $st->execute([$portalUserId]);
        $existing = $st->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            if (isset($cols['nip']) && !empty($guru['nip'])) {
                $st = $pdo->prepare('SELECT * FROM teachers WHERE nip = ? LIMIT 1');
                $st->execute([(string)$guru['nip']]);
                $existing = $st->fetch(PDO::FETCH_ASSOC);
            }
            if (!$existing) {
                $st = $pdo->prepare('SELECT * FROM teachers WHERE name = ? LIMIT 1');
                $st->execute([$name]);
                $existing = $st->fetch(PDO::FETCH_ASSOC);
            }
        }

        $data = [];
        if (isset($cols['user_id'])) $data['user_id'] = $portalUserId;
        if (isset($cols['name'])) $data['name'] = (string)($guru['nama'] ?? $name);
        if (isset($cols['nip'])) $data['nip'] = (string)($guru['nip'] ?? '');
        if (isset($cols['nuptk'])) $data['nuptk'] = (string)($guru['nuptk'] ?? '');
        if (isset($cols['position'])) $data['position'] = (string)($guru['jabatan'] ?? 'Guru');
        if (isset($cols['subject'])) $data['subject'] = (string)($guru['mapel'] ?? $guru['mata_pelajaran'] ?? '');
        if (isset($cols['email']) && isset($guru['email'])) $data['email'] = (string)$guru['email'];
        if (isset($cols['phone'])) {
            $phone = $guru['hp'] ?? $guru['telepon'] ?? $guru['no_hp'] ?? '';
            $data['phone'] = (string)$phone;
        }

        if ($existing && isset($existing['id'])) {
            $sets = [];
            $params = [];
            foreach ($data as $k => $v) {
                $sets[] = "`$k`=?";
                $params[] = $v;
            }
            if ($sets) {
                $params[] = (int)$existing['id'];
                $pdo->prepare('UPDATE teachers SET ' . implode(',', $sets) . ' WHERE id=? LIMIT 1')->execute($params);
            }
        } elseif ($data) {
            $fields = array_keys($data);
            $pdo->prepare(
                'INSERT INTO teachers (`' . implode('`,`', $fields) . '`) VALUES (' . implode(',', array_fill(0, count($fields), '?')) . ')'
            )->execute(array_values($data));
        }
    }
}

if (!function_exists('cg_ensure_personal_folders')) {
    function cg_ensure_personal_folders(PDO $pdo, int $portalUserId): void
    {
        if ($portalUserId < 1 || !cg_table_exists($pdo, 'storage_folders')) {
            return;
        }

        $cols = cg_table_columns($pdo, 'storage_folders');
        if (!isset($cols['user_id']) || !isset($cols['folder_name'])) {
            return;
        }

        $required = ['Administrasi Guru', 'Perencanaan', 'Asesmen'];
        foreach ($required as $i => $folderName) {
            $st = $pdo->prepare('SELECT id FROM storage_folders WHERE user_id=? AND folder_name=? LIMIT 1');
            $st->execute([$portalUserId, $folderName]);
            if (!$st->fetchColumn()) {
                $fields = ['user_id', 'folder_name'];
                $values = [$portalUserId, $folderName];
                if (isset($cols['parent_id'])) { $fields[] = 'parent_id'; $values[] = null; }
                if (isset($cols['sort_order'])) { $fields[] = 'sort_order'; $values[] = $i + 1; }
                $pdo->prepare(
                    'INSERT INTO storage_folders (`' . implode('`,`', $fields) . '`) VALUES (' . implode(',', array_fill(0, count($fields), '?')) . ')'
                )->execute($values);
            }
        }
    }
}

if (!function_exists('cg_connect_absensi_db')) {
    /**
     * Hubungkan ke database /absensi_sd (SICIBU) secara aman bila tersedia,
     * tanpa mematikan skrip jika file lokal belum dikonfigurasi.
     */
    function cg_connect_absensi_db()
    {
        global $koneksi;
        if (isset($koneksi) && $koneksi instanceof mysqli) {
            return $koneksi;
        }

        $absDbFile = dirname(__DIR__) . '/absensi_sd/config/database.php';
        if (!is_file($absDbFile)) {
            return null;
        }

        $absLocal = dirname(__DIR__) . '/absensi_sd/config/database.local.php';
        $hasEnv = (getenv('ABSENSI_DB_NAME') && getenv('ABSENSI_DB_USER')) || (getenv('DB_NAME') && getenv('DB_USER'));
        $rawSnippet = @file_get_contents($absDbFile);
        $isWrapperOnly = is_string($rawSnippet) && strpos($rawSnippet, 'fallback wrapper untuk modul Cloud Guru') !== false;

        if ($isWrapperOnly && !$hasEnv && !is_file($absLocal)) {
            return null;
        }

        try {
            require_once $absDbFile;
            if (isset($koneksi) && $koneksi instanceof mysqli) {
                return $koneksi;
            }
        } catch (Throwable $e) {
            error_log('cg_connect_absensi_db: ' . $e->getMessage());
        }

        if (defined('ABSENSI_DB_HOST') && defined('ABSENSI_DB_NAME') && defined('ABSENSI_DB_USER')) {
            try {
                $conn = @new mysqli(
                    (string)ABSENSI_DB_HOST,
                    (string)ABSENSI_DB_USER,
                    defined('ABSENSI_DB_PASS') ? (string)ABSENSI_DB_PASS : '',
                    (string)ABSENSI_DB_NAME
                );
                if (!$conn->connect_errno) {
                    $conn->set_charset('utf8mb4');
                    $koneksi = $conn;
                    return $koneksi;
                }
            } catch (Throwable $e) {
                error_log('cg_connect_absensi_db const fallback: ' . $e->getMessage());
            }
        }

        return null;
    }
}

if (!function_exists('cg_resolve_teacher_photo')) {
    /**
     * Resolve relative or basename guru photo across Cloud Guru (/uploads/guru)
     * and SICIBU (/absensi_sd/assets/images/guru or /absensi_sd/uploads).
     */
    function cg_resolve_teacher_photo(?string $rawPhoto): string
    {
        $photo = trim((string)$rawPhoto);
        if ($photo === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $photo)) {
            return $photo;
        }
        $root = dirname(__DIR__);
        if (strpos($photo, '/') === 0 && strpos($photo, '//') !== 0) {
            $relDisk = $root . str_replace('/', DIRECTORY_SEPARATOR, $photo);
            if (is_file($relDisk)) {
                return $photo;
            }
        }

        $name = basename($photo);
        if ($name === '' || $name === '.' || $name === '..') {
            return '';
        }
        $candidates = [
            '/uploads/guru/' . rawurlencode($name) => $root . '/uploads/guru/' . $name,
            '/absensi_sd/assets/images/guru/' . rawurlencode($name) => $root . '/absensi_sd/assets/images/guru/' . $name,
            '/absensi_sd/uploads/guru/' . rawurlencode($name) => $root . '/absensi_sd/uploads/guru/' . $name,
            '/absensi_sd/uploads/' . rawurlencode($name) => $root . '/absensi_sd/uploads/' . $name,
        ];
        foreach ($candidates as $url => $diskPath) {
            if (is_file($diskPath)) {
                return $url;
            }
        }
        if (strpos($photo, 'assets/images/guru/') === 0) {
            return '/absensi_sd/' . ltrim($photo, '/');
        }
        if (strpos($photo, 'uploads/guru/') === 0) {
            return '/' . ltrim($photo, '/');
        }
        return '';
    }
}

if (!function_exists('cg_hydrate_session_from_absensi')) {
    /**
     * Jika pengguna masuk lebih dulu lewat /absensi_sd/login.php (SICIBU) lalu
     * membuka Cloud Guru, sinkronkan session user_id ke tabel users Cloud Guru
     * agar folder Drive, RPP, dan data guru tetap cocok 1:1.
     */
    function cg_hydrate_session_from_absensi(): bool
    {
        if (!empty($_SESSION['cg_portal_synced']) && !empty($_SESSION['cg_portal_user_id'])) {
            return true;
        }

        $username = trim((string)($_SESSION['username'] ?? ''));
        if ($username === '') {
            return false;
        }

        try {
            global $pdo, $koneksi;
            if (!isset($pdo) || !($pdo instanceof PDO)) {
                $dbPath = dirname(__DIR__) . '/config/database.php';
                if (is_file($dbPath)) {
                    require_once $dbPath;
                }
            }
            if (!isset($pdo) || !($pdo instanceof PDO)) {
                return false;
            }

            if (empty($_SESSION['absensi_user_id']) && !empty($_SESSION['user_id'])) {
                $_SESSION['absensi_user_id'] = (int)$_SESSION['user_id'];
            }

            $cols = cg_ensure_portal_users($pdo);
            $idCol = isset($cols['id_user']) ? 'id_user' : (isset($cols['id']) ? 'id' : null);
            $st = $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
            $st->execute([$username]);
            $local = $st->fetch(PDO::FETCH_ASSOC);

            if ($local && $idCol) {
                $resolvedRole = cg_portal_role((string)($_SESSION['role'] ?? $local['role'] ?? 'Guru'));
                $localId = (int)$local[$idCol];
                $name = (string)($local['nama'] ?? $local['name'] ?? $_SESSION['nama_user'] ?? $_SESSION['user_name'] ?? $username);

                $_SESSION['role'] = $resolvedRole;
                $_SESSION['cg_portal_user_id'] = $localId;
                $_SESSION['user_id'] = $localId;
                $_SESSION['user_name'] = $name;
                $_SESSION['nama_user'] = $name;
                $_SESSION['cg_portal_synced'] = true;
                if (empty($_SESSION['school_id'])) {
                    $_SESSION['school_id'] = 1;
                }
                if ($resolvedRole !== 'Siswa') {
                    cg_ensure_personal_folders($pdo, $localId);
                }
                return true;
            }

            // Belum ada di Cloud Guru: cek database Absensi bila tersedia
            $koneksi = cg_connect_absensi_db();

            if ($koneksi instanceof mysqli) {
                $absCols = [];
                $rsCols = @mysqli_query($koneksi, 'SHOW COLUMNS FROM users');
                if ($rsCols) {
                    while ($c = mysqli_fetch_assoc($rsCols)) {
                        $absCols[(string)$c['Field']] = true;
                    }
                }
                $uCol = isset($absCols['username']) ? 'username' : (isset($absCols['user']) ? 'user' : '');
                if ($uCol !== '') {
                    $stAbs = mysqli_prepare($koneksi, "SELECT * FROM users WHERE `$uCol` = ? LIMIT 1");
                    if ($stAbs) {
                        mysqli_stmt_bind_param($stAbs, 's', $username);
                        mysqli_stmt_execute($stAbs);
                        $resAbs = mysqli_stmt_get_result($stAbs);
                        $absUser = $resAbs ? mysqli_fetch_assoc($resAbs) : null;
                        mysqli_stmt_close($stAbs);

                        if ($absUser) {
                            $resolvedRole = cg_portal_role((string)($absUser['role'] ?? 'Guru'));
                            if ($resolvedRole === 'Siswa') {
                                $_SESSION['role'] = 'Siswa';
                                return true;
                            }
                            $portal = cg_sync_portal_user($pdo, $absUser);
                            cg_sync_teacher_profile($pdo, (int)$portal['id'], $portal['id_guru'], (string)$portal['name'], $koneksi);
                            cg_ensure_personal_folders($pdo, (int)$portal['id']);

                            $_SESSION['absensi_user_id'] = (int)($absUser['id_user'] ?? $absUser['id'] ?? $_SESSION['absensi_user_id'] ?? 0);
                            $_SESSION['school_id'] = isset($absUser['school_id']) ? max(1, (int)$absUser['school_id']) : max(1, (int)($_SESSION['school_id'] ?? 1));
                            $_SESSION['cg_portal_user_id'] = (int)$portal['id'];
                            $_SESSION['user_id'] = (int)$portal['id'];
                            $_SESSION['user_name'] = (string)$portal['name'];
                            $_SESSION['nama_user'] = (string)$portal['name'];
                            $_SESSION['role'] = (string)$portal['role'];
                            $_SESSION['id_guru'] = $portal['id_guru'];
                            $_SESSION['id_siswa'] = $portal['id_siswa'];
                            $_SESSION['cg_portal_synced'] = true;
                            return true;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Cloud Guru SSO hydration: ' . $e->getMessage());
        }

        return false;
    }
}
