<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
wajib_login();

require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/config/database.php';

$csrfToken = cloudguru_csrf_token();
$userId = cg_current_user_id();

function cg_extract_sumber_text(string $simpanPath, string $ext): string
{
    $extracted = '';
    try {
        if ($ext === 'txt') {
            $extracted = trim((string)(@file_get_contents($simpanPath) ?: ''));
        } elseif ($ext === 'docx' && class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($simpanPath) === true) {
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                if ($xml !== false) {
                    $xml = str_replace(['</w:p>', '</w:tr>', '<w:br/>', '<w:br />'], "\n", $xml);
                    $xml = strip_tags($xml);
                    $xml = preg_replace('/[ \t]+/', ' ', $xml) ?? $xml;
                    $xml = preg_replace('/\n{3,}/', "\n\n", $xml) ?? $xml;
                    $extracted = trim(html_entity_decode($xml, ENT_QUOTES | ENT_XML1, 'UTF-8'));
                }
            }
        } elseif ($ext === 'pdf') {
            if (function_exists('shell_exec')) {
                $cmd = 'pdftotext ' . escapeshellarg($simpanPath) . ' - 2>/dev/null';
                $extracted = trim((string)(@shell_exec($cmd) ?: ''));
            }
            if ($extracted === '') {
                $extracted = '(Teks PDF tidak dapat diekstraksi otomatis di server; gunakan kolom Tambahan Teks atau unggah .docx/.txt.)';
            }
        } elseif ($ext === 'doc') {
            $extracted = '(Format .doc lama tidak diekstraksi otomatis; disarankan .docx/.txt atau isi kolom Tambahan Teks.)';
        }
    } catch (Throwable $e) {
        error_log('RPP sumber extract error: ' . $e->getMessage());
        $extracted = '(Ekstraksi teks tidak tersedia untuk file ini.)';
    }
    return $extracted;
}

function cg_prepare_sumber_dir(string $uploadDir): void
{
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }
    $htaccessPath = $uploadDir . '.htaccess';
    if (is_dir($uploadDir) && !is_file($htaccessPath)) {
        @file_put_contents(
            $htaccessPath,
            "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|php[0-9]*)$\">\n  Require all denied\n</FilesMatch>\n",
            LOCK_EX
        );
    }
}

function cg_next_sumber_filename(string $ext): string
{
    try {
        return 'sumber_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    } catch (Throwable $e) {
        return uniqid('sumber_', true) . '.' . $ext;
    }
}

