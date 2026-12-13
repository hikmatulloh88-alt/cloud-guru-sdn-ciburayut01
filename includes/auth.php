<?php
declare(strict_types=1);

/**
 * Cloud Guru session guard, student restriction, and SICIBU SSO hydration.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/portal_sync.php';

if (!function_exists('cg_is_student_session')) {
    function cg_is_student_session(): bool
    {
        $role = strtolower(trim((string)($_SESSION['role'] ?? '')));
        return in_array($role, ['siswa', 'student', 'murid', 'peserta didik'], true);
    }
}

if (!function_exists('cg_current_user_id')) {
    function cg_current_user_id(): int
    {
        if (!empty($_SESSION['cg_portal_user_id']) && is_numeric($_SESSION['cg_portal_user_id'])) {
            return (int)$_SESSION['cg_portal_user_id'];
        }
        foreach (['user_id', 'id_user', 'guru_id', 'id_guru', 'id'] as $key) {
            if (isset($_SESSION[$key]) && is_numeric($_SESSION[$key]) && (int)$_SESSION[$key] > 0) {
                return (int)$_SESSION[$key];
            }
        }
        foreach (['user', 'guru', 'pengguna'] as $key) {
            if (isset($_SESSION[$key]) && is_array($_SESSION[$key])) {
                foreach (['id', 'user_id', 'id_user', 'guru_id'] as $sub) {
                    if (isset($_SESSION[$key][$sub]) && is_numeric($_SESSION[$key][$sub]) && (int)$_SESSION[$key][$sub] > 0) {
                        return (int)$_SESSION[$key][$sub];
                    }
                }
            }
        }
        return 0;
    }
}

if (!function_exists('cg_is_admin')) {
    function cg_is_admin(): bool
    {
        $role = strtolower(trim((string)($_SESSION['role'] ?? '')));
        return in_array($role, ['admin', 'administrator'], true);
    }
}

if (!function_exists('cg_has_login_session')) {
    function cg_has_login_session(): bool
    {
        if (!empty($_SESSION['username']) && empty($_SESSION['cg_portal_synced'])) {
            cg_hydrate_session_from_absensi();
        }
        return cg_current_user_id() > 0 ||
            !empty($_SESSION['guru_id']) ||
            !empty($_SESSION['user']) ||
            !empty($_SESSION['username']) ||
            !empty($_SESSION['logged_in']) ||
            !empty($_SESSION['login_user']) ||
            !empty($_SESSION['cloud_guru_user']);
    }
}

if (!function_exists('wajib_login')) {
    function wajib_login(): void
    {
        if (cg_has_login_session()) {
            if (cg_is_student_session()) {
                header('Location: /absensi_sd/modules/portal_siswa/', true, 302);
                exit;
            }
            return;
        }

        // Preserve only a local path for returning after login; reject external/unsafe URLs.
        $next = (string)($_SERVER['REQUEST_URI'] ?? '/dashboard/index.php');
        if (
            $next === '' ||
            $next[0] !== '/' ||
            substr($next, 0, 2) === '//' ||
            strpos($next, '\\') !== false ||
            preg_match('/[\r\n\x00]/', $next)
        ) {
            $next = '/dashboard/index.php';
        }

        header('Location: /auth/login.php?next=' . rawurlencode($next), true, 302);
        exit;
    }
}

if (!function_exists('wajib_login_json')) {
    function wajib_login_json(): void
    {
        if (!cg_has_login_session()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Sesi login tidak ditemukan. Silakan login ulang ke Cloud Guru.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (cg_is_student_session()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Akses ditolak. Layanan Cloud Guru hanya untuk Guru dan Tenaga Kependidikan.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}
