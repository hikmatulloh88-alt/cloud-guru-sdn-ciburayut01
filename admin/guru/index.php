<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
wajib_login();
if (!cg_is_admin()) {
    http_response_code(403);
    exit('Halaman Kelola Profil Guru hanya untuk Administrator.');
}

require_once dirname(__DIR__, 2) . '/includes/csrf.php';
require_once dirname(__DIR__, 2) . '/config/database.php';

function admin_guru_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function admin_guru_redirect(string $msg): void
{
    header('Location: /admin/guru/?msg=' . rawurlencode($msg), true, 303);
    exit;
}

function admin_guru_ensure_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS teachers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NULL,
            name VARCHAR(150) NOT NULL,
            nip VARCHAR(50) DEFAULT '',
            nuptk VARCHAR(50) DEFAULT '',
            gender ENUM('L','P') NULL DEFAULT NULL,
            position VARCHAR(120) DEFAULT '',
            subject VARCHAR(150) DEFAULT '',
            education VARCHAR(120) DEFAULT '',
            email VARCHAR(150) DEFAULT '',
            phone VARCHAR(50) DEFAULT '',
            bio TEXT NULL,
            photo VARCHAR(255) DEFAULT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_teachers_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $cols = cg_table_columns($pdo, 'teachers');
    $needed = [
        'user_id'    => 'BIGINT UNSIGNED NULL',
        'nip'        => "VARCHAR(50) DEFAULT ''",
        'nuptk'      => "VARCHAR(50) DEFAULT ''",
        'gender'     => "ENUM('L','P') NULL DEFAULT NULL",
        'position'   => "VARCHAR(120) DEFAULT ''",
        'subject'    => "VARCHAR(150) DEFAULT ''",
        'education'  => "VARCHAR(120) DEFAULT ''",
        'email'      => "VARCHAR(150) DEFAULT ''",
        'phone'      => "VARCHAR(50) DEFAULT ''",
        'bio'        => 'TEXT NULL',
        'photo'      => 'VARCHAR(255) DEFAULT NULL',
        'sort_order' => 'INT NOT NULL DEFAULT 0',
        'is_active'  => 'TINYINT(1) NOT NULL DEFAULT 1',
    ];
    foreach ($needed as $col => $def) {
        if (!isset($cols[$col])) {
            try {
                $pdo->exec("ALTER TABLE teachers ADD COLUMN `$col` $def");
            } catch (Throwable $e) {
            }
        }
    }
}

$csrfToken = cloudguru_csrf_token();
$message = (string)($_GET['msg'] ?? '');
$error = '';
$uploadDir = dirname(__DIR__, 2) . '/uploads/guru';

try {
    admin_guru_ensure_table($pdo);
} catch (Throwable $e) {
    $error = 'Tabel profil guru belum siap: ' . $e->getMessage();
}

