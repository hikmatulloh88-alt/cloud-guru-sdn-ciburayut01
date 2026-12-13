<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
wajib_login();
if (!cg_is_admin()) {
    http_response_code(403);
    exit('Halaman Berita Website hanya untuk Administrator.');
}

require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/config/database.php';

function news_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function news_make_slug(string $text): string
{
    $s = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $text) ?? '', '-'));
    return $s !== '' ? substr($s, 0, 140) : 'berita';
}

$pdo->exec("CREATE TABLE IF NOT EXISTS website_builder_news (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(180) NOT NULL UNIQUE,
    title VARCHAR(220) NOT NULL,
    excerpt TEXT NULL,
    content LONGTEXT NULL,
    image_url VARCHAR(500) NULL,
    category VARCHAR(80) NOT NULL DEFAULT 'Pengumuman',
    status ENUM('draft','published') NOT NULL DEFAULT 'published',
    published_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$csrfToken = cloudguru_csrf_token();
$message = '';
$error = '';
if (($_GET['saved'] ?? '') === '1') {
    $message = 'Berita berhasil disimpan dan siap tayang di website.';
} elseif (($_GET['deleted'] ?? '') === '1') {
    $message = 'Berita berhasil dihapus.';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    cloudguru_csrf_require_valid();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    try {
        if ($action === 'save') {
            $title = trim((string)($_POST['title'] ?? ''));
            if ($title === '') {
                throw new RuntimeException('Judul berita wajib diisi.');
            }
            $rawSlug = trim((string)($_POST['slug'] ?? ''));
            $slug = news_make_slug($rawSlug !== '' ? $rawSlug : $title);
            $base = $slug;
            $n = 2;
            while (true) {
                $q = $pdo->prepare('SELECT id FROM website_builder_news WHERE slug=? AND id<>? LIMIT 1');
                $q->execute([$slug, $id]);
                if (!$q->fetch()) {
                    break;
                }
                $slug = $base . '-' . $n++;
            }

            $imageUrl = trim((string)($_POST['image_url'] ?? ''));
            if (!empty($_FILES['image_file']['name']) && (int)($_FILES['image_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ((int)$_FILES['image_file']['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Upload gambar berita gagal.');
                }
                if ((int)$_FILES['image_file']['size'] > 8 * 1024 * 1024) {
                    throw new RuntimeException('Ukuran gambar maksimal 8 MB.');
                }
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = (string)$finfo->file((string)$_FILES['image_file']['tmp_name']);
                $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
                if (!isset($map[$mime])) {
                    throw new RuntimeException('Format gambar harus JPG, PNG, WEBP, atau GIF.');
                }
                $upDir = dirname(__DIR__) . '/uploads/builder';
                if (!is_dir($upDir)) {
                    @mkdir($upDir, 0755, true);
                }
                $ht = $upDir . '/.htaccess';
                if (is_dir($upDir) && !is_file($ht)) {
                    @file_put_contents($ht, "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|php[0-9]*)$\">\n  Require all denied\n</FilesMatch>\n", LOCK_EX);
                }
                $fname = 'news_' . date('YmdHis') . '_' . bin2hex(random_bytes(5)) . '.' . $map[$mime];
                if (!move_uploaded_file((string)$_FILES['image_file']['tmp_name'], $upDir . '/' . $fname)) {
                    throw new RuntimeException('Gambar tidak dapat disimpan ke server.');
                }
                $imageUrl = '/uploads/builder/' . $fname;
            }

            $status = (($_POST['status'] ?? 'published') === 'draft') ? 'draft' : 'published';
            $pubAt = ($status === 'published') ? date('Y-m-d H:i:s') : null;
            $category = trim((string)($_POST['category'] ?? 'Pengumuman')) ?: 'Pengumuman';
            $content = trim((string)($_POST['content'] ?? ''));
            $excerpt = trim((string)($_POST['excerpt'] ?? ''));
            if ($excerpt === '' && $content !== '') {
                $excerpt = function_exists('mb_substr') ? mb_substr(strip_tags($content), 0, 180, 'UTF-8') : substr(strip_tags($content), 0, 180);
            }

            if ($id > 0) {
                $pdo->prepare(
                    'UPDATE website_builder_news SET slug=?,title=?,excerpt=?,content=?,image_url=?,category=?,status=?,published_at=COALESCE(?,published_at) WHERE id=?'
                )->execute([$slug, $title, $excerpt, $content, $imageUrl, $category, $status, $pubAt, $id]);
            } else {
                $pdo->prepare(
                    'INSERT INTO website_builder_news (slug,title,excerpt,content,image_url,category,status,published_at) VALUES (?,?,?,?,?,?,?,?)'
                )->execute([$slug, $title, $excerpt, $content, $imageUrl, $category, $status, $pubAt]);
            }
            header('Location: /builder/news.php?saved=1', true, 303);
            exit;
        }

        if ($action === 'toggle' && $id > 0) {
            $pdo->prepare("UPDATE website_builder_news SET status=IF(status='published','draft','published'), published_at=IF(status='draft' AND published_at IS NULL, NOW(), published_at) WHERE id=?")->execute([$id]);
            header('Location: /builder/news.php?saved=1', true, 303);
            exit;
        }

        if ($action === 'delete' && $id > 0) {
            $pdo->prepare('DELETE FROM website_builder_news WHERE id=? LIMIT 1')->execute([$id]);
            header('Location: /builder/news.php?deleted=1', true, 303);
            exit;
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$edit = null;
if (isset($_GET['edit'])) {
    $q = $pdo->prepare('SELECT * FROM website_builder_news WHERE id=? LIMIT 1');
    $q->execute([(int)$_GET['edit']]);
    $edit = $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query('SELECT * FROM website_builder_news ORDER BY COALESCE(published_at,created_at) DESC,id DESC')->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Berita &amp; Pengumuman — Editor Website</title>
<link rel="icon" type="image/svg+xml" href="/assets/images/logo-sekolah-ciburayut.svg">
<script src="/assets/js/cg-theme.js?v=1"></script>
<link rel="stylesheet" href="/assets/css/glass-ui.css?v=4">
<link rel="stylesheet" href="/assets/css/cloud-guru-app.css?v=1">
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
.hero-link:hover{background:rgba(255,255,255,.24)}
.card{border:1px solid rgba(255,255,255,.92);border-radius:20px;padding:24px;background:rgba(255,255,255,.9);box-shadow:0 12px 30px rgba(15,35,68,.06);margin-bottom:20px}
.card h2{margin:0 0 14px;font-size:18px;font-weight:800}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.field{display:flex;flex-direction:column;gap:6px;margin-bottom:14px}
label{font-size:13px;font-weight:700;color:#334155}
input,select,textarea{width:100%;background:#fff;color:var(--ink);border:1px solid #cbd5e1;border-radius:11px;padding:10px 12px;font:inherit;font-size:13.5px}
textarea{min-height:110px;resize:vertical}
.btn{display:inline-flex;align-items:center;gap:7px;padding:10px 18px;border:0;border-radius:12px;background:linear-gradient(115deg,#0f4c9c,#1d70c9);color:#fff;font:inherit;font-size:13.5px;font-weight:700;cursor:pointer;text-decoration:none}
.outline-btn{border:1px solid #cbd5e1;background:#fff;color:#1e293b}
.btn-danger{background:#fff0ef;color:#b42318;border:1px solid #fecaca}
.msg{padding:12px 16px;border-radius:13px;margin-bottom:16px;font-size:13.5px;font-weight:600}
.msg.ok{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46}
.msg.err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.news-item{display:flex;align-items:center;gap:14px;padding:14px 0;border-bottom:1px solid #eef2f6;flex-wrap:wrap}
.news-thumb{width:84px;height:64px;border-radius:12px;object-fit:cover;background:#eff6ff;display:grid;place-items:center;font-size:24px;flex:none}
.news-body{flex:1;min-width:220px}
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
      <h1>📰 Berita &amp; Pengumuman Sekolah</h1>
      <p>Tulis berita atau pengumuman di sini untuk langsung muncul di halaman Informasi website publik.</p>
    </div>
    <div class="hero-actions">
      <a class="hero-link" href="/builder/?page=informasi">← Kembali ke Editor Website</a>
      <a class="hero-link" href="/?page=informasi" target="_blank" rel="noopener">↗ Lihat di Website</a>
    </div>
  </header>

  <?php if ($message !== ''): ?><div class="msg ok">✓ <?= news_e($message) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="msg err">⚠ <?= news_e($error) ?></div><?php endif; ?>

  <section class="card">
    <h2><?= $edit ? '✏️ Edit Berita' : '➕ Tulis Berita / Pengumuman Baru' ?></h2>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="csrf_token" value="<?= news_e($csrfToken) ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <input type="hidden" name="slug" value="<?= news_e($edit['slug'] ?? '') ?>">
      <div class="grid">
        <div class="field">
          <label for="newsTitle">Judul Berita / Pengumuman *</label>
          <input id="newsTitle" required name="title" value="<?= news_e($edit['title'] ?? '') ?>" placeholder="Contoh: Penerimaan Peserta Didik Baru 2026">
        </div>
        <div class="field">
          <label for="newsCat">Kategori</label>
          <select id="newsCat" name="category">
            <?php $curCat = (string)($edit['category'] ?? 'Pengumuman');
            foreach (['Pengumuman', 'Kegiatan Sekolah', 'Prestasi', 'Informasi PPDB', 'Umum'] as $cat): ?>
              <option value="<?= news_e($cat) ?>" <?= $curCat === $cat ? 'selected' : '' ?>><?= news_e($cat) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="grid">
        <div class="field">
          <label for="newsPhotoFile">Upload Foto Berita (opsional)</label>
          <input id="newsPhotoFile" type="file" name="image_file" accept=".jpg,.jpeg,.png,.webp,.gif">
          <input type="hidden" name="image_url" value="<?= news_e($edit['image_url'] ?? '') ?>">
          <?php if (!empty($edit['image_url'])): ?>
            <small class="hint">Foto saat ini: <a href="<?= news_e($edit['image_url']) ?>" target="_blank" rel="noopener">Lihat gambar</a></small>
          <?php endif; ?>
        </div>
        <div class="field">
          <label for="newsStatus">Status Tayang</label>
          <select id="newsStatus" name="status">
            <option value="published" <?= ($edit['status'] ?? 'published') === 'published' ? 'selected' : '' ?>>🟢 Langsung Tayangkan di Website</option>
            <option value="draft" <?= ($edit['status'] ?? '') === 'draft' ? 'selected' : '' ?>>📝 Simpan sebagai Draft</option>
          </select>
        </div>
      </div>

      <div class="field">
        <label for="newsContent">Isi Lengkap Berita *</label>
        <textarea id="newsContent" name="content" required placeholder="Tulis isi pengumuman atau berita kegiatan sekolah di sini..."><?= news_e($edit['content'] ?? '') ?></textarea>
      </div>

      <div class="field">
        <label for="newsExcerpt">Ringkasan Singkat (opsional — otomatis diisi jika dikosongkan)</label>
        <input id="newsExcerpt" name="excerpt" value="<?= news_e($edit['excerpt'] ?? '') ?>" placeholder="Ringkasan pendek yang muncul di kartu beranda">
      </div>

      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <button class="btn" type="submit">💾 Simpan Berita</button>
        <?php if ($edit): ?><a class="btn outline-btn" href="/builder/news.php">Batal Edit</a><?php endif; ?>
      </div>
    </form>
  </section>

  <section class="card">
    <h2>📋 Daftar Berita (<?= count($rows) ?>)</h2>
    <?php if (!$rows): ?>
      <p class="hint">Belum ada berita. Tulis pengumuman pertama di formulir atas.</p>
    <?php else: ?>
      <?php foreach ($rows as $r): ?>
        <div class="news-item">
          <?php if (!empty($r['image_url'])): ?>
            <img class="news-thumb" src="<?= news_e($r['image_url']) ?>" alt="">
          <?php else: ?>
            <div class="news-thumb">📰</div>
          <?php endif; ?>
          <div class="news-body">
            <strong><?= news_e($r['title']) ?></strong>
            <div class="hint" style="font-size:12.5px;margin-top:4px">
              <?= news_e($r['category']) ?> ·
              <span class="badge <?= ($r['status'] ?? '') === 'draft' ? 'draft' : '' ?>">
                <?= ($r['status'] ?? '') === 'published' ? 'Tayang' : 'Draft' ?>
              </span>
            </div>
          </div>
          <div class="row-actions">
            <a class="btn outline-btn" href="/builder/news.php?edit=<?= (int)$r['id'] ?>">✏️ Edit</a>
            <form method="post" style="margin:0">
              <input type="hidden" name="csrf_token" value="<?= news_e($csrfToken) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button class="btn outline-btn" type="submit"><?= ($r['status'] ?? '') === 'published' ? 'Jadikan Draft' : '🟢 Tayangkan' ?></button>
            </form>
            <form method="post" style="margin:0" onsubmit="return confirm('Hapus berita ini?')">
              <input type="hidden" name="csrf_token" value="<?= news_e($csrfToken) ?>">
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
