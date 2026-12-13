<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
wajib_login();
require_once dirname(__DIR__) . '/includes/csrf.php';
$csrfToken = cloudguru_csrf_token();
$userId = cg_current_user_id();
$defaultGuru = trim((string)($_SESSION['user_name'] ?? $_SESSION['nama'] ?? $_SESSION['nama_user'] ?? ''));

$daftarSumber = [];
try {
    require_once dirname(__DIR__) . '/config/database.php';
    if (isset($pdo) && $pdo instanceof PDO && $userId > 0) {
        $stmt = $pdo->prepare('SELECT id, nama_file_asli FROM rpp_sumber_belajar WHERE user_id = ? ORDER BY created_at DESC LIMIT 20');
        $stmt->execute([$userId]);
        $daftarSumber = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('RPP sumber fetch error: ' . $e->getMessage());
}

$daftarSumberHtml = '';
foreach ($daftarSumber as $s) {
    $daftarSumberHtml .= '<option value="' . (int)$s['id'] . '">'
        . htmlspecialchars((string)$s['nama_file_asli'], ENT_QUOTES, 'UTF-8')
        . '</option>';
}
?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI Studio — Pembuat RPP</title>
<link rel="icon" type="image/svg+xml" href="/assets/images/logo-sekolah-ciburayut.svg">
<script src="/assets/js/cg-theme.js?v=1"></script>
<link rel="stylesheet" href="/assets/css/glass-ui.css?v=4">
<link rel="stylesheet" href="/assets/css/cloud-guru-app.css?v=1">
<style>
:root{--ink:#0f172a;--muted:#64748b;--blue:#1d4ed8;}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;background:#f0f5fc;color:var(--ink);font:15px/1.55 'Plus Jakarta Sans',system-ui,sans-serif}
.cg-main-content{min-height:100vh;padding:30px 38px 64px}
.studio-shell{max-width:1120px;margin:0 auto}
.studio-hero{padding:30px 36px;border-radius:24px;background:linear-gradient(120deg,#091e42 0%,#143d82 54%,#2563eb 100%);color:#fff;margin-bottom:22px;display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap}
.studio-badge{display:inline-flex;gap:6px;padding:5px 11px;margin-bottom:10px;border-radius:999px;background:rgba(255,255,255,.15);font-size:11px;font-weight:800;color:#e0e7ff}
.studio-hero h1{margin:0;font-size:clamp(25px,3.6vw,36px);font-weight:800}
.studio-hero p{margin:8px 0 0;color:#dbeafe;font-size:14px;max-width:580px}
.hero-link{display:inline-flex;align-items:center;gap:8px;padding:11px 16px;border-radius:13px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.28);color:#fff;text-decoration:none;font-weight:700;font-size:13.5px}
.hero-link:hover{background:rgba(255,255,255,.24)}
.studio-grid{display:grid;grid-template-columns:1fr 1.15fr;gap:20px;align-items:start}
.card{border:1px solid #e2e8f0;border-radius:22px;padding:24px;background:#fff;box-shadow:0 14px 36px rgba(15,35,68,.06)}
.card h2{margin:0 0 4px;font-size:17.5px;font-weight:800}
.hint{color:var(--muted);font-size:12.5px;margin:0}
.field{display:flex;flex-direction:column;gap:7px;margin-top:14px}
.field-head{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
.field-link{font-size:12px;font-weight:700;color:#1d4ed8;text-decoration:none}
.field-link:hover{text-decoration:underline}
label{font-size:13px;font-weight:700;color:#1e293b}
input,select,textarea{width:100%;background:#fff;color:var(--ink);border:1px solid #cbd5e1;border-radius:12px;padding:11px 13px;font:inherit;font-size:13.5px}
input:focus,select:focus,textarea:focus{outline:none;border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.12)}
textarea{min-height:98px;resize:vertical}
.presets{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}
.preset-btn{border:1px solid #dbeafe;background:#eff6ff;color:#1e40af;border-radius:999px;padding:6px 11px;font-size:11.5px;font-weight:700;cursor:pointer}
.preset-btn:hover{background:#dbeafe}
.actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}
.hidden{display:none !important}
.primary-btn,.btn{border:0;border-radius:13px;background:linear-gradient(115deg,#1d4ed8,#2563eb);color:#fff;padding:12px 20px;font-weight:700;font-size:14px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:8px}
.primary-btn:hover,.btn:hover{transform:translateY(-1px)}
.primary-btn:disabled{opacity:.6;cursor:wait}
.outline-btn{border:1px solid #cbd5e1;background:#fff;color:#1e293b}
.outline-btn:hover{border-color:#2563eb}
.rrp-preview{border:1px solid #e2e8f0;border-radius:16px;background:#fff;padding:24px;min-height:420px;overflow:auto;font-size:13.5px;line-height:1.6}
.rrp-preview h2{font-size:16px;border-bottom:2px solid #1e3a8a;padding-bottom:6px;margin-top:18px;color:#1e3a8a}
.rrp-preview h3{font-size:14px;margin-top:14px;color:#334155}
.rrp-preview table{width:100%;border-collapse:collapse;margin:10px 0;font-size:12.5px}
.rrp-preview th,.rrp-preview td{border:1px solid #e2e8f0;padding:6px 8px;text-align:left;vertical-align:top}
.rrp-preview th{background:#f1f5f9;color:#475569;font-weight:700}
.rrp-preview ul{margin:6px 0 6px 18px;padding:0}
.rrp-preview li{margin:3px 0}
.status-panel{margin-top:14px;padding:14px;border-radius:14px;background:#f8fafc;border:1px solid #e2e8f0}
.status-text{font-size:13px;color:#334155;font-weight:600}
.result-area{margin-top:14px;display:none}
.empty-state{padding:36px 24px;text-align:center;color:#64748b;border:1px dashed #cbd5e1;border-radius:16px;margin-top:14px;background:#f8fafc}
.empty-state b{display:block;color:#1e293b;font-size:14.5px;margin:8px 0 4px}
@media(max-width:900px){.cg-main-content{padding:22px 18px 56px}.studio-grid{grid-template-columns:1fr}}
</style>
</head>
<body class="ai-studio-page">
<?php require_once dirname(__DIR__) . '/includes/sidebar.php'; ?>
<main class="cg-main-content">
<div class="studio-shell">
  <header class="studio-hero">
    <div>
      <div class="studio-badge">✦ AI STUDIO — PEMBUAT RPP</div>
      <h1>Pembuat Rencana Pelaksanaan Pembelajaran</h1>
      <p>Hasilkan RPP lengkap untuk kurikulum sekolah dasar dalam hitungan detik. Hasil dapat diunduh (.DOC) maupun dicetak langsung.</p>
    </div>
    <a class="hero-link" href="/ai-studio/sumber.php">📚 Kelola Buku Sumber</a>
  </header>

  <div class="studio-grid">
    <section class="card">
      <h2>1. Isi Data RPP</h2>
      <p class="hint">Semua kolom bertanda wajib diisi; kolom lain bersifat opsional.</p>
      <form id="rrpForm" novalidate>
        <input type="hidden" id="csrf_token" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <div class="field">
          <label for="sekolah">Nama Sekolah</label>
          <input id="sekolah" name="sekolah" value="SDN Ciburayut 01" required>
        </div>
        <div class="field">
          <label for="nama_guru">Nama Guru (opsional)</label>
          <input id="nama_guru" name="nama_guru" value="<?= htmlspecialchars($defaultGuru, ENT_QUOTES, 'UTF-8') ?>" placeholder="Nama lengkap dan gelar guru">
        </div>
        <div class="field">
          <label for="nip">NIP (opsional)</label>
          <input id="nip" name="nip" placeholder="Nomor Induk Pegawai">
        </div>
        <div class="field">
          <label for="mata_pelajaran">Mata Pelajaran *</label>
          <input id="mata_pelajaran" name="mata_pelajaran" placeholder="Contoh: IPAS, Matematika, Bahasa Indonesia" required>
        </div>
        <div class="field">
          <label for="kelas">Kelas *</label>
          <select id="kelas" name="kelas" required>
            <option value="">Pilih kelas</option>
            <option>Kelas 1</option>
            <option>Kelas 2</option>
            <option>Kelas 3</option>
            <option>Kelas 4</option>
            <option>Kelas 5</option>
            <option>Kelas 6</option>
          </select>
        </div>
        <div class="field">
          <label for="semester">Semester *</label>
          <select id="semester" name="semester" required>
            <option value="">Pilih semester</option>
            <option>Ganjil</option>
            <option>Genap</option>
          </select>
        </div>
        <div class="field">
          <label for="tema">Tema / Topik *</label>
          <input id="tema" name="tema" placeholder="Contoh: Hidup Berbhineka" required>
        </div>
        <div class="field">
          <label for="sub_tema">Sub Tema (opsional)</label>
          <input id="sub_tema" name="sub_tema" placeholder="Contoh: Keindahan Budaya di Daerah Saya">
        </div>
        <div class="field">
          <label for="materi">Materi Pokok *</label>
          <textarea id="materi" name="materi" placeholder="Contoh: Mengenal suku bangsa dan budaya di Indonesia" required></textarea>
        </div>
        <div class="field">
          <label for="alokasi_waktu">Alokasi Waktu</label>
          <input id="alokasi_waktu" name="alokasi_waktu" value="2 x 40 menit" placeholder="Contoh: 2 x 40 menit">
        </div>
        <div class="field">
          <label for="metode">Metode Pembelajaran (opsional)</label>
          <input id="metode" name="metode" placeholder="Contoh: Diskusi, Tanya Jawab, Demonstrasi">
          <div class="presets">
            <button type="button" class="preset-btn" data-val="Diskusi dan Tanya Jawab">💬 Diskusi</button>
            <button type="button" class="preset-btn" data-val="Demonstrasi dan Praktik">🎯 Demonstrasi</button>
            <button type="button" class="preset-btn" data-val="Pembelajaran Berbasis Proyek">🛠️ PBL</button>
          </div>
        </div>
        <div class="field">
          <label for="model_pembelajaran">Model Pembelajaran (opsional)</label>
          <input id="model_pembelajaran" name="model_pembelajaran" placeholder="Contoh: Problem Based Learning">
          <div class="presets">
            <button type="button" class="preset-btn" data-val="Problem Based Learning">🧩 PBL</button>
            <button type="button" class="preset-btn" data-val="Discovery Learning">🔍 Discovery</button>
            <button type="button" class="preset-btn" data-val="Cooperative Learning">🤝 Kooperatif</button>
          </div>
        </div>
        <div class="field">
          <div class="field-head">
            <label for="sumber_id">Sumber Belajar Tersimpan (opsional)</label>
            <a class="field-link" href="/ai-studio/sumber.php">+ Upload Buku Sumber</a>
          </div>
          <select id="sumber_id" name="sumber_id">
            <option value="">Pilih sumber yang sudah diupload</option>
            <?= $daftarSumberHtml ?>
          </select>
        </div>
        <div class="field">
          <label for="teks_sumber">Teks Sumber Tambahan (opsional)</label>
          <textarea id="teks_sumber" name="teks_sumber" placeholder="Salin bagian penting dari buku sumber..."></textarea>
        </div>
        <div class="field">
          <label for="sumber_belajar">Sumber Belajar Lainnya (opsional)</label>
          <input id="sumber_belajar" name="sumber_belajar" placeholder="Contoh: Buku paket, LKS, internet">
        </div>
        <div class="actions">
          <button id="generateRrp" class="primary-btn" type="button">✦ Generate RPP</button>
          <button type="button" id="resetFormBtn" class="btn outline-btn">🔄 Reset</button>
        </div>
      </form>
      <div id="rrpStatus" class="status-panel"><div id="rrpStatusText" class="status-text">Siap digunakan. Isi data di atas lalu klik Generate RPP.</div></div>
    </section>

    <section class="card">
      <h2>2. Hasil RPP <span id="rrpSourceBadge" class="cg-source-badge hidden"></span></h2>
      <p class="hint">Pratinjau RPP akan muncul di sini setelah proses generate selesai.</p>

      <div id="rrpEmpty" class="empty-state">
        <span style="font-size:34px" aria-hidden="true">📄</span>
        <b>Belum ada RPP yang dibuat</b>
        <small>Isi formulir sebelah kiri dan tekan Generate RPP.</small>
      </div>

      <div id="rrpResult" class="result-area rrp-preview"></div>

      <div id="rrpActions" class="actions hidden" style="margin-top:14px;">
        <button id="saveDriveRrp" class="btn" type="button">☁️ Simpan ke Google Drive</button>
        <a id="openDriveRrp" class="btn outline-btn hidden" href="/storage/index.php?folder=perencanaan_folder_id">📂 Buka di Drive</a>
        <button id="downloadRrp" class="btn outline-btn" type="button">⬇ Unduh .DOC</button>
        <button id="printRrp" class="btn outline-btn" type="button">🖨 Cetak / Simpan PDF</button>
        <button id="newRrp" class="btn outline-btn" type="button">📝 Buat Lagi</button>
      </div>
    </section>
  </div>
</div>
</main>

<script>
const form = document.getElementById('rrpForm');
const generateBtn = document.getElementById('generateRrp');
const resetFormBtn = document.getElementById('resetFormBtn');
const statusText = document.getElementById('rrpStatusText');
const rrpEmpty = document.getElementById('rrpEmpty');
const rrpResult = document.getElementById('rrpResult');
const rrpActions = document.getElementById('rrpActions');
const rrpSourceBadge = document.getElementById('rrpSourceBadge');
const saveDriveBtn = document.getElementById('saveDriveRrp');
const openDriveRrp = document.getElementById('openDriveRrp');
const downloadBtn = document.getElementById('downloadRrp');
const printBtn = document.getElementById('printRrp');
const newRrpBtn = document.getElementById('newRrp');
const csrfTokenInput = document.getElementById('csrf_token');

let currentRrpHtml = '';

document.querySelectorAll('.preset-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    const target = btn.closest('.field').querySelector('input, textarea');
    if (target) target.value = btn.getAttribute('data-val') || '';
  });
});

generateBtn.addEventListener('click', async () => {
  const formData = new FormData(form);
  const data = Object.fromEntries(formData.entries());

  if (!data.mata_pelajaran.trim() || !data.kelas || !data.semester || !data.tema.trim() || !data.materi.trim()) {
    statusText.textContent = '⚠ Mata Pelajaran, Kelas, Semester, Tema, dan Materi wajib diisi.';
    return;
  }

  generateBtn.disabled = true;
  generateBtn.textContent = '⏳ Sedang memproses...';
  statusText.textContent = 'Sedang menyusun RPP...';
  rrpActions.classList.add('hidden');

  try {
    const r = await fetch('generate_rrp.php', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      credentials: 'same-origin',
      body: JSON.stringify(data)
    });
    const rawText = await r.text();
    let d = null;
    try { d = JSON.parse(rawText); } catch (parseErr) {}
    if (!d) throw new Error('Respons server tidak valid (HTTP ' + r.status + ').');
    if (!r.ok) throw new Error(d.error || ('HTTP ' + r.status));
    if (!d.html) throw new Error('Hasil RPP tidak diterima dari server.');

    currentRrpHtml = d.html;
    rrpResult.innerHTML = d.html;
    rrpEmpty.style.display = 'none';
    rrpResult.style.display = 'block';
    rrpActions.classList.remove('hidden');
    openDriveRrp.classList.add('hidden');
    saveDriveBtn.disabled = false;
    saveDriveBtn.textContent = '☁️ Simpan ke Google Drive';
    if (d.source === 'ai') {
      rrpSourceBadge.textContent = '✨ Disusun AI';
      rrpSourceBadge.className = 'cg-source-badge';
      statusText.textContent = '✓ RPP berhasil disusun AI. Silakan simpan ke Drive, unduh, atau cetak.';
    } else {
      rrpSourceBadge.textContent = '📋 Template Terstruktur Lokal';
      rrpSourceBadge.className = 'cg-source-badge is-local';
      statusText.textContent = '✓ RPP tersusun (Template Lokal). Anda tetap bisa edit, simpan ke Drive, unduh .DOC, atau cetak.';
    }
    rrpSourceBadge.classList.remove('hidden');
  } catch (e) {
    statusText.textContent = '⚠ Gagal: ' + e.message;
  } finally {
    generateBtn.disabled = false;
    generateBtn.textContent = '✦ Generate RPP';
  }
});

downloadBtn.addEventListener('click', () => {
  if (!currentRrpHtml) return;
  const wordDoc = '<!doctype html><html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word"><head><meta charset="utf-8"><style>body{font-family:Calibri,Arial,sans-serif;font-size:11.5pt;line-height:1.5;color:#111}h2{font-size:13pt;color:#1e3a8a;border-bottom:1.5pt solid #1e3a8a;padding-bottom:3pt}h3{font-size:11.5pt;color:#1e293b}table{width:100%;border-collapse:collapse;margin:8pt 0}th,td{border:1px solid #334155;padding:5pt 7pt;text-align:left;vertical-align:top}th{background:#f1f5f9}</style></head><body>'
    + currentRrpHtml + '</body></html>';
  const blob = new Blob(['\ufeff' + wordDoc], {type: 'application/msword;charset=utf-8'});
  const url = URL.createObjectURL(blob);
  const safeMapel = (document.getElementById('mata_pelajaran').value || 'MataPelajaran').replace(/[^a-zA-Z0-9_-]+/g, '_');
  const safeKelas = (document.getElementById('kelas').value || 'Kelas').replace(/[^a-zA-Z0-9_-]+/g, '_');
  const a = document.createElement('a');
  a.href = url;
  a.download = 'RPP_' + safeMapel + '_' + safeKelas + '.doc';
  a.click();
  URL.revokeObjectURL(url);
});

printBtn.addEventListener('click', () => {
  if (!currentRrpHtml) return;
  const win = window.open('', '_blank');
  if (!win) {
    statusText.textContent = '⚠ Popup diblokir browser. Izinkan popup untuk mencetak RPP.';
    return;
  }
  win.document.write('<!doctype html><html><head><meta charset="utf-8"><title>Cetak RPP</title><style>body{font-family:Arial,sans-serif;font-size:12px;line-height:1.55;padding:20px;color:#000}table{width:100%;border-collapse:collapse;margin:10px 0}th,td{border:1px solid #000;padding:5px 7px;text-align:left;vertical-align:top}th{background:#f1f5f9}h2{border-bottom:2px solid #000;padding-bottom:4px;font-size:14px}h3{font-size:12.5px}</style></head><body>' + currentRrpHtml + '</body></html>');
  win.document.close();
  win.focus();
  setTimeout(() => { win.print(); }, 400);
});

saveDriveBtn.addEventListener('click', async () => {
  if (!currentRrpHtml) return;
  saveDriveBtn.disabled = true;
  saveDriveBtn.textContent = '⏳ Menyimpan ke Drive...';
  statusText.textContent = 'Mengunggah dokumen RPP ke folder Perencanaan Google Drive...';
  try {
    const r = await fetch('save_to_drive.php', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      credentials: 'same-origin',
      body: JSON.stringify({
        action: 'rpp',
        folder: 'perencanaan_folder_id',
        csrf_token: csrfTokenInput ? csrfTokenInput.value : '',
        mata_pelajaran: document.getElementById('mata_pelajaran').value,
        kelas: document.getElementById('kelas').value,
        tema: document.getElementById('tema').value,
        html: currentRrpHtml
      })
    });
    const d = await r.json();
    if (!r.ok || !d.ok) throw new Error((d && d.error) || ('HTTP ' + r.status));
    openDriveRrp.href = d.storage_url || '/storage/index.php?folder=perencanaan_folder_id';
    openDriveRrp.classList.remove('hidden');
    statusText.textContent = '✓ Tersimpan di Google Drive (Folder Perencanaan): ' + (d.file_name || 'RPP.doc');
    saveDriveBtn.textContent = '✓ Tersimpan di Drive';
  } catch (e) {
    statusText.textContent = '⚠ Gagal menyimpan ke Drive: ' + e.message;
    saveDriveBtn.disabled = false;
    saveDriveBtn.textContent = '☁️ Simpan ke Google Drive';
  }
});

function clearRppView() {
  form.reset();
  document.getElementById('sekolah').value = 'SDN Ciburayut 01';
  document.getElementById('nama_guru').value = <?= json_encode($defaultGuru, JSON_UNESCAPED_UNICODE) ?>;
  document.getElementById('alokasi_waktu').value = '2 x 40 menit';
  rrpResult.style.display = 'none';
  rrpEmpty.style.display = 'block';
  rrpActions.classList.add('hidden');
  rrpSourceBadge.classList.add('hidden');
  openDriveRrp.classList.add('hidden');
  saveDriveBtn.disabled = false;
  saveDriveBtn.textContent = '☁️ Simpan ke Google Drive';
  statusText.textContent = 'Siap digunakan. Isi data di atas lalu klik Generate RPP.';
  currentRrpHtml = '';
}
resetFormBtn.addEventListener('click', clearRppView);
newRrpBtn.addEventListener('click', clearRppView);
</script>
</body>
</html>
