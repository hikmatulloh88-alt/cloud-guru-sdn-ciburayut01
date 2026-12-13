<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$loggedIn = !empty($_SESSION['user_id']) || !empty($_SESSION['guru_id']) ||
            !empty($_SESSION['user']) || !empty($_SESSION['username']) ||
            !empty($_SESSION['logged_in']) || !empty($_SESSION['cloud_guru_user']);
if (!$loggedIn) {
    reply(401, ['error' => 'Sesi login tidak ditemukan. Silakan login ulang ke Cloud Guru.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405, ['error' => 'Metode harus POST.']);
}

$rawBody = file_get_contents('php://input');
$input = json_decode($rawBody ?: '', true);
if (!is_array($input)) {
    reply(400, ['error' => 'Data permintaan tidak valid.']);
}

$expectedCsrf = (string)($_SESSION['cloudguru_csrf_token'] ?? '');
$providedCsrf = (string)($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($expectedCsrf !== '' && ($providedCsrf === '' || !hash_equals($expectedCsrf, $providedCsrf))) {
    reply(403, ['error' => 'Token keamanan kedaluwarsa. Muat ulang halaman lalu coba lagi.']);
}

$userId   = (int)($_SESSION['user_id'] ?? $_SESSION['guru_id'] ?? 0);
$sekolah  = trim((string)($input['sekolah'] ?? 'SDN Ciburayut 01')) ?: 'SDN Ciburayut 01';
$namaGuru = trim((string)($input['nama_guru'] ?? ''));
$nip      = trim((string)($input['nip'] ?? ''));
$mapel    = trim((string)($input['mata_pelajaran'] ?? ''));
$kelas    = trim((string)($input['kelas'] ?? ''));
$semester = trim((string)($input['semester'] ?? ''));
$tema     = trim((string)($input['tema'] ?? ''));
$subTema  = trim((string)($input['sub_tema'] ?? ''));
$materi   = trim((string)($input['materi'] ?? ''));
$alokasi  = trim((string)($input['alokasi_waktu'] ?? '2 x 40 menit')) ?: '2 x 40 menit';
$metode   = trim((string)($input['metode'] ?? 'Diskusi dan Tanya Jawab')) ?: 'Diskusi dan Tanya Jawab';
$model    = trim((string)($input['model_pembelajaran'] ?? 'Problem Based Learning')) ?: 'Problem Based Learning';
$sumber   = trim((string)($input['sumber_belajar'] ?? 'Buku paket, LKS, sumber belajar lainnya')) ?: 'Buku paket, LKS, sumber belajar lainnya';
$sumberId = (int)($input['sumber_id'] ?? 0);
$teksSumber = trim((string)($input['teks_sumber'] ?? ''));

if ($mapel === '' || $kelas === '' || $semester === '' || $tema === '' || $materi === '') {
    reply(422, ['error' => 'Mata Pelajaran, Kelas, Semester, Tema, dan Materi Pokok wajib diisi.']);
}

/* Ambil teks ekstraksi dari buku sumber tersimpan jika dipilih */
$sumberNamaFile = '';
$teksSumberDb = '';
if ($sumberId > 0 && $userId > 0) {
    try {
        require_once dirname(__DIR__) . '/config/database.php';
        if (isset($pdo) && $pdo instanceof PDO) {
            $stmt = $pdo->prepare('SELECT nama_file_asli, extracted_text FROM rpp_sumber_belajar WHERE id = ? AND user_id = ? LIMIT 1');
            $stmt->execute([$sumberId, $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $sumberNamaFile = trim((string)($row['nama_file_asli'] ?? ''));
                $teksSumberDb = trim((string)($row['extracted_text'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        error_log('RPP sumber fetch error: ' . $e->getMessage());
    }
}

$apiKey = getenv('OPENAI_API_KEY') ?: '';
if ($apiKey === '') {
    $cfgPath = dirname(__DIR__) . '/config/ai_rpp.php';
    if (is_file($cfgPath)) {
        $cfg = require $cfgPath;
        if (is_array($cfg)) {
            $apiKey = trim((string)($cfg['openai_api_key'] ?? ''));
        }
    }
}

$html = '';
if ($apiKey !== '' && extension_loaded('curl')) {
    $refBuku = $teksSumberDb !== ''
        ? (function_exists('mb_substr') ? mb_substr($teksSumberDb, 0, 4000, 'UTF-8') : substr($teksSumberDb, 0, 4000))
        : '';
    $prompt = "Buatlah Rencana Pelaksanaan Pembelajaran (RPP) lengkap untuk sekolah dasar kurikulum Indonesia dengan format HTML.\n"
        . "Data:\n"
        . "- Sekolah: $sekolah\n"
        . "- Nama Guru: " . ($namaGuru !== '' ? $namaGuru : '-') . "\n"
        . "- NIP: " . ($nip !== '' ? $nip : '-') . "\n"
        . "- Mata Pelajaran: $mapel\n"
        . "- Kelas / Semester: $kelas / $semester\n"
        . "- Tema: $tema" . ($subTema !== '' ? " (Sub Tema: $subTema)" : '') . "\n"
        . "- Materi Pokok: $materi\n"
        . "- Alokasi Waktu: $alokasi\n"
        . "- Metode: $metode\n"
        . "- Model Pembelajaran: $model\n"
        . "- Sumber Belajar: $sumber" . ($sumberNamaFile !== '' ? " ($sumberNamaFile)" : '') . "\n"
        . "Sertakan: tabel identitas, tujuan pembelajaran, materi pokok, metode & model, langkah kegiatan (pendahuluan, inti, penutup), penilaian (pengetahuan, keterampilan, sikap), dan sumber belajar."
        . ($refBuku !== '' ? "\n\nBUKU SUMBER RUJUKAN:\n" . $refBuku : '')
        . ($teksSumber !== '' ? "\n\nCATATAN TAMBAHAN GURU:\n" . $teksSumber : '')
        . "\nOutput hanya potongan HTML bersih (tanpa tag <html>/<body> dan tanpa blok markdown ```).";

    $ch = curl_init('https://api.openai.com/v1/chat/completions');
    if ($ch !== false) {
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode([
                'model'       => 'gpt-4o-mini',
                'messages'    => [['role' => 'user', 'content' => $prompt]],
                'temperature' => 0.7,
            ]),
        ]);
        $res  = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (is_string($res) && $http >= 200 && $http < 300) {
            $dec = json_decode($res, true);
            if (is_array($dec) && !empty($dec['choices'][0]['message']['content'])) {
                $candidate = trim((string)$dec['choices'][0]['message']['content']);
                $candidate = preg_replace('/^```(?:html)?\s*|\s*```$/i', '', $candidate) ?? $candidate;
                $html = trim($candidate);
            }
        }
    }
}

if ($html === '') {
    $html = buildLocalRPP(
        $sekolah,
        $namaGuru,
        $nip,
        $mapel,
        $kelas,
        $semester,
        $tema,
        $subTema,
        $materi,
        $alokasi,
        $metode,
        $model,
        $sumber,
        $sumberNamaFile,
        $teksSumberDb,
        $teksSumber
    );
}

reply(200, ['html' => $html]);

function buildLocalRPP(
    string $s,
    string $ng,
    string $nip,
    string $m,
    string $k,
    string $sem,
    string $t,
    string $st,
    string $mat,
    string $alok,
    string $met,
    string $model,
    string $sum,
    string $sumberFile = '',
    string $sumberDb = '',
    string $teksSumber = ''
): string {
    $esc = static function (string $x): string {
        return htmlspecialchars($x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $cut = static function (string $x, int $max): string {
        $len = function_exists('mb_strlen') ? mb_strlen($x, 'UTF-8') : strlen($x);
        if ($len <= $max) return $x;
        return (function_exists('mb_substr') ? mb_substr($x, 0, $max, 'UTF-8') : substr($x, 0, $max)) . '...';
    };

    $guruRow = $ng !== '' ? '<tr><th>Nama Guru</th><td>' . $esc($ng) . '</td></tr>' : '';
    $nipRow  = $nip !== '' ? '<tr><th>NIP</th><td>' . $esc($nip) . '</td></tr>' : '';
    $subTemaRow = $st !== '' ? '<tr><th>Sub Tema</th><td>' . $esc($st) . '</td></tr>' : '';

    $sumberExtra = '';
    if ($sumberFile !== '') {
        $sumberExtra .= '<tr><th>File Buku Sumber</th><td>' . $esc($sumberFile) . '</td></tr>';
    }
    if ($sumberDb !== '') {
        $sumberExtra .= '<tr><th>Ringkasan Buku Sumber</th><td>' . nl2br($esc($cut($sumberDb, 1200))) . '</td></tr>';
    }
    if ($teksSumber !== '') {
        $sumberExtra .= '<tr><th>Catatan Tambahan Guru</th><td>' . nl2br($esc($cut($teksSumber, 1000))) . '</td></tr>';
    }

    $ttdGuru = $ng !== '' ? $esc($ng) : '________________________';
    $ttdNip  = $nip !== '' ? 'NIP. ' . $esc($nip) : 'NIP. ..............................';

    return <<<HTML
<div class="rrp-header" style="text-align:center;border-bottom:3px solid #1e3a8a;padding-bottom:12px;margin-bottom:16px;">
  <div style="font-size:11px;color:#64748b;letter-spacing:1px;text-transform:uppercase">Rencana Pelaksanaan Pembelajaran</div>
  <div style="font-size:20px;font-weight:800;color:#1e3a8a;margin-top:4px">RPP / Modul Ajar Harian</div>
  <div style="font-size:12px;color:#64748b;margin-top:2px">{$esc($s)} &bull; Kurikulum Sekolah Dasar</div>
</div>

<table>
  <tr><th style="width:30%">Satuan Pendidikan</th><td>{$esc($s)}</td></tr>
  {$guruRow}
  {$nipRow}
  <tr><th>Mata Pelajaran</th><td>{$esc($m)}</td></tr>
  <tr><th>Kelas / Semester</th><td>{$esc($k)} / {$esc($sem)}</td></tr>
  <tr><th>Tema / Topik</th><td>{$esc($t)}</td></tr>
  {$subTemaRow}
  <tr><th>Materi Pokok</th><td>{$esc($mat)}</td></tr>
  <tr><th>Alokasi Waktu</th><td>{$esc($alok)}</td></tr>
  <tr><th>Metode Pembelajaran</th><td>{$esc($met)}</td></tr>
  <tr><th>Model Pembelajaran</th><td>{$esc($model)}</td></tr>
  <tr><th>Sumber Belajar</th><td>{$esc($sum)}</td></tr>
  {$sumberExtra}
</table>

<h2>I. Tujuan Pembelajaran</h2>
<p>Setelah mengikuti rangkaian kegiatan pembelajaran, peserta didik diharapkan dapat:</p>
<ul>
  <li>Memahami konsep inti materi <strong>{$esc($mat)}</strong> sesuai tema <strong>{$esc($t)}</strong>.</li>
  <li>Mengaitkan dan menerapkan pengetahuan tentang {$esc($mat)} dalam kehidupan sehari-hari.</li>
  <li>Menunjukkan keaktifan, kerja sama, dan tanggung jawab selama proses belajar di kelas.</li>
</ul>

<h2>II. Materi Pokok</h2>
<p>{$esc($mat)}</p>

<h2>III. Metode dan Model Pembelajaran</h2>
<p><strong>Metode:</strong> {$esc($met)}</p>
<p><strong>Model:</strong> {$esc($model)}</p>

<h2>IV. Langkah-Langkah Kegiatan</h2>

<h3>A. Kegiatan Awal (&plusmn;10 menit)</h3>
<ul>
  <li>Guru membuka pembelajaran dengan salam, doa bersama, dan pemeriksaan kehadiran peserta didik.</li>
  <li>Guru memberikan apersepsi terkait tema <strong>{$esc($t)}</strong> untuk membangun kesiapan belajar siswa.</li>
  <li>Guru menyampaikan tujuan pembelajaran serta manfaat mempelajari materi {$esc($m)}.</li>
</ul>

<h3>B. Kegiatan Inti (Alokasi: {$esc($alok)})</h3>
<ul>
  <li>Guru memfasilitasi penyampaian materi pokok <strong>{$esc($mat)}</strong> menggunakan pendekatan {$esc($model)} dan metode {$esc($met)}.</li>
  <li>Peserta didik mengamati, menanya, dan berdiskusi secara aktif terkait konteks tema {$esc($t)}.</li>
  <li>Peserta didik menyelesaikan latihan/aktivitas kelompok maupun individu sesuai arahan guru.</li>
  <li>Guru membimbing, memberikan umpan balik, dan menguatkan pemahaman konsep peserta didik.</li>
</ul>

<h3>C. Kegiatan Penutup (&plusmn;10 menit)</h3>
<ul>
  <li>Guru bersama peserta didik menyimpulkan poin-poin penting dari materi {$esc($mat)}.</li>
  <li>Guru melakukan refleksi singkat bersama peserta didik mengenai pembelajaran hari ini.</li>
  <li>Guru memberikan tindak lanjut/penugasan ringan (jika diperlukan) dan menutup pelajaran dengan doa.</li>
</ul>

<h2>V. Penilaian (Asesmen)</h2>
<ul>
  <li><strong>Asesmen Pengetahuan:</strong> Tes tertulis, lisan, atau kuis pemahaman materi {$esc($mat)}.</li>
  <li><strong>Asesmen Keterampilan:</strong> Observasi unjuk kerja, praktik, dan presentasi hasil diskusi.</li>
  <li><strong>Asesmen Sikap:</strong> Pengamatan kedisiplinan, keaktifan, gotong royong, dan santun selama belajar.</li>
</ul>

<h2>VI. Sumber Belajar</h2>
<p>{$esc($sum)}</p>

<table style="margin-top:26px;border:0;width:100%;">
  <tr>
    <td style="border:0;width:55%"></td>
    <td style="border:0;text-align:center;">
      <div>Cigombong, ............................</div>
      <div>Guru Kelas / Mapel,</div>
      <div style="height:56px;"></div>
      <div><strong>{$ttdGuru}</strong></div>
      <div>{$ttdNip}</div>
    </td>
  </tr>
</table>

<div style="margin-top:18px;padding-top:10px;border-top:1px solid #e2e8f0;font-size:11px;color:#64748b;text-align:center;">
  Dihasilkan oleh AI Studio &mdash; Cloud Guru {$esc($s)}. Silakan sesuaikan kembali sebelum digunakan di kelas.
</div>
HTML;
}
