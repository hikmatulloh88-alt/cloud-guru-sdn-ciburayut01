<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
wajib_login();
require_once dirname(__DIR__) . '/config/database.php';

function guru_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function guru_photo_url(?string $rawFoto): string
{
    $name = basename(trim((string)$rawFoto));
    if ($name === '' || $name === '.' || $name === '..') {
        return '';
    }
    $root = dirname(__DIR__);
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
    return '';
}

$portalUserId = cg_current_user_id();
$role = (string)($_SESSION['role'] ?? 'Guru');
$isAdmin = cg_is_admin();
$sessionName = trim((string)($_SESSION['user_name'] ?? $_SESSION['nama_user'] ?? $_SESSION['nama'] ?? $_SESSION['username'] ?? 'Pengguna'));
$username = trim((string)($_SESSION['username'] ?? ''));
$sessionIdGuru = isset($_SESSION['id_guru']) && is_numeric($_SESSION['id_guru']) ? (int)$_SESSION['id_guru'] : 0;
$schoolId = isset($_SESSION['school_id']) ? max(1, (int)$_SESSION['school_id']) : 1;

$absDb = cg_connect_absensi_db();
$absConnected = ($absDb instanceof mysqli);
$absTeachers = [];
$myAbsRow = null;

if ($absConnected) {
    try {
        // Jika id_guru belum ada di session, coba cek tabel users di Absensi berdasar username
        if ($sessionIdGuru < 1 && $username !== '') {
            $uCols = [];
            $ru = @mysqli_query($absDb, 'SHOW COLUMNS FROM users');
            if ($ru) {
                while ($c = mysqli_fetch_assoc($ru)) {
                    $uCols[(string)$c['Field']] = true;
                }
            }
            $uCol = isset($uCols['username']) ? 'username' : (isset($uCols['user']) ? 'user' : '');
            if ($uCol !== '' && isset($uCols['id_guru'])) {
                $stU = mysqli_prepare($absDb, "SELECT id_guru FROM users WHERE `$uCol` = ? LIMIT 1");
                if ($stU) {
                    mysqli_stmt_bind_param($stU, 's', $username);
                    mysqli_stmt_execute($stU);
                    $rsU = mysqli_stmt_get_result($stU);
                    if ($rsU && ($rowU = mysqli_fetch_assoc($rsU)) && !empty($rowU['id_guru'])) {
                        $sessionIdGuru = (int)$rowU['id_guru'];
                        $_SESSION['id_guru'] = $sessionIdGuru;
                    }
                    mysqli_stmt_close($stU);
                }
            }
        }

        $gCols = [];
        $rg = @mysqli_query($absDb, 'SHOW COLUMNS FROM guru');
        if ($rg) {
            while ($c = mysqli_fetch_assoc($rg)) {
                $gCols[(string)$c['Field']] = true;
            }
        }
        if ($gCols) {
            $orderCol = isset($gCols['nama']) ? 'nama' : (isset($gCols['name']) ? 'name' : 'id_guru');
            $where = [];
            if (isset($gCols['status'])) {
                $where[] = "(status IS NULL OR status = '' OR LOWER(status) = 'aktif')";
            }
            if (isset($gCols['school_id'])) {
                $where[] = '(school_id = ' . $schoolId . ' OR school_id IS NULL OR school_id = 0)';
            }
            $sqlGuru = 'SELECT * FROM guru' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY `$orderCol` ASC";
            $qGuru = @mysqli_query($absDb, $sqlGuru);
            if ($qGuru) {
                while ($r = mysqli_fetch_assoc($qGuru)) {
                    $norm = [
                        'id_guru'   => (int)($r['id_guru'] ?? 0),
                        'name'      => trim((string)($r['nama'] ?? $r['name'] ?? '')),
                        'nip'       => trim((string)($r['nip'] ?? '')),
                        'nuptk'     => trim((string)($r['nuptk'] ?? '')),
                        'position'  => trim((string)($r['jabatan'] ?? $r['jenis_ptk'] ?? 'Guru')),
                        'subject'   => trim((string)($r['mapel'] ?? $r['mata_pelajaran'] ?? '')),
                        'phone'     => trim((string)($r['no_hp'] ?? $r['hp'] ?? $r['telepon'] ?? '')),
                        'email'     => trim((string)($r['email'] ?? '')),
                        'photo'     => trim((string)($r['foto'] ?? '')),
                        'education' => '',
                        'bio'       => '',
                        'source'    => 'absensi',
                    ];
                    if ($norm['name'] === '') {
                        continue;
                    }
                    $absTeachers[] = $norm;
                    if ($sessionIdGuru > 0 && $norm['id_guru'] === $sessionIdGuru) {
                        $myAbsRow = $norm;
                    } elseif ($myAbsRow === null && !$isAdmin && $sessionName !== '' && strcasecmp($norm['name'], $sessionName) === 0) {
                        $myAbsRow = $norm;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Profil Guru query absensi: ' . $e->getMessage());
    }
}

// Ambil juga profil lokal Cloud Guru (tabel teachers) untuk memperkaya bio/foto/pendidikan atau fallback
$cloudTeachers = [];
$myCloudRow = null;
try {
    if (isset($pdo) && $pdo instanceof PDO && cg_table_exists($pdo, 'teachers')) {
        $tCols = cg_table_columns($pdo, 'teachers');
        $whereCloud = isset($tCols['is_active']) ? 'WHERE is_active = 1' : '';
        $orderCloud = isset($tCols['sort_order']) ? 'ORDER BY sort_order ASC, id ASC' : 'ORDER BY id ASC';
        $rows = $pdo->query("SELECT * FROM teachers $whereCloud $orderCloud")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $t) {
            $item = [
                'id'        => (int)($t['id'] ?? 0),
                'user_id'   => isset($t['user_id']) ? (int)$t['user_id'] : 0,
                'name'      => trim((string)($t['name'] ?? '')),
                'nip'       => trim((string)($t['nip'] ?? '')),
                'nuptk'     => trim((string)($t['nuptk'] ?? '')),
                'position'  => trim((string)($t['position'] ?? 'Tenaga Pendidik')),
                'subject'   => trim((string)($t['subject'] ?? '')),
                'phone'     => trim((string)($t['phone'] ?? '')),
                'email'     => trim((string)($t['email'] ?? '')),
                'photo'     => trim((string)($t['photo'] ?? '')),
                'education' => trim((string)($t['education'] ?? '')),
                'bio'       => trim((string)($t['bio'] ?? '')),
                'source'    => 'cloud',
            ];
            if ($item['name'] === '') {
                continue;
            }
            $cloudTeachers[] = $item;
            if ($portalUserId > 0 && $item['user_id'] === $portalUserId) {
                $myCloudRow = $item;
            }
        }
    }
} catch (Throwable $e) {
    error_log('Profil Guru query cloud teachers: ' . $e->getMessage());
}

// Gabungkan profil pribadi guru yang sedang login (prioritas Master Absensi, diperkaya Cloud Guru)
$myProfile = $myAbsRow ?: $myCloudRow;
if ($myAbsRow && $myCloudRow) {
    foreach (['subject', 'education', 'bio', 'email', 'phone', 'photo'] as $k) {
        if ($myProfile[$k] === '' && $myCloudRow[$k] !== '') {
            $myProfile[$k] = $myCloudRow[$k];
        }
    }
}

// Bangun direktori guru gabungan (deduplikasi NIP / Nama)
$directory = [];
$seenKeys = [];
foreach ($absTeachers as $row) {
    $key = $row['nip'] !== '' ? 'nip:' . $row['nip'] : 'name:' . strtolower($row['name']);
    $seenKeys[$key] = count($directory);
    $directory[] = $row;
}
foreach ($cloudTeachers as $row) {
    $keyNip = $row['nip'] !== '' ? 'nip:' . $row['nip'] : '';
    $keyName = 'name:' . strtolower($row['name']);
    $idx = ($keyNip !== '' && isset($seenKeys[$keyNip]))
        ? $seenKeys[$keyNip]
        : (isset($seenKeys[$keyName]) ? $seenKeys[$keyName] : null);
    if ($idx !== null) {
        foreach (['subject', 'education', 'bio', 'email', 'phone', 'photo'] as $k) {
            if ($directory[$idx][$k] === '' && $row[$k] !== '') {
                $directory[$idx][$k] = $row[$k];
            }
        }
    } else {
        $seenKeys[$keyName] = count($directory);
        $directory[] = $row;
    }
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $isAdmin ? 'Profil Guru & PTK' : 'Profil Saya' ?> — Cloud Guru</title>
<link rel="icon" type="image/svg+xml" href="/assets/images/logo-sekolah-ciburayut.svg">
<script src="/assets/js/cg-theme.js?v=1"></script>
<link rel="stylesheet" href="/assets/css/glass-ui.css?v=4">
<link rel="stylesheet" href="/assets/css/cloud-guru-app.css?v=1">
<style>
:root{--ink:#0f172a;--muted:#64748b;--line:#e2e8f0}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;background:#f0f5fc;color:var(--ink);font:15px/1.55 var(--cg-font,'Plus Jakarta Sans',system-ui,sans-serif)}
.cg-main-content{min-height:100vh;padding:30px 38px 64px}
.guru-shell{max-width:1160px;margin:0 auto}
.studio-hero{
  padding:28px 34px;border-radius:24px;
  background:radial-gradient(circle at 86% 22%,rgba(56,189,248,.34),transparent 36%),linear-gradient(125deg,#09244b 0%,#0f4c9c 55%,#1475c4 100%);
  color:#fff;box-shadow:0 20px 46px rgba(11,45,92,.17);margin-bottom:20px;
  display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;
}
.studio-badge{display:inline-flex;align-items:center;gap:6px;padding:5px 11px;margin-bottom:10px;border-radius:999px;background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.24);font-size:11px;font-weight:800;color:#e0f2fe}
.studio-hero h1{margin:0;font-size:clamp(24px,3.6vw,34px);font-weight:800;letter-spacing:-.02em}
.studio-hero p{margin:8px 0 0;color:#dbeafe;font-size:14px;max-width:580px}
.hero-actions{display:flex;gap:10px;flex-wrap:wrap}
.hero-link{display:inline-flex;align-items:center;gap:7px;padding:10px 15px;border-radius:12px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.28);color:#fff;text-decoration:none;font-size:13px;font-weight:700}
.hero-link:hover{background:rgba(255,255,255,.25)}

.card{border:1px solid rgba(255,255,255,.92);border-radius:22px;padding:24px;background:rgba(255,255,255,.88);box-shadow:0 14px 36px rgba(15,35,68,.06);backdrop-filter:blur(12px);margin-bottom:20px}
.conn-pill{display:inline-flex;align-items:center;gap:7px;padding:6px 12px;border-radius:999px;font-size:12px;font-weight:700;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;margin-bottom:16px}
.conn-pill.warn{background:#fffbeb;color:#92400e;border-color:#fde68a}

.my-profile{display:flex;gap:22px;align-items:flex-start;flex-wrap:wrap}
.my-avatar{width:88px;height:88px;border-radius:20px;overflow:hidden;flex:none;background:linear-gradient(135deg,#1d4ed8,#38bdf8);color:#fff;display:grid;place-items:center;font-size:32px;font-weight:800;border:2px solid rgba(56,189,248,.4)}
.my-avatar img{width:100%;height:100%;object-fit:cover}
.my-meta{flex:1;min-width:240px}
.my-meta h2{margin:0 0 4px;font-size:21px;font-weight:800}
.my-role{color:#1d4ed8;font-weight:700;font-size:13.5px;margin-bottom:12px}
.meta-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px}
.meta-item{padding:10px 13px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0}
.meta-item small{display:block;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.04em}
.meta-item strong{display:block;font-size:13.5px;margin-top:2px;overflow-wrap:anywhere}

.notice-info{padding:16px 18px;border-radius:16px;background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;font-size:13.5px;line-height:1.6}
.notice-info strong{display:block;font-size:14.5px;margin-bottom:4px}

.dir-head{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:16px}
.dir-head h2{margin:0;font-size:18px;font-weight:800}
.dir-search{width:min(320px,100%);padding:10px 14px;border-radius:11px;border:1px solid #cbd5e1;background:#fff;color:var(--ink);font:inherit;font-size:13.5px}
.teacher-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(255px,1fr));gap:16px}
.teacher-card{border:1px solid #e2e8f0;border-radius:18px;padding:18px;background:#fff;display:flex;flex-direction:column;gap:12px;transition:transform .18s ease,box-shadow .18s ease}
.teacher-card:hover{transform:translateY(-2px);box-shadow:0 12px 28px rgba(15,35,68,.08)}
.tc-top{display:flex;align-items:center;gap:13px}
.tc-avatar{width:54px;height:54px;border-radius:14px;overflow:hidden;flex:none;background:linear-gradient(135deg,#0f4c9c,#38bdf8);color:#fff;display:grid;place-items:center;font-weight:800;font-size:19px}
.tc-avatar img{width:100%;height:100%;object-fit:cover}
.tc-name{font-weight:800;font-size:15px;line-height:1.25}
.tc-pos{font-size:12.5px;font-weight:600;color:#0284c7;margin-top:2px}
.tc-details{font-size:12.5px;color:#475569;display:grid;gap:4px;border-top:1px solid #f1f5f9;padding-top:10px}
.tc-details span strong{color:#334155}
@media(max-width:900px){.cg-main-content{padding:22px 16px 56px}}
</style>
</head>
<body class="guru-page">
<?php require_once dirname(__DIR__) . '/includes/sidebar.php'; ?>
<main class="cg-main-content">
<div class="guru-shell">
  <header class="studio-hero">
    <div>
      <div class="studio-badge">👨‍🏫 PROFIL PTK TERINTEGRASI</div>
      <h1><?= $isAdmin ? 'Profil Guru &amp; PTK' : 'Profil Saya' ?></h1>
      <p>Master data Pendidik &amp; Tenaga Kependidikan SDN Ciburayut 01 yang terhubung dengan Aplikasi Absensi (SICIBU).</p>
    </div>
    <div class="hero-actions">
      <a class="hero-link" href="/absensi_sd/modules/absensi/cetak_kartu.php?tab=guru">🪪 Kartu Absensi PTK</a>
      <?php if ($isAdmin): ?>
        <a class="hero-link" href="/admin/guru/">⚙️ Kelola Profil Guru</a>
        <a class="hero-link" href="/absensi_sd/modules/pengguna/index.php">🔑 Akun Guru SICIBU</a>
      <?php endif; ?>
    </div>
  </header>

  <div class="card">
    <div class="conn-pill <?= $absConnected ? '' : 'warn' ?>">
      <span><?= $absConnected ? '🔗' : 'ℹ️' ?></span>
      <span><?= $absConnected ? 'Terhubung langsung ke Master Absensi (SICIBU)' : 'Menampilkan data profil lokal Cloud Guru' ?></span>
    </div>

    <?php if ($myProfile):
      $myPhoto = guru_photo_url($myProfile['photo'] ?? '');
      $myInitial = strtoupper(function_exists('mb_substr') ? mb_substr($myProfile['name'], 0, 1, 'UTF-8') : substr($myProfile['name'], 0, 1));
    ?>
      <div class="my-profile">
        <div class="my-avatar">
          <?php if ($myPhoto !== ''): ?>
            <img src="<?= guru_e($myPhoto) ?>" alt="<?= guru_e($myProfile['name']) ?>">
          <?php else: ?>
            <?= guru_e($myInitial ?: 'G') ?>
          <?php endif; ?>
        </div>
        <div class="my-meta">
          <h2><?= guru_e($myProfile['name']) ?></h2>
          <div class="my-role"><?= guru_e($myProfile['position'] ?: 'Guru / PTK') ?><?= $myProfile['subject'] !== '' ? ' · ' . guru_e($myProfile['subject']) : '' ?></div>
          <div class="meta-grid">
            <div class="meta-item"><small>NIP</small><strong><?= guru_e($myProfile['nip'] ?: '—') ?></strong></div>
            <div class="meta-item"><small>NUPTK</small><strong><?= guru_e($myProfile['nuptk'] ?: '—') ?></strong></div>
            <div class="meta-item"><small>Username</small><strong><?= guru_e($username ?: '—') ?></strong></div>
            <div class="meta-item"><small>Telepon / HP</small><strong><?= guru_e($myProfile['phone'] ?: '—') ?></strong></div>
            <?php if ($myProfile['education'] !== ''): ?>
              <div class="meta-item"><small>Pendidikan</small><strong><?= guru_e($myProfile['education']) ?></strong></div>
            <?php endif; ?>
            <?php if ($myProfile['email'] !== ''): ?>
              <div class="meta-item"><small>Email</small><strong><?= guru_e($myProfile['email']) ?></strong></div>
            <?php endif; ?>
          </div>
          <?php if ($myProfile['bio'] !== ''): ?>
            <p class="hint" style="margin-top:12px"><?= nl2br(guru_e($myProfile['bio'])) ?></p>
          <?php endif; ?>
        </div>
      </div>
    <?php elseif ($isAdmin): ?>
      <div class="notice-info">
        <strong>Akun Administrator (<?= guru_e($sessionName) ?>)</strong>
        Akun ini bertindak sebagai pengelola sistem &amp; website sekolah (tidak terikat ke satu biodata guru tunggal). Seluruh daftar Guru &amp; PTK aktif dari Master Absensi tampil di direktori di bawah. Untuk menambah/menyinkronkan profil publik, gunakan menu <strong>Kelola Profil Guru</strong>.
      </div>
    <?php else: ?>
      <div class="notice-info">
        <strong>Akun login Anda (<?= guru_e($sessionName) ?>) belum tertaut ke baris data Guru</strong>
        Minta Operator atau Admin menautkan akun username <code><?= guru_e($username ?: '-') ?></code> ke data Guru Anda pada menu <strong>Akun Guru (SICIBU)</strong> agar NIP, NUPTK, dan jabatan tampil otomatis di sini.
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="dir-head">
      <div>
        <h2>📋 Direktori Pendidik &amp; PTK (<?= count($directory) ?>)</h2>
        <p class="hint">Daftar tenaga pendidik dan kependidikan aktif sekolah.</p>
      </div>
      <input id="guruSearch" class="dir-search" type="search" placeholder="Cari nama guru, NIP, NUPTK, atau jabatan...">
    </div>

    <?php if (!$directory): ?>
      <p class="hint">Belum ada data guru tersedia. Admin dapat menyinkronkan atau menambahkan guru melalui menu Kelola Profil Guru.</p>
    <?php else: ?>
      <div class="teacher-grid" id="teacherGrid">
        <?php foreach ($directory as $t):
          $pUrl = guru_photo_url($t['photo'] ?? '');
          $ini = strtoupper(function_exists('mb_substr') ? mb_substr($t['name'], 0, 1, 'UTF-8') : substr($t['name'], 0, 1));
          $searchBlob = strtolower($t['name'] . ' ' . $t['nip'] . ' ' . $t['nuptk'] . ' ' . $t['position'] . ' ' . $t['subject']);
        ?>
          <article class="teacher-card" data-search="<?= guru_e($searchBlob) ?>">
            <div class="tc-top">
              <div class="tc-avatar">
                <?php if ($pUrl !== ''): ?>
                  <img src="<?= guru_e($pUrl) ?>" alt="<?= guru_e($t['name']) ?>">
                <?php else: ?>
                  <?= guru_e($ini ?: 'G') ?>
                <?php endif; ?>
              </div>
              <div>
                <div class="tc-name"><?= guru_e($t['name']) ?></div>
                <div class="tc-pos"><?= guru_e($t['position'] ?: 'Tenaga Pendidik') ?></div>
              </div>
            </div>
            <div class="tc-details">
              <?php if ($t['nip'] !== ''): ?><span><strong>NIP:</strong> <?= guru_e($t['nip']) ?></span><?php endif; ?>
              <?php if ($t['nuptk'] !== ''): ?><span><strong>NUPTK:</strong> <?= guru_e($t['nuptk']) ?></span><?php endif; ?>
              <?php if ($t['subject'] !== ''): ?><span><strong>Mapel:</strong> <?= guru_e($t['subject']) ?></span><?php endif; ?>
              <?php if ($t['education'] !== ''): ?><span><strong>Pendidikan:</strong> <?= guru_e($t['education']) ?></span><?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
</main>
<script>
(function(){
  var input = document.getElementById('guruSearch');
  var grid = document.getElementById('teacherGrid');
  if (!input || !grid) return;
  input.addEventListener('input', function(){
    var q = input.value.trim().toLowerCase();
    grid.querySelectorAll('.teacher-card').forEach(function(card){
      var hay = card.getAttribute('data-search') || '';
      card.style.display = (!q || hay.indexOf(q) !== -1) ? '' : 'none';
    });
  });
})();
</script>
</body>
</html>
