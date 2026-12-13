<?php
declare(strict_types=1);

/**
 * Shared helpers for AI Studio video validation, safe temp download, and Drive filename formatting.
 */

if (!function_exists('cg_ai_video_url_allowed')) {
    function cg_ai_video_url_allowed(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }
        if (in_array($host, ['fal.media', 'storage.googleapis.com'], true)) {
            return true;
        }
        $suffixes = ['.fal.media', '.fal.ai'];
        foreach ($suffixes as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('cg_ai_video_fetch_to_temp')) {
    function cg_ai_video_fetch_to_temp(string $url, int $maxBytes = 0): string
    {
        if (!cg_ai_video_url_allowed($url)) {
            throw new RuntimeException('Alamat video tidak valid.');
        }
        if (!extension_loaded('curl')) {
            throw new RuntimeException('Ekstensi PHP cURL belum aktif.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'cg_ai_');
        if ($tmp === false) {
            throw new RuntimeException('Tidak dapat membuat file sementara.');
        }
        $fp = fopen($tmp, 'wb');
        if ($fp === false) {
            @unlink($tmp);
            throw new RuntimeException('Tidak dapat menyiapkan file sementara.');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE            => $fp,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 3,
            CURLOPT_CONNECTTIMEOUT  => 20,
            CURLOPT_TIMEOUT         => 180,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FAILONERROR     => true,
        ]);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        $size = is_file($tmp) ? (int)filesize($tmp) : 0;
        if ($ok === false || $code < 200 || $code >= 300 || $size < 1) {
            @unlink($tmp);
            throw new RuntimeException('Pengambilan video gagal dari penyedia AI. ' . $error);
        }
        if ($maxBytes > 0 && $size > $maxBytes) {
            @unlink($tmp);
            throw new RuntimeException('Ukuran video melebihi batas unggahan Google Drive server.');
        }

        return $tmp;
    }
}

if (!function_exists('cg_safe_drive_filename')) {
    function cg_safe_drive_filename(string $raw, string $default = 'Dokumen_CloudGuru'): string
    {
        $clean = preg_replace('/[^\p{L}\p{N}\s\.\-_]/u', '_', $raw) ?? $raw;
        $clean = trim(preg_replace('/\s+/', '_', $clean) ?? $clean, '._- ');
        if ($clean === '') {
            $clean = $default;
        }
        if (function_exists('mb_substr')) {
            return mb_substr($clean, 0, 120, 'UTF-8');
        }
        return substr($clean, 0, 120);
    }
}