try {
    if (isset($pdo) && $pdo instanceof PDO) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS rpp_sumber_belajar (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            nama_file_asli VARCHAR(255) NOT NULL,
            nama_file_simpan VARCHAR(255) NOT NULL,
            file_path VARCHAR(500) NOT NULL,
            file_type VARCHAR(100) NOT NULL,
            file_size INT UNSIGNED NOT NULL,
            extracted_text LONGTEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
} catch (Throwable $e) {
    error_log('RPP sumber table error: ' . $e->getMessage());
}

$uploadMsg = '';
$uploadType = '';
$uploadDir = dirname(__DIR__) . '/storage/sumber_rpp/';

if (($_GET['status'] ?? '') === 'deleted') {
    $uploadMsg = 'File sumber berhasil dihapus.';
    $uploadType = 'success';
}

/* Proses upload buku sumber */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_upload'])) {
    cloudguru_csrf_require_valid();
    if (!isset($_FILES['file_sumber']) || (int)($_FILES['file_sumber']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $uploadMsg = 'Gagal mengunggah file. Pilih file terlebih dahulu dan pastikan ukuran di bawah batas server.';
        $uploadType = 'error';
    } elseif ($userId <= 0) {
        $uploadMsg = 'Sesi pengguna tidak valid. Silakan login ulang.';
        $uploadType = 'error';
    } else {
        $file = $_FILES['file_sumber'];
        $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'doc', 'docx', 'txt'], true)) {
            $uploadMsg = 'Format file harus PDF, Word (.doc/.docx), atau TXT.';
            $uploadType = 'error';
        } elseif ((int)$file['size'] < 1 || (int)$file['size'] > 10 * 1024 * 1024) {
            $uploadMsg = 'Ukuran file harus antara 1 byte hingga 10 MB.';
            $uploadType = 'error';
        } elseif (!is_uploaded_file((string)$file['tmp_name'])) {
            $uploadMsg = 'File upload tidak valid.';
            $uploadType = 'error';
        } else {
            cg_prepare_sumber_dir($uploadDir);
            $namaSimpan = cg_next_sumber_filename($ext);
            $simpanPath = $uploadDir . $namaSimpan;

            if (@move_uploaded_file((string)$file['tmp_name'], $simpanPath)) {
                $extracted = cg_extract_sumber_text($simpanPath, $ext);

                $teksTambahan = trim((string)($_POST['teks_tambahan'] ?? ''));
                if ($teksTambahan !== '') {
                    $extracted = ($extracted !== '' ? $extracted . "\n\n" : '') . $teksTambahan;
                }

                try {
                    $stmt = $pdo->prepare(
                        'INSERT INTO rpp_sumber_belajar (user_id, nama_file_asli, nama_file_simpan, file_path, file_type, file_size, extracted_text)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([
                        $userId,
                        mb_substr((string)$file['name'], 0, 250, 'UTF-8'),
                        $namaSimpan,
                        $simpanPath,
                        mb_substr((string)($file['type'] ?? ''), 0, 95, 'UTF-8'),
                        (int)$file['size'],
                        $extracted,
                    ]);
                    $uploadMsg = 'Berhasil diunggah: ' . (string)$file['name'];
                    $uploadType = 'success';
                } catch (Throwable $e) {
                    @unlink($simpanPath);
                    error_log('RPP sumber save error: ' . $e->getMessage());
                    $uploadMsg = 'Gagal menyimpan metadata sumber ke database.';
                    $uploadType = 'error';
                }
            } else {
                $uploadMsg = 'Gagal menyimpan file ke direktori penyimpanan.';
                $uploadType = 'error';
            }
        }
    }
}