$absDb = cg_connect_absensi_db();
$absConnected = ($absDb instanceof mysqli);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    cloudguru_csrf_require_valid();
    try {
        if (isset($_POST['sync_absensi'])) {
            if (!$absConnected) {
                throw new RuntimeException('Database Master Absensi (SICIBU) belum terhubung di konfigurasi server.');
            }
            $schoolId = isset($_SESSION['school_id']) ? max(1, (int)$_SESSION['school_id']) : 1;
            $gCols = [];
            $rg = @mysqli_query($absDb, 'SHOW COLUMNS FROM guru');
            if ($rg) {
                while ($c = mysqli_fetch_assoc($rg)) {
                    $gCols[(string)$c['Field']] = true;
                }
            }
            if (!$gCols) {
                throw new RuntimeException('Tabel guru tidak ditemukan di database Absensi.');
            }
            $where = [];
            if (isset($gCols['status'])) {
                $where[] = "(status IS NULL OR status = '' OR LOWER(status) = 'aktif')";
            }
            if (isset($gCols['school_id'])) {
                $where[] = '(school_id = ' . $schoolId . ' OR school_id IS NULL OR school_id = 0)';
            }
            $orderCol = isset($gCols['nama']) ? 'nama' : (isset($gCols['name']) ? 'name' : 'id_guru');
            $rs = @mysqli_query($absDb, 'SELECT * FROM guru' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY `$orderCol` ASC");

            $inserted = 0;
            $updated = 0;
            while ($rs && ($row = mysqli_fetch_assoc($rs))) {
                $gName = trim((string)($row['nama'] ?? $row['name'] ?? ''));
                if ($gName === '') {
                    continue;
                }
                $gNip = trim((string)($row['nip'] ?? ''));
                $gNuptk = trim((string)($row['nuptk'] ?? ''));
                $gPos = trim((string)($row['jabatan'] ?? $row['jenis_ptk'] ?? 'Guru'));
                $gPhone = trim((string)($row['no_hp'] ?? $row['hp'] ?? $row['telepon'] ?? ''));
                $gGender = in_array(($row['jenis_kelamin'] ?? ''), ['L', 'P'], true) ? (string)$row['jenis_kelamin'] : null;

                $existing = null;
                if ($gNip !== '') {
                    $st = $pdo->prepare('SELECT id FROM teachers WHERE nip = ? LIMIT 1');
                    $st->execute([$gNip]);
                    $existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if (!$existing) {
                    $st = $pdo->prepare('SELECT id FROM teachers WHERE name = ? LIMIT 1');
                    $st->execute([$gName]);
                    $existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                }

                if ($existing) {
                    $pdo->prepare(
                        'UPDATE teachers SET name = ?, nip = ?, nuptk = ?, gender = COALESCE(gender, ?), position = ?, phone = COALESCE(NULLIF(phone, \'\'), ?), is_active = 1 WHERE id = ?'
                    )->execute([$gName, $gNip, $gNuptk, $gGender, $gPos, $gPhone, (int)$existing['id']]);
                    $updated++;
                } else {
                    $pdo->prepare(
                        'INSERT INTO teachers (name, nip, nuptk, gender, position, phone, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)'
                    )->execute([$gName, $gNip, $gNuptk, $gGender, $gPos, $gPhone]);
                    $inserted++;
                }
            }
            admin_guru_redirect("Sinkronisasi Master Absensi selesai: $inserted guru baru ditambahkan, $updated data diperbarui.");
        }

        if (isset($_POST['delete_teacher'])) {
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                $s = $pdo->prepare('SELECT photo FROM teachers WHERE id = ? LIMIT 1');
                $s->execute([$id]);
                $old = $s->fetch(PDO::FETCH_ASSOC);
                if ($old && !empty($old['photo'])) {
                    $pFile = $uploadDir . '/' . basename((string)$old['photo']);
                    if (is_file($pFile)) {
                        @unlink($pFile);
                    }
                }
                $pdo->prepare('DELETE FROM teachers WHERE id = ? LIMIT 1')->execute([$id]);
            }
            admin_guru_redirect('Profil guru berhasil dihapus.');
        }

        if (isset($_POST['save_teacher'])) {
            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '') {
                throw new RuntimeException('Nama guru wajib diisi.');
            }

            $photo = null;
            if (!empty($_FILES['photo']['name']) && (int)($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ((int)$_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Upload foto gagal.');
                }
                if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {
                    throw new RuntimeException('Ukuran foto maksimal 5 MB.');
                }
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = (string)$finfo->file((string)$_FILES['photo']['tmp_name']);
                $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                if (!isset($map[$mime])) {
                    throw new RuntimeException('Foto harus JPG, PNG, atau WEBP.');
                }
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0755, true);
                }
                $htaccess = $uploadDir . '/.htaccess';
                if (is_dir($uploadDir) && !is_file($htaccess)) {
                    @file_put_contents(
                        $htaccess,
                        "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|php[0-9]*)$\">\n  Require all denied\n</FilesMatch>\n",
                        LOCK_EX
                    );
                }
                $photo = 'guru_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $map[$mime];
                if (!move_uploaded_file((string)$_FILES['photo']['tmp_name'], $uploadDir . '/' . $photo)) {
                    throw new RuntimeException('Foto tidak dapat disimpan.');
                }
            }

            $data = [
                $name,
                trim((string)($_POST['nip'] ?? '')),
                trim((string)($_POST['nuptk'] ?? '')),
                in_array(($_POST['gender'] ?? ''), ['L', 'P'], true) ? (string)$_POST['gender'] : null,
                trim((string)($_POST['position'] ?? '')),
                trim((string)($_POST['subject'] ?? '')),
                trim((string)($_POST['education'] ?? '')),
                trim((string)($_POST['email'] ?? '')),
                trim((string)($_POST['phone'] ?? '')),
                trim((string)($_POST['bio'] ?? '')),
                (int)($_POST['sort_order'] ?? 0),
                isset($_POST['is_active']) ? 1 : 0,
            ];

            if ($id > 0) {
                if ($photo !== null) {
                    $s = $pdo->prepare('SELECT photo FROM teachers WHERE id = ? LIMIT 1');
                    $s->execute([$id]);
                    $old = $s->fetch(PDO::FETCH_ASSOC);
                    $data[] = $photo;
                    $data[] = $id;
                    $pdo->prepare('UPDATE teachers SET name=?,nip=?,nuptk=?,gender=?,position=?,subject=?,education=?,email=?,phone=?,bio=?,sort_order=?,is_active=?,photo=? WHERE id=?')->execute($data);
                    if ($old && !empty($old['photo'])) {
                        $oldFile = $uploadDir . '/' . basename((string)$old['photo']);
                        if (is_file($oldFile)) {
                            @unlink($oldFile);
                        }
                    }
                } else {
                    $data[] = $id;
                    $pdo->prepare('UPDATE teachers SET name=?,nip=?,nuptk=?,gender=?,position=?,subject=?,education=?,email=?,phone=?,bio=?,sort_order=?,is_active=? WHERE id=?')->execute($data);
                }
                admin_guru_redirect('Profil guru berhasil diperbarui.');
            } else {
                $data[] = $photo;
                $pdo->prepare('INSERT INTO teachers (name,nip,nuptk,gender,position,subject,education,email,phone,bio,sort_order,is_active,photo) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($data);
                admin_guru_redirect('Profil guru berhasil ditambahkan.');
            }
        }
    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}

