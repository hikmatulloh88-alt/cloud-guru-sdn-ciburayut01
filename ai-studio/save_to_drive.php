<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
wajib_login_json();

require_once dirname(__DIR__) . '/includes/csrf.php';
require_once __DIR__ . '/_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function save_drive_reply(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    save_drive_reply(405, ['error' => 'Metode harus POST.']);
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input)) {
    save_drive_reply(400, ['error' => 'Data permintaan tidak valid.']);
}

cloudguru_csrf_require_valid_json((string)($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')));

try {
    require_once dirname(__DIR__) . '/config/google_drive_lib.php';
} catch (Throwable $e) {
    save_drive_reply(503, ['error' => $e->getMessage()]);
}

$userId = gdrive_user_id();
if ($userId < 1) {
    $userId = cg_current_user_id();
}
if ($userId < 1) {
    save_drive_reply(401, ['error' => 'Akun tidak terbaca. Silakan login ulang.']);
}

if (!function_exists('gdrive_is_configured') || !gdrive_is_configured()) {
    save_drive_reply(503, ['error' => 'Konfigurasi OAuth Google Drive belum disetel di server.']);
}

$action = trim((string)($input['action'] ?? ''));
$allowedFolders = ['perencanaan_folder_id', 'administrasi_folder_id', 'asesmen_folder_id', 'root_folder_id'];
$folderKey = trim((string)($input['folder'] ?? 'perencanaan_folder_id'));
if (!in_array($folderKey, $allowedFolders, true)) {
    $folderKey = 'perencanaan_folder_id';
}

try {
    $eff = gdrive_effective_connection($userId);
    if (empty($eff['connected'])) {
        save_drive_reply(400, ['error' => 'Google Drive belum terhubung. Hubungkan terlebih dahulu di menu Penyimpanan Saya.']);
    }

    gdrive_ensure_structure($userId);
    $st = $pdo->prepare('SELECT * FROM google_drive_connections WHERE user_id = ? LIMIT 1');
    $st->execute([$userId]);
    $conn = $st->fetch(PDO::FETCH_ASSOC);
    $parentId = (string)($conn[$folderKey] ?? $conn['root_folder_id'] ?? '');
    if ($parentId === '') {
        throw new RuntimeException('Folder Google Drive belum siap.');
    }

    if ($action === 'rpp') {
        $html = trim((string)($input['html'] ?? ''));
        if ($html === '') {
            save_drive_reply(422, ['error' => 'Hasil RPP masih kosong. Generate RPP terlebih dahulu.']);
        }
        if (strlen($html) > 2 * 1024 * 1024) {
            save_drive_reply(413, ['error' => 'Ukuran dokumen RPP terlalu besar.']);
        }

        $mapel = cg_safe_drive_filename((string)($input['mata_pelajaran'] ?? 'Mapel'), 'Mapel');
        $kelas = cg_safe_drive_filename((string)($input['kelas'] ?? 'Kelas'), 'Kelas');
        $fileName = 'RPP_' . $mapel . '_' . $kelas . '_' . date('Ymd_His') . '.doc';

        $wordDoc = "\xEF\xBB\xBF"
            . '<!doctype html><html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word">'
            . '<head><meta charset="utf-8"><style>'
            . 'body{font-family:Calibri,Arial,sans-serif;font-size:11.5pt;line-height:1.5;color:#111}'
            . 'h2{font-size:13pt;color:#1e3a8a;border-bottom:1.5pt solid #1e3a8a;padding-bottom:3pt}'
            . 'h3{font-size:11.5pt;color:#1e293b}'
            . 'table{width:100%;border-collapse:collapse;margin:8pt 0}'
            . 'th,td{border:1px solid #334155;padding:5pt 7pt;text-align:left;vertical-align:top}'
            . 'th{background:#f1f5f9}'
            . '</style></head><body>'
            . $html
            . '</body></html>';

        $tmp = tempnam(sys_get_temp_dir(), 'cg_rpp_');
        if ($tmp === false || file_put_contents($tmp, $wordDoc) === false) {
            if ($tmp !== false) @unlink($tmp);
            throw new RuntimeException('Tidak dapat menyiapkan file sementara RPP.');
        }

        try {
            $uploaded = gdrive_api(
                $userId,
                'POST',
                'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,mimeType,size,webViewLink',
                ['name' => $fileName, 'mimeType' => 'application/msword', 'parents' => [$parentId]],
                $tmp,
                'application/msword'
            );
        } finally {
            @unlink($tmp);
        }

        save_drive_reply(200, [
            'ok'          => true,
            'file_id'     => (string)($uploaded['id'] ?? ''),
            'file_name'   => (string)($uploaded['name'] ?? $fileName),
            'web_link'    => (string)($uploaded['webViewLink'] ?? ''),
            'folder'      => $folderKey,
            'storage_url' => '/storage/index.php?folder=' . rawurlencode($folderKey),
        ]);
    }

    if ($action === 'video') {
        $url = (string)($_SESSION['ai_studio_video_url'] ?? '');
        $expires = (int)($_SESSION['ai_studio_video_expires'] ?? 0);
        if ($url === '' || $expires < time()) {
            unset($_SESSION['ai_studio_video_url'], $_SESSION['ai_studio_video_expires']);
            save_drive_reply(410, ['error' => 'Video sementara sudah kedaluwarsa. Silakan generate ulang video AI.']);
        }

        $maxBytes = defined('GOOGLE_DRIVE_MAX_UPLOAD') ? (int)GOOGLE_DRIVE_MAX_UPLOAD : 26214400;
        $tmp = cg_ai_video_fetch_to_temp($url, $maxBytes);
        $titlePart = cg_safe_drive_filename((string)($input['title'] ?? 'Video_AI'), 'Video_AI');
        $fileName = 'CloudGuru_' . $titlePart . '_' . date('Ymd_His') . '.mp4';

        try {
            $uploaded = gdrive_api(
                $userId,
                'POST',
                'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,mimeType,size,webViewLink',
                ['name' => $fileName, 'mimeType' => 'video/mp4', 'parents' => [$parentId]],
                $tmp,
                'video/mp4'
            );
        } finally {
            @unlink($tmp);
        }

        save_drive_reply(200, [
            'ok'          => true,
            'file_id'     => (string)($uploaded['id'] ?? ''),
            'file_name'   => (string)($uploaded['name'] ?? $fileName),
            'web_link'    => (string)($uploaded['webViewLink'] ?? ''),
            'folder'      => $folderKey,
            'storage_url' => '/storage/index.php?folder=' . rawurlencode($folderKey),
        ]);
    }

    save_drive_reply(400, ['error' => 'Aksi penyimpanan tidak dikenali.']);
} catch (Throwable $e) {
    error_log('Cloud Guru AI Studio Drive save: ' . $e->getMessage());
    save_drive_reply(500, ['error' => $e->getMessage()]);
}