/* Cek koneksi Google Drive untuk impor langsung sumber RPP */
$driveFiles = [];
$driveReady = false;
try {
    $gdLib = dirname(__DIR__) . '/config/google_drive_lib.php';
    if ($userId > 0 && is_file($gdLib)) {
        require_once $gdLib;
        if (function_exists('gdrive_is_configured') && gdrive_is_configured()) {
            $eff = gdrive_effective_connection($userId);
            if (!empty($eff['connected'])) {
                gdrive_ensure_structure($userId);
                $effAfter = gdrive_effective_connection($userId);
                $gConn = $effAfter['user_row'] ?? null;
                if (is_array($gConn)) {
                    $driveReady = true;
                    $folderMap = [
                        'perencanaan_folder_id'  => 'Perencanaan',
                        'administrasi_folder_id' => 'Administrasi Guru',
                        'root_folder_id'         => 'Semua File',
                    ];
                    $seenIds = [];
                    foreach ($folderMap as $fKey => $fLabel) {
                        $pid = trim((string)($gConn[$fKey] ?? ''));
                        if ($pid === '') continue;
                        $q = "'" . str_replace("'", "\\'", $pid) . "' in parents and trashed=false and mimeType!='application/vnd.google-apps.folder'";
                        $res = gdrive_api($userId, 'GET', 'https://www.googleapis.com/drive/v3/files?q=' . rawurlencode($q) . '&pageSize=40&orderBy=name&fields=files(id,name,mimeType,size)');
                        foreach ((array)($res['files'] ?? []) as $gf) {
                            $fid = (string)($gf['id'] ?? '');
                            if ($fid === '' || isset($seenIds[$fid])) continue;
                            $fname = (string)($gf['name'] ?? '');
                            $fmime = (string)($gf['mimeType'] ?? '');
                            $fext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
                            if (in_array($fext, ['pdf', 'doc', 'docx', 'txt'], true) || $fmime === 'application/vnd.google-apps.document') {
                                $seenIds[$fid] = true;
                                $gf['folder_label'] = $fLabel;
                                $driveFiles[] = $gf;
                            }
                        }
                    }
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('RPP sumber Drive list: ' . $e->getMessage());
}

/* Proses impor sumber dari Google Drive */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_import_drive'])) {
    cloudguru_csrf_require_valid();
    $driveFileId = trim((string)($_POST['gdrive_file_id'] ?? ''));
    if (!$driveReady || $userId <= 0) {
        $uploadMsg = 'Google Drive belum terhubung pada akun Anda.';
        $uploadType = 'error';
    } elseif ($driveFileId === '' || !gdrive_file_belongs_to_user($userId, $driveFileId)) {
        $uploadMsg = 'File Google Drive tidak valid atau tidak berada di folder Anda.';
        $uploadType = 'error';
    } else {
        try {
            $meta = gdrive_api($userId, 'GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($driveFileId) . '?fields=id,name,mimeType,size');
            $origName = trim((string)($meta['name'] ?? 'Sumber_Drive'));
            $mime = (string)($meta['mimeType'] ?? 'application/octet-stream');
            $isGoogleDoc = ($mime === 'application/vnd.google-apps.document');

            if ($isGoogleDoc) {
                $ext = 'docx';
                $bytes = gdrive_api(
                    $userId,
                    'GET',
                    'https://www.googleapis.com/drive/v3/files/' . rawurlencode($driveFileId) . '/export?mimeType=' . rawurlencode('application/vnd.openxmlformats-officedocument.wordprocessingml.document')
                );
                if (substr($origName, -5) !== '.docx') {
                    $origName .= '.docx';
                }
                $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            } else {
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if (!in_array($ext, ['pdf', 'doc', 'docx', 'txt'], true)) {
                    throw new RuntimeException('Format file Drive harus PDF, Word (.doc/.docx), Google Docs, atau TXT.');
                }
                $bytes = gdrive_api($userId, 'GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($driveFileId) . '?alt=media');
            }

            if (!is_string($bytes) || strlen($bytes) < 1 || strlen($bytes) > 10 * 1024 * 1024) {
                throw new RuntimeException('File kosong atau ukurannya melebihi 10 MB.');
            }

            cg_prepare_sumber_dir($uploadDir);
            $namaSimpan = cg_next_sumber_filename($ext);
            $simpanPath = $uploadDir . $namaSimpan;
            if (@file_put_contents($simpanPath, $bytes, LOCK_EX) === false) {
                throw new RuntimeException('Gagal menyimpan salinan file Drive.');
            }

            $extracted = cg_extract_sumber_text($simpanPath, $ext);
            $teksTambahan = trim((string)($_POST['teks_tambahan_drive'] ?? ''));
            if ($teksTambahan !== '') {
                $extracted = ($extracted !== '' ? $extracted . "\n\n" : '') . $teksTambahan;
            }

            $stmt = $pdo->prepare(
                'INSERT INTO rpp_sumber_belajar (user_id, nama_file_asli, nama_file_simpan, file_path, file_type, file_size, extracted_text)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $userId,
                mb_substr($origName, 0, 250, 'UTF-8'),
                $namaSimpan,
                $simpanPath,
                mb_substr($mime, 0, 95, 'UTF-8'),
                strlen($bytes),
                $extracted,
            ]);
            $uploadMsg = 'Berhasil diimpor dari Google Drive: ' . $origName;
            $uploadType = 'success';
        } catch (Throwable $e) {
            if (isset($simpanPath) && is_string($simpanPath) && is_file($simpanPath)) {
                @unlink($simpanPath);
            }
            $uploadMsg = 'Gagal impor dari Google Drive: ' . $e->getMessage();
            $uploadType = 'error';
        }
    }
}

/* Proses hapus sumber via POST + CSRF */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_hapus'])) {
    cloudguru_csrf_require_valid();
    $hapusId = (int)($_POST['hapus_id'] ?? 0);
    if ($hapusId > 0 && $userId > 0) {
        try {
            $stmt = $pdo->prepare('SELECT file_path FROM rpp_sumber_belajar WHERE id = ? AND user_id = ? LIMIT 1');
            $stmt->execute([$hapusId, $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $baseDirReal = realpath($uploadDir);
                $fileReal = realpath((string)($row['file_path'] ?? ''));
                if ($baseDirReal !== false && $fileReal !== false && strpos($fileReal, $baseDirReal . DIRECTORY_SEPARATOR) === 0 && is_file($fileReal)) {
                    @unlink($fileReal);
                }
                $pdo->prepare('DELETE FROM rpp_sumber_belajar WHERE id = ? AND user_id = ?')->execute([$hapusId, $userId]);
                header('Location: sumber.php?status=deleted');
                exit;
            }
        } catch (Throwable $e) {
            error_log('RPP sumber delete error: ' . $e->getMessage());
            $uploadMsg = 'Gagal menghapus sumber belajar.';
            $uploadType = 'error';
        }
    }
}

/* Daftar sumber */
$daftar = [];
try {
    if (isset($pdo) && $pdo instanceof PDO && $userId > 0) {
        $stmt = $pdo->prepare("SELECT id, nama_file_asli, file_type, file_size, created_at, (extracted_text IS NOT NULL AND extracted_text <> '') AS ada_teks FROM rpp_sumber_belajar WHERE user_id = ? ORDER BY created_at DESC");
        $stmt->execute([$userId]);
        $daftar = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('RPP sumber fetch error: ' . $e->getMessage());
}

function ukuranFormat(int $bytes): string
{
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $v = (float)$bytes;
    while ($v >= 1024 && $i < 3) {
        $v /= 1024;
        $i++;
    }
    return round($v, 2) . ' ' . $u[$i];
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sumber Belajar — AI Studio</title>
<link rel="icon" type="image/svg+xml" href="/assets/images/logo-sekolah-ciburayut.svg">
<script src="/assets/js/cg-theme.js?v=1"></script>
<link rel="stylesheet" href="/assets/css/glass-ui.css?v=4">
<link rel="stylesheet" href="/assets/css/cloud-guru-app.css?v=1">
<style>
*{box-sizing:border-box}
body{margin:0;background:#f0f5fc;color:#0f172a;font-family:'Plus Jakarta Sans',system-ui,sans-serif}
.cg-main-content{min-height:100vh;padding:34px 40px 64px}
.shell{max-width:920px;margin:0 auto}
.card{border:1px solid rgba(255,255,255,.9);border-radius:20px;padding:24px;background:rgba(255,255,255,.88);box-shadow:0 12px 30px rgba(15,35,68,.06);margin-bottom:20px}
h2{margin:0 0 10px;font-size:20px;font-weight:800;color:#0f172a}
.label{display:block;font-size:12.5px;font-weight:700;color:#475569;margin-top:14px;margin-bottom:6px}
input,select,textarea{width:100%;background:#fff;color:#0f172a;border:1px solid #cbd5e1;border-radius:12px;padding:10px 13px;font:inherit;font-size:13.5px}
textarea{min-height:120px;resize:vertical}
.btn{display:inline-flex;align-items:center;gap:8px;margin-top:14px;padding:10px 18px;border:none;border-radius:13px;background:#1d4ed8;color:#fff;font-weight:700;font-size:13.5px;cursor:pointer;text-decoration:none}
.btn:hover{background:#1e40af}
.btn-outline{border:1px solid #cbd5e1;background:#fff;color:#1e293b}
.btn-outline:hover{border-color:#2563eb}
.btn-sm{margin-top:0;padding:6px 11px;font-size:12px;border-radius:9px}
.btn-danger{border:1px solid #fca5a5;background:#fff;color:#b91c1c}
.btn-danger:hover{background:#fef2f2;border-color:#fecaca}
.table-wrap{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
table{width:100%;border-collapse:collapse;font-size:13px;min-width:540px}
th,td{border:1px solid #e2e8f0;padding:9px 10px;text-align:left}
th{background:#f1f5f9;color:#475569;font-weight:700}
tr:nth-child(even){background:#f8fafc}
.badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700;background:#eff6ff;color:#1d4ed8}
.msg{padding:12px 16px;border-radius:12px;margin-bottom:16px;font-size:13.5px}
.msg.success{background:#ecfdf5;color:#065f46;border:1px solid #bbf7d0}
.msg.error{background:#fef2f2;color:#b91c1c;border:1px solid #fecaca}
@media(max-width:900px){.cg-main-content{padding:22px 16px 56px}}
</style>
</head>
<body>
<?php require_once dirname(__DIR__) . '/includes/sidebar.php'; ?>
<main class="cg-main-content">
<div class="shell">
<?php if ($uploadMsg !== ''): ?>
<div class="msg <?= htmlspecialchars($uploadType, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($uploadMsg, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<div class="card">
  <h2>📚 Upload Buku Sumber RPP</h2>
  <p class="hint" style="color:#64748b;font-size:13.5px;margin:0">Unggah buku paket, modul, atau referensi (PDF / Word / TXT). Disarankan format <strong>.docx</strong> atau <strong>.txt</strong>, atau salin ringkasan materi ke kolom tambahan di bawah.</p>
  <form method="POST" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action_upload" value="1">
    <div class="label">Pilih File (Maks. 10 MB)</div>
    <input type="file" name="file_sumber" accept=".pdf,.doc,.docx,.txt" required>
    <div class="label">Tambahan Teks / Ringkasan Materi (opsional)</div>
    <textarea name="teks_tambahan" placeholder="Salin bagian penting dari buku yang ingin dijadikan acuan RPP..."></textarea>
    <button type="submit" class="btn">📤 Unggah &amp; Simpan</button>
  </form>
</div>

<?php if ($driveReady): ?>
<div class="card">
  <h2>☁️ Impor dari Google Drive Anda</h2>
  <p class="hint" style="color:#64748b;font-size:13.5px;margin:0">Pilih dokumen PDF, Word, Google Docs, atau TXT yang sudah tersimpan di Google Drive sekolah tanpa perlu unggah ulang.</p>
  <?php if (!$driveFiles): ?>
    <p class="hint" style="margin-top:12px">Belum ada file dokumen (.pdf/.docx/.txt/Google Docs) di folder Drive Anda. Anda bisa mengunggahnya melalui menu <a href="/storage/index.php" class="field-link" style="color:#1d4ed8">Penyimpanan Saya</a>.</p>
  <?php else: ?>
    <form method="POST">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action_import_drive" value="1">
      <div class="label">Pilih File dari Google Drive</div>
      <select name="gdrive_file_id" required>
        <option value="">-- Pilih file dari Google Drive --</option>
        <?php foreach ($driveFiles as $gf): ?>
          <option value="<?= htmlspecialchars((string)$gf['id'], ENT_QUOTES, 'UTF-8') ?>">
            [<?= htmlspecialchars((string)$gf['folder_label'], ENT_QUOTES, 'UTF-8') ?>] <?= htmlspecialchars((string)$gf['name'], ENT_QUOTES, 'UTF-8') ?>
          </option>
        <?php endforeach; ?>
      </select>
      <div class="label">Tambahan Teks / Ringkasan Materi (opsional)</div>
      <textarea name="teks_tambahan_drive" placeholder="Tambahkan catatan atau poin materi dari buku Drive ini..."></textarea>
      <button type="submit" class="btn">☁️ Impor &amp; Ekstrak dari Drive</button>
    </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
  <h2>Daftar Sumber Belajar</h2>
  <?php if (!$daftar): ?>
    <p style="color:#64748b;margin:0">Belum ada file sumber yang diunggah.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>File</th><th>Tipe</th><th>Ukuran</th><th>Teks</th><th>Diupload</th><th>Aksi</th></tr></thead>
        <tbody>
        <?php foreach ($daftar as $row): ?>
          <tr>
            <td><?= htmlspecialchars((string)$row['nama_file_asli'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><span class="badge"><?= htmlspecialchars(strtoupper(pathinfo((string)$row['nama_file_asli'], PATHINFO_EXTENSION)), ENT_QUOTES, 'UTF-8') ?></span></td>
            <td><?= htmlspecialchars(ukuranFormat((int)$row['file_size']), ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= !empty($row['ada_teks']) ? '✓' : '✗' ?></td>
            <td><?= htmlspecialchars(date('d M Y H:i', strtotime((string)$row['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
            <td>
              <form method="POST" style="display:inline" onsubmit="return confirm('Hapus sumber belajar ini?')">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action_hapus" value="1">
                <input type="hidden" name="hapus_id" value="<?= (int)$row['id'] ?>">
                <button type="submit" class="btn btn-danger btn-sm">Hapus</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<p><a href="/ai-studio/rrp.php" class="btn btn-outline">⬅ Kembali ke Pembuat RPP</a></p>
</div>
</main>
</body>
</html>