$edit = null;
if (isset($_GET['edit'])) {
    $s = $pdo->prepare('SELECT * FROM teachers WHERE id = ? LIMIT 1');
    $s->execute([(int)$_GET['edit']]);
    $edit = $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $s = $pdo->prepare('SELECT * FROM teachers WHERE name LIKE ? OR nip LIKE ? OR nuptk LIKE ? OR position LIKE ? OR subject LIKE ? ORDER BY sort_order ASC, id ASC');
    $like = '%' . $q . '%';
    $s->execute([$like, $like, $like, $like, $like]);
    $teachers = $s->fetchAll(PDO::FETCH_ASSOC);
} else {
    $teachers = $pdo->query('SELECT * FROM teachers ORDER BY sort_order ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Kelola Profil Guru — Cloud Guru</title>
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
.studio-badge{display:inline-flex;gap:6px;padding:5px 11px;margin-bottom:10px;border-radius:999px;background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.24);font-size:11px;font-weight:800;color:#e0f2fe}
.studio-hero h1{margin:0;font-size:clamp(24px,3.6vw,34px);font-weight:800}
.studio-hero p{margin:8px 0 0;color:#dbeafe;font-size:14px;max-width:580px}
.hero-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.hero-link{display:inline-flex;align-items:center;gap:7px;padding:10px 15px;border-radius:12px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.28);color:#fff;text-decoration:none;font:inherit;font-size:13px;font-weight:700;cursor:pointer}
.hero-link:hover{background:rgba(255,255,255,.25)}

.card{border:1px solid rgba(255,255,255,.92);border-radius:22px;padding:24px;background:rgba(255,255,255,.88);box-shadow:0 14px 36px rgba(15,35,68,.06);margin-bottom:20px}
.card h2{margin:0 0 14px;font-size:18px;font-weight:800}
.guru-form-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
.guru-form-grid label,.full-label{display:flex;flex-direction:column;gap:6px;font-size:13px;font-weight:700;color:#1e293b}
.full-label{margin-top:14px}
input:not([type="checkbox"]):not([type="hidden"]),select,textarea{width:100%;background:#fff;color:var(--ink);border:1px solid #cbd5e1;border-radius:11px;padding:10px 12px;font:inherit;font-size:13.5px}
.checkline{display:inline-flex;align-items:center;gap:8px;margin-top:14px;font-size:13.5px;font-weight:700;cursor:pointer}
.actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}
.btn{display:inline-flex;align-items:center;gap:8px;padding:11px 18px;border:0;border-radius:12px;background:linear-gradient(115deg,#0f4c9c,#1d70c9);color:#fff;font:inherit;font-size:13.5px;font-weight:700;cursor:pointer;text-decoration:none}
.outline-btn{border:1px solid #cbd5e1;background:#fff;color:#1e293b}
.guru-alert{padding:12px 16px;border-radius:13px;margin-bottom:16px;font-size:13.5px;font-weight:600}
.guru-alert.success{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46}
.guru-alert.error{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.list-head{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:14px}
.search-guru{display:flex;gap:8px;flex-wrap:wrap}
.search-guru input{width:240px}
.table-wrap{width:100%;overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:13.5px;min-width:640px}
th,td{border:1px solid #e2e8f0;padding:10px 12px;text-align:left;vertical-align:middle}
th{background:#f1f5f9;font-weight:700;color:#475569}
.avatar-small{width:44px;height:44px;border-radius:12px;object-fit:cover;background:#eff6ff;display:grid;place-items:center;font-size:18px}
.status{display:inline-block;padding:3px 10px;border-radius:999px;font-size:11.5px;font-weight:700}
.status.on{background:#ecfdf5;color:#047857}.status.off{background:#fef2f2;color:#b91c1c}
.tbl-actions{display:flex;gap:8px;align-items:center}
.tbl-actions a,.tbl-actions button{padding:6px 10px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;color:#1e293b;font:inherit;font-size:12px;font-weight:700;text-decoration:none;cursor:pointer}
.tbl-actions .del{color:#b91c1c;border-color:#fca5a5}
.current-photo{display:flex;align-items:center;gap:10px;margin-top:10px}
.current-photo img{width:54px;height:54px;border-radius:12px;object-fit:cover;border:1px solid #cbd5e1}
@media(max-width:900px){.cg-main-content{padding:22px 16px 56px}.search-guru input{width:100%}}
</style>
</head>
<body class="admin-guru-page">
<?php require_once dirname(__DIR__, 2) . '/includes/sidebar.php'; ?>
<main class="cg-main-content">
<div class="guru-shell">
  <header class="studio-hero">
    <div>
      <div class="studio-badge">⚙️ ADMINISTRASI PTK</div>
      <h1>Kelola Profil Guru</h1>
      <p>Sinkronkan data Master Guru dari Aplikasi Absensi (SICIBU) atau lengkapi biodata, pendidikan, dan foto profil guru.</p>
    </div>
    <div class="hero-actions">
      <?php if ($absConnected): ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="csrf_token" value="<?= admin_guru_e($csrfToken) ?>">
          <input type="hidden" name="sync_absensi" value="1">
          <button class="hero-link" type="submit">🔄 Sinkronkan dari SICIBU</button>
        </form>
      <?php endif; ?>
      <a class="hero-link" href="/guru/">👁️ Lihat Direktori Guru</a>
      <a class="hero-link" href="/absensi_sd/modules/pengguna/index.php">🔑 Akun Guru SICIBU</a>
    </div>
  </header>

  <?php if ($message !== ''): ?><div class="guru-alert success">✓ <?= admin_guru_e($message) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="guru-alert error">⚠ <?= admin_guru_e($error) ?></div><?php endif; ?>

  <section class="card">
    <h2><?= $edit ? '✏️ Edit Profil Guru' : '➕ Tambah Profil Guru' ?></h2>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="csrf_token" value="<?= admin_guru_e($csrfToken) ?>">
      <input type="hidden" name="save_teacher" value="1">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="guru-form-grid">
        <label>Nama Lengkap *<input required name="name" value="<?= admin_guru_e($edit['name'] ?? '') ?>"></label>
        <label>NIP<input name="nip" value="<?= admin_guru_e($edit['nip'] ?? '') ?>"></label>
        <label>NUPTK<input name="nuptk" value="<?= admin_guru_e($edit['nuptk'] ?? '') ?>"></label>
        <label>Jenis Kelamin
          <select name="gender">
            <option value="">Pilih</option>
            <option value="L" <?= ($edit['gender'] ?? '') === 'L' ? 'selected' : '' ?>>Laki-laki</option>
            <option value="P" <?= ($edit['gender'] ?? '') === 'P' ? 'selected' : '' ?>>Perempuan</option>
          </select>
        </label>
        <label>Jabatan<input name="position" value="<?= admin_guru_e($edit['position'] ?? '') ?>" placeholder="Guru Kelas / Mapel"></label>
        <label>Mata Pelajaran<input name="subject" value="<?= admin_guru_e($edit['subject'] ?? '') ?>"></label>
        <label>Pendidikan<input name="education" value="<?= admin_guru_e($edit['education'] ?? '') ?>" placeholder="S1 PGSD"></label>
        <label>Email<input type="email" name="email" value="<?= admin_guru_e($edit['email'] ?? '') ?>"></label>
        <label>Telepon<input name="phone" value="<?= admin_guru_e($edit['phone'] ?? '') ?>"></label>
        <label>Urutan Tampil<input type="number" name="sort_order" value="<?= (int)($edit['sort_order'] ?? 0) ?>"></label>
      </div>
      <label class="full-label">Foto Guru (JPG/PNG/WEBP, maks. 5 MB)<input type="file" name="photo" accept=".jpg,.jpeg,.png,.webp"></label>
      <?php if (!empty($edit['photo'])): ?>
        <div class="current-photo"><img src="/uploads/guru/<?= admin_guru_e(basename((string)$edit['photo'])) ?>" alt=""><span>Foto tersimpan saat ini</span></div>
      <?php endif; ?>
      <label class="full-label">Biodata / Deskripsi Singkat<textarea name="bio" rows="3"><?= admin_guru_e($edit['bio'] ?? '') ?></textarea></label>
      <label class="checkline"><input type="checkbox" name="is_active" <?= (!isset($edit['is_active']) || (int)$edit['is_active'] === 1) ? 'checked' : '' ?>> Tampilkan di Profil Guru</label>
      <div class="actions">
        <button class="btn" type="submit">💾 <?= $edit ? 'Simpan Perubahan' : 'Tambah Guru' ?></button>
        <?php if ($edit): ?><a class="btn outline-btn" href="/admin/guru/">Batal Edit</a><?php endif; ?>
      </div>
    </form>
  </section>

  <section class="card">
    <div class="list-head">
      <div>
        <h2 style="margin-bottom:2px">📋 Daftar Guru Cloud Guru (<?= count($teachers) ?>)</h2>
        <p class="hint" style="margin:0">Gunakan tombol <strong>Sinkronkan dari SICIBU</strong> di atas untuk menarik data terbaru dari Master Absensi.</p>
      </div>
      <form class="search-guru" method="get">
        <input name="q" value="<?= admin_guru_e($q) ?>" placeholder="Cari nama, NIP, jabatan...">
        <button class="btn" type="submit">🔎 Cari</button>
      </form>
    </div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Foto</th><th>Guru</th><th>Jabatan / Mapel</th><th>Status</th><th>Aksi</th></tr></thead>
        <tbody>
          <?php foreach ($teachers as $t): ?>
            <tr>
              <td>
                <?php if (!empty($t['photo'])): ?>
                  <img class="avatar-small" src="/uploads/guru/<?= admin_guru_e(basename((string)$t['photo'])) ?>" alt="">
                <?php else: ?>
                  <div class="avatar-small">👤</div>
                <?php endif; ?>
              </td>
              <td><strong><?= admin_guru_e($t['name']) ?></strong><br><small>NIP: <?= admin_guru_e($t['nip'] ?: '-') ?> · NUPTK: <?= admin_guru_e($t['nuptk'] ?: '-') ?></small></td>
              <td><?= admin_guru_e($t['position'] ?: '-') ?><br><small><?= admin_guru_e($t['subject'] ?: '-') ?></small></td>
              <td><?= !empty($t['is_active']) ? '<span class="status on">Aktif</span>' : '<span class="status off">Disembunyikan</span>' ?></td>
              <td>
                <div class="tbl-actions">
                  <a href="?edit=<?= (int)$t['id'] ?>">✏️ Edit</a>
                  <form method="post" style="margin:0" onsubmit="return confirm('Hapus profil guru ini?')">
                    <input type="hidden" name="csrf_token" value="<?= admin_guru_e($csrfToken) ?>">
                    <input type="hidden" name="delete_teacher" value="1">
                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <button class="del" type="submit">🗑️ Hapus</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$teachers): ?>
            <tr><td colspan="5" style="text-align:center;color:#64748b">Belum ada data profil guru. Klik "Sinkronkan dari SICIBU" atau tambahkan secara manual di atas.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
</main>
</body>
</html>
