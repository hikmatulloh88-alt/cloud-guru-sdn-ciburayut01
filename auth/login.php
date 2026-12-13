<?php
declare(strict_types=1);

/*
 * Cloud Guru - Single Account Login
 * Sumber akun utama: /absensi_sd (database absensi).
 * Setelah autentikasi berhasil, akun disinkronkan ke database Cloud Guru
 * agar modul portal tetap memakai user_id lokalnya sendiri.
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php'; // $pdo = DB Cloud Guru
require_once __DIR__ . '/../absensi_sd/config/database.php'; // $koneksi = DB Absensi
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/portal_sync.php';

function login_safe_next(): string
{
    $next = isset($_GET['next']) && is_string($_GET['next']) ? $_GET['next'] : '';
    if (
        $next === '' ||
        $next[0] !== '/' ||
        substr($next, 0, 2) === '//' ||
        strpos($next, "\\") !== false ||
        preg_match('/[\r\n\x00]/', $next)
    ) {
        return '/dashboard/index.php';
    }
    return $next;
}

if (!empty($_SESSION['user_id']) || !empty($_SESSION['username'])) {
    if (!empty($_SESSION['username']) && empty($_SESSION['cg_portal_synced'])) {
        cg_hydrate_session_from_absensi();
    }
    $currRole = strtolower(trim((string)($_SESSION['role'] ?? '')));
    if (in_array($currRole, ['siswa', 'student', 'murid', 'peserta didik'], true)) {
        header('Location: /absensi_sd/modules/portal_siswa/', true, 302);
        exit;
    }
    if (!empty($_SESSION['cg_portal_user_id']) || !empty($_SESSION['user_id'])) {
        header('Location: ' . login_safe_next(), true, 302);
        exit;
    }
}

$loginCsrf = cloudguru_csrf_token();

function e($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        cloudguru_csrf_require_valid();
    } catch (RuntimeException $e) {
        $error = 'Sesi login kedaluwarsa. Muat ulang halaman lalu coba kembali.';
        $loginCsrf = cloudguru_csrf_token();
    }

    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($error !== '') {
        // CSRF rejection already set a safe, user-facing error.
    } elseif ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        try {
            // 1) Akun utama selalu diperiksa di database Absensi.
            $columns = [];
            $res = mysqli_query($koneksi, "SHOW COLUMNS FROM users");
            if ($res) while ($c = mysqli_fetch_assoc($res)) $columns[$c['Field']] = true;

            $userCol = ($columns['username'] ?? false) ? 'username' : (($columns['user'] ?? false) ? 'user' : null);
            $passCol = ($columns['password'] ?? false) ? 'password' : (($columns['pass'] ?? false) ? 'pass' : null);

            if (!$userCol || !$passCol) {
                throw new RuntimeException('Struktur akun Absensi tidak sesuai.');
            }

            $st = mysqli_prepare($koneksi, "SELECT * FROM users WHERE `$userCol`=? LIMIT 1");
            mysqli_stmt_bind_param($st, 's', $username);
            mysqli_stmt_execute($st);
            $rs = mysqli_stmt_get_result($st);
            $absUser = $rs ? mysqli_fetch_assoc($rs) : null;
            mysqli_stmt_close($st);

            if (!$absUser) {
                $error = 'Akun belum terdaftar di Aplikasi Absensi. Buat akun guru dari menu Akun Guru terlebih dahulu.';
            } else {
                $status = strtolower(trim((string)($absUser['status'] ?? 'aktif')));
                $active = in_array($status, ['', 'aktif', 'active', '1', 'ya'], true);

                $stored = (string)($absUser[$passCol] ?? '');
                $ok = $stored !== '' && password_verify($password, $stored);

                if (!$ok && $stored !== '' && hash_equals($stored, $password)) {
                    $ok = true;
                    $newHash = password_hash($password, PASSWORD_DEFAULT);
                    $idCol = ($columns['id_user'] ?? false) ? 'id_user' : 'id';
                    $up = mysqli_prepare($koneksi, "UPDATE users SET `$passCol`=? WHERE `$idCol`=? LIMIT 1");
                    if ($up) {
                        $uid=(int)$absUser[$idCol];
                        mysqli_stmt_bind_param($up,'si',$newHash,$uid);
                        mysqli_stmt_execute($up);
                        mysqli_stmt_close($up);
                        $absUser[$passCol]=$newHash;
                    }
                }

                if (!$active) {
                    $error = 'Akun sedang tidak aktif.';
                } elseif (!$ok) {
                    $error = 'Username atau password salah.';
                } else {
                    $resolvedRole = cg_portal_role((string)($absUser['role'] ?? 'Guru'));
                    if ($resolvedRole === 'Siswa') {
                        $error = 'Akun Siswa tidak memiliki akses ke Cloud Guru. Silakan masuk melalui Aplikasi Absensi (Portal Siswa).';
                    } else {
                        $portal = cg_sync_portal_user($pdo, $absUser);
                        cg_sync_teacher_profile($pdo, (int)$portal['id'], $portal['id_guru'], (string)$portal['name'], $koneksi);
                        cg_ensure_personal_folders($pdo, (int)$portal['id']);

                        session_regenerate_id(true);
                        $_SESSION['user_id'] = (int)$portal['id'];
                        $_SESSION['cg_portal_user_id'] = (int)$portal['id'];
                        $_SESSION['cg_portal_synced'] = true;
                        $_SESSION['user_name'] = (string)$portal['name'];
                        $_SESSION['nama_user'] = (string)$portal['name'];
                        $_SESSION['username'] = $username;
                        $_SESSION['role'] = (string)$portal['role'];
                        $_SESSION['id_guru'] = $portal['id_guru'];
                        $_SESSION['id_siswa'] = $portal['id_siswa'];
                        $_SESSION['school_id'] = isset($absUser['school_id']) ? max(1, (int)$absUser['school_id']) : 1;
                        $_SESSION['absensi_user_id'] = isset($absUser['id_user']) ? (int)$absUser['id_user'] : null;
                        $_SESSION['login_user'] = true;

                        header('Location: ' . login_safe_next(), true, 303);
                        exit;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Cloud Guru single-account login: '.$e->getMessage());
            $error = 'Login tidak dapat diproses. Pastikan akun guru sudah dibuat di Aplikasi Absensi.';
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Masuk — Cloud Guru SDN Ciburayut 01</title>
<link rel="icon" type="image/png" href="/assets/images/logo-cloud-guru-icon.png?v=1">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/auth/login.css?v=3">
</head>
<body class="login-page">
<main class="login-stage">
  <section class="login-aside" aria-label="Informasi portal sekolah">
    <div class="login-brand">
      <img src="/assets/images/logo-sekolah-ciburayut.svg" alt="Logo SDN Ciburayut 01">
      <div>
        <span>SDN CIBURAYUT 01</span>
        <small>KABUPATEN BOGOR</small>
      </div>
    </div>
    <div class="login-aside-copy">
      <span class="login-kicker">PORTAL SEKOLAH DIGITAL</span>
      <h2>Ruang kerja sekolah, dalam satu akun.</h2>
      <p>Kelola administrasi pembelajaran, arsip Google Drive, dan layanan digital pendidikan dengan akun yang sama seperti Aplikasi Absensi.</p>
      <div class="login-visual" aria-hidden="true">
        <span class="login-visual-orbit"></span>
        <span class="login-visual-card login-visual-card-main">
          <img class="login-visual-logo" src="/assets/images/logo-cloud-guru.png?v=1" alt="">
          <span class="login-visual-meta"><small>Terintegrasi Absensi &amp; Drive</small></span>
        </span>
        <span class="login-visual-card login-visual-card-small">✓ Single Sign-On</span>
      </div>
    </div>
    <div class="login-aside-foot">Akses khusus pendidik &amp; tenaga kependidikan</div>
  </section>

  <section class="login-panel">
    <div class="login-top-nav">
      <a class="login-back-portal" href="/?page=home">← Kembali ke Portal Sekolah</a>
    </div>
    <div class="login-card">
      <div class="login-heading">
        <div class="login-cg-mark">
          <img src="/assets/images/logo-cloud-guru.png?v=1" alt="Cloud Guru">
        </div>
        <span class="login-mobile-brand">SDN Ciburayut 01 · Portal Guru</span>
        <h1>Selamat Datang Kembali</h1>
        <p>Masukkan username dan password yang sama dengan Aplikasi Absensi.</p>
      </div>
      <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
      <form id="loginForm" method="post" autocomplete="on">
        <input type="hidden" name="csrf_token" value="<?= e($loginCsrf) ?>">
        <label for="username">Username</label>
        <input id="username" name="username" placeholder="Masukkan username Anda" autocomplete="username" required autofocus>

        <label for="password">Password</label>
        <div class="password-wrap">
          <input id="password" type="password" name="password" placeholder="Masukkan password Anda" autocomplete="current-password" required>
          <button type="button" class="toggle-pass" id="togglePass" aria-label="Tampilkan password" title="Tampilkan / Sembunyikan Password">
            <svg id="eyeOpen" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
            <svg id="eyeClosed" style="display:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" y1="2" x2="22" y2="22"/></svg>
          </button>
        </div>

        <button id="loginSubmit" class="btn primary full" type="submit">Masuk ke Cloud Guru</button>
      </form>
      <p style="margin-top:14px;text-align:center;font-size:12.5px">
        Siswa atau ingin langsung ke Absensi &amp; e-Rapor? <a href="/absensi_sd/login.php" style="color:#1d4ed8;font-weight:700;text-decoration:none">Masuk via SICIBU →</a>
      </p>
    </div>
    <p class="login-caption">Koneksi terenkripsi · Portal Administrasi Guru SDN Ciburayut 01</p>
  </section>
</main>
<script>
(function(){
  var pass = document.getElementById('password');
  var toggle = document.getElementById('togglePass');
  var eyeOpen = document.getElementById('eyeOpen');
  var eyeClosed = document.getElementById('eyeClosed');
  if (pass && toggle){
    toggle.addEventListener('click', function(){
      var show = pass.type === 'password';
      pass.type = show ? 'text' : 'password';
      eyeOpen.style.display = show ? 'none' : 'block';
      eyeClosed.style.display = show ? 'block' : 'none';
      toggle.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
    });
  }
  var form = document.getElementById('loginForm');
  var btn = document.getElementById('loginSubmit');
  if (form && btn){
    form.addEventListener('submit', function(){
      btn.disabled = true;
      btn.textContent = 'Memverifikasi akun...';
    });
  }
})();
</script>
</body>
</html>
