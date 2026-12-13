<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once __DIR__ . '/_helpers.php';

function download_error(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

if (!cg_has_login_session()) {
    download_error(401, 'Silakan login ulang ke Cloud Guru.');
}
if (cg_is_student_session()) {
    download_error(403, 'Akses ditolak. Fitur ini khusus Guru dan Tenaga Kependidikan.');
}

$url = (string)($_SESSION['ai_studio_video_url'] ?? '');
$expires = (int)($_SESSION['ai_studio_video_expires'] ?? 0);
if ($url === '' || $expires < time()) {
    unset($_SESSION['ai_studio_video_url'], $_SESSION['ai_studio_video_expires']);
    download_error(410, 'Video sementara sudah kedaluwarsa. Silakan generate ulang.');
}

try {
    $tmp = cg_ai_video_fetch_to_temp($url);
} catch (Throwable $e) {
    download_error(502, $e->getMessage());
}

header('Content-Type: video/mp4');
header('Content-Disposition: attachment; filename="cloud-guru-ai-video.mp4"');
header('Content-Length: ' . filesize($tmp));
header('Cache-Control: no-store, no-cache, must-revalidate');
readfile($tmp);
@unlink($tmp);
exit;
