<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
wajib_login();
if (!cg_is_admin()) {
    http_response_code(403);
    exit('Halaman Agenda Website hanya untuk Administrator.');
}

require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/config/database.php';

function agenda_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$pdo->exec("CREATE TABLE IF NOT EXISTS website_builder_agenda (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(220) NOT NULL,
    category VARCHAR(80) NOT NULL DEFAULT 'Kegiatan Sekolah',
    event_date DATE NOT NULL,
    start_time TIME NULL,
    end_time TIME NULL,
    location VARCHAR(220) NULL,
    description TEXT NULL,
    status ENUM('draft','published') NOT NULL DEFAULT 'published',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_agenda_date_status (event_date,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$csrfToken = cloudguru_csrf_token();
$message = '';
$error = '';
if (($_GET['saved'] ?? '') === '1') {
    $message = 'Agenda berhasil disimpan.';
} elseif (($_GET['deleted'] ?? '') === '1') {
    $message = 'Agenda berhasil dihapus.';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    cloudguru_csrf_require_valid();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'save') {
            $title = trim((string)($_POST['title'] ?? ''));
            $date = trim((string)($_POST['event_date'] ?? ''));
            if ($title === '') {
                throw new RuntimeException('Nama kegiatan wajib diisi.');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new RuntimeException('Tanggal kegiatan belum valid.');
            }
            $status = (($_POST['status'] ?? 'published') === 'draft') ? 'draft' : 'published';
            $category = trim((string)($_POST['category'] ?? 'Kegiatan Sekolah')) ?: 'Kegiatan Sekolah';
            $start = trim((string)($_POST['start_time'] ?? '')) ?: null;
            $end = trim((string)($_POST['end_time'] ?? '')) ?: null;
            $loc = trim((string)($_POST['location'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            if ($id > 0) {
                $pdo->prepare('UPDATE website_builder_agenda SET title=?,category=?,event_date=?,start_time=?,end_time=?,location=?,description=?,status=? WHERE id=?')
                    ->execute([$title, $category, $date, $start, $end, $loc, $desc, $status, $id]);
            } else {
                $pdo->prepare('INSERT INTO website_builder_agenda (title,category,event_date,start_time,end_time,location,description,status) VALUES (?,?,?,?,?,?,?,?)')
                    ->execute([$title, $category, $date, $start, $end, $loc, $desc, $status]);
            }
            header('Location: /builder/agenda.php?saved=1', true, 303);
            exit;
        }
        if ($action === 'toggle' && $id > 0) {
            $pdo->prepare("UPDATE website_builder_agenda SET status=IF(status='published','draft','published') WHERE id=?")->execute([$id]);
            header('Location: /builder/agenda.php?saved=1', true, 303);
            exit;
        }
        if ($action === 'delete' && $id > 0) {
            $pdo->prepare('DELETE FROM website_builder_agenda WHERE id=? LIMIT 1')->execute([$id]);
            header('Location: /builder/agenda.php?deleted=1', true, 303);
            exit;
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$edit = null;
if (isset($_GET['edit'])) {
    $q = $pdo->prepare('SELECT * FROM website_builder_agenda WHERE id=? LIMIT 1');
    $q->execute([(int)$_GET['edit']]);
    $edit = $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query('SELECT * FROM website_builder_agenda ORDER BY event_date ASC, start_time ASC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Agenda Sekolah — Editor Website</title>
<link rel="icon" type="image/svg+xml" href="/assets/images/logo-sekolah-ciburayut.svg">
<script src="/assets/js/cg-theme.js?v=1"></script>
<link rel="stylesheet" href="/assets/css/glass-ui.css?v=4">
<link rel="stylesheet" href="/assets/css/cloud-guru-app.css?v=2">
<style>
:root{--ink:#0f172a;--muted:#64748b;--line:#e2e8f0}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;background:#f0f5fc;color:var(--ink);font:15px/1.55 var(--cg-font,'Plus Jakarta Sans',system-ui,sans-serif)}
.cg-main-content{min-height:100vh;padding:28px 36px 64px}
.shell{max-width:1060px;margin:0 auto}
.studio-hero{padding:26px 32px;border-radius:22px;background:linear-gradient(125deg,#09244b 0%,#0f4c9c 58%,#1475c4 100%);color:#fff;margin-bottom:20px;display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap}
.studio-hero h1{margin:0;font-size:clamp(22px,3.2vw,32px);font-weight:800}
.studio-hero p{margin:6px 0 0;color:#dbeafe;font-size:14px}
.hero-actions{display:flex;gap:10px;flex-wrap:wrap}
.hero-link{display:inline-flex;align-items:center;gap:7px;padding:10px 15px;border-radius:12px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.28);color:#fff;text-decoration:none;font-size:13px;font-weight:700}
.card{border:1px solid rgba(255,255,255,.92);border-radius:20px;padding:24px;background:rgba(255,255,255,.9);box-shadow:0 12px 30px rgba(15,35,68,.06);margin-bottom:20px}
.card h2{margin:0 0 14px;font-size:18px;font-weight:800}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.field{display:flex;flex-direction:column;gap:6px;margin-bottom:14px}
label{font-size:13px;font-weight:700;color:#334155}
input,select,textarea{width:100%;background:#fff;color:var(--ink);border:1px solid #cbd5e1;border-radius:11px;padding:10px 12px;font:inherit;font-size:13.5px}
textarea{min-height:95px;resize:vertical}
.btn{display:inline-flex;align-items:center;gap:7px;padding:10px 18px;border:0;border-radius:12px;background:linear-gradient(115deg,#0f4c9c,#1d70c9);color:#fff;font:inherit;font-size:13.5px;font-weight:700;cursor:pointer;text-decoration:none}
.outline-btn{border:1px solid #cbd5e1;background:#fff;color:#1e293b}
.btn-danger{background:#fff0ef;color:#b42318;border:1px solid #fecaca}
.msg{padding:12px 16px;border-radius:13px;margin-bottom:16px;font-size:13.5px;font-weight:600}
.msg.ok{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46}
.msg.err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.agenda-row{display:flex;align-items:center;gap:14px;padding:14px 0;border-bottom:1px solid #eef2f6;flex-wrap:wrap}
.datebox{width:68px;padding:10px 6px;border-radius:14px;background:#eff6ff;color:#1d4ed8;text-align:center;flex:none}
.datebox b{display:block;font-size:22px;line-height:1}
.datebox small{font-size:10px;font-weight:800;text-transform:uppercase}
.agenda-body{flex:1;min-width:220px}
.badge{display:inline-block;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:800;background:#ecfdf5;color:#047857}
.badge.draft{background:#fffbeb;color:#92400e}
.row-actions{display:flex;gap:7px;flex-wrap:wrap}
@media(max-width:800px){.cg-main-content{padding:20px 16px 56px}.grid{grid-template-columns:1fr}}
</style>
</head>
<body>
<?php require_once dirname(__DIR__) . '/includes/sidebar.php'; ?>
<main class="cg-main-content">
<div class="shell">
  <header class="studio-hero">
    <div>
      <h1>📅 Agenda Kegiatan Sekolah</h1>
      <p>Catat jadwal kegiatan sekolah agar otomatis tampil di website publik.</p>
    </div>
    <div class="hero-actions">
      <a class="hero-link" href="/builder/">← Kembali ke Editor Website</a>
      <a class="hero-link" href="/?page=home" target="_blank" rel="noopener">↗ Lihat Website</a>
    </div>
  </header>

  <?php if ($message !== ''): ?><div class="msg ok">✓ <?= agenda_e($message) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="msg err">⚠ <?= agenda_e($error) ?></div><?php endif; ?>

  <section class="card">
    <h2><?= $edit ? '✏️ Edit Agenda' : '➕ Tambah Agenda Baru' ?></h2>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= agenda_e($csrfToken) ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="grid">
        <div class="field">
          <label for="agTitle">Nama Kegiatan *</label>
          <input id="agTitle" required name="title" value="<?= agenda_e($edit['title'] ?? '') ?>" placeholder="Contoh: Rapat Wali Murid Kelas 6">
        </div>
        <div class="field">
          <label for="agCat">Kategori</label>
          <input id="agCat" name="category" value="<?= agenda_e($edit['category'] ?? 'Kegiatan Sekolah') ?>">
        </div>
        <div class="field">
          <label for="agDate">Tanggal *</label>
          <input id="agDate" required type="date" name="event_date" value="<?= agenda_e($edit['event_date'] ?? date('Y-m-d')) ?>">
        </div>
        <div class="field">
          <label for="agStatus">Status Tayang</label>
          <select id="agStatus" name="status">
            <option value="published" <?= ($edit['status'] ?? 'published') === 'published' ? 'selected' : '' ?>>🟢 Langsung Tayangkan</option>
            <option value="draft" <?= ($edit['status'] ?? '') === 'draft' ? 'selected' : '' ?>>📝 Simpan sebagai Draft</option>
          </select>
        </div>
        <div class="field">
          <label for="agStart">Jam Mulai (opsional)</label>
          <input id="agStart" type="time" name="start_time" value="<?= agenda_e($edit['start_time'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="agEnd">Jam Selesai (opsional)</label>
          <input id="agEnd" type="time" name="end_time" value="<?= agenda_e($edit['end_time'] ?? '') ?>">
        </div>
      </div>
      <div class="field">
        <label for="agLoc">Lokasi</label>
        <input id="agLoc" name="location" value="<?= agenda_e($edit['location'] ?? '') ?>" placeholder="Contoh: Aula SDN Ciburayut 01">
      </div>
      <div class="field">
        <label for="agDesc">Keterangan Singkat</label>
        <textarea id="agDesc" name="description" placeholder="Catatan tambahan kegiatan..."><?= agenda_e($edit['description'] ?? '') ?></textarea>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <button class="btn" type="submit">💾 Simpan Agenda</button>
        <?php if ($edit): ?><a class="btn outline-btn" href="/builder/agenda.php">Batal Edit</a><?php endif; ?>
      </div>
    </form>
  </section>

  <section class="card">
    <h2>📋 Daftar Agenda (<?= count($rows) ?>)</h2>
    <?php if (!$rows): ?>
      <p class="hint">Belum ada agenda kegiatan.</p>
    <?php else: ?>
      <?php foreach ($rows as $r): ?>
        <div class="agenda-row">
          <div class="datebox">
            <b><?= date('d', strtotime((string)$r['event_date'])) ?></b>
            <small><?= date('M Y', strtotime((string)$r['event_date'])) ?></small>
          </div>
          <div class="agenda-body">
            <strong><?= agenda_e($r['title']) ?></strong>
            <div class="hint" style="font-size:12.5px;margin-top:4px">
              <?= agenda_e($r['category']) ?>
              <?php if (!empty($r['start_time'])): ?> · ⏰ <?= agenda_e(substr((string)$r['start_time'], 0, 5)) ?><?php endif; ?>
              <?php if (!empty($r['location'])): ?> · 📍 <?= agenda_e($r['location']) ?><?php endif; ?>
              · <span class="badge <?= ($r['status'] ?? '') === 'draft' ? 'draft' : '' ?>"><?= ($r['status'] ?? '') === 'published' ? 'Tayang' : 'Draft' ?></span>
            </div>
          </div>
          <div class="row-actions">
            <a class="btn outline-btn" href="/builder/agenda.php?edit=<?= (int)$r['id'] ?>">✏️ Edit</a>
            <form method="post" style="margin:0">
              <input type="hidden" name="csrf_token" value="<?= agenda_e($csrfToken) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button class="btn outline-btn" type="submit"><?= ($r['status'] ?? '') === 'published' ? 'Jadikan Draft' : '🟢 Tayangkan' ?></button>
            </form>
            <form method="post" style="margin:0" onsubmit="return confirm('Hapus agenda ini?')">
              <input type="hidden" name="csrf_token" value="<?= agenda_e($csrfToken) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button class="btn btn-danger" type="submit">🗑️</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>
</div>
</main>
</body>
</html>
