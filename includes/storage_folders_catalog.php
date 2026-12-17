<?php
declare(strict_types=1);

/**
 * Katalog tunggal folder penyimpanan Cloud Guru (Ruang Kerja Guru + Dokumen Program & Mutu Sekolah).
 * Dipakai bersama oleh Google Drive helper, halaman Penyimpanan (/storage/), Dashboard, dan Sidebar.
 */

if (!function_exists('cg_storage_folders_catalog')) {
    function cg_storage_folders_catalog(): array
    {
        return [
            'root_folder_id' => [
                'key'         => 'root_folder_id',
                'group'       => 'workspace',
                'scope'       => 'personal',
                'column'      => 'root_folder_id',
                'label'       => 'Semua File',
                'short_label' => 'Semua File',
                'drive_name'  => '',
                'aliases'     => [],
                'desc'        => 'Seluruh berkas dan folder utama di ruang kerja Google Drive.',
                'badge'       => 'Utama',
                'tone'        => 'blue',
                'icon_key'    => 'folder',
            ],
            'administrasi_folder_id' => [
                'key'         => 'administrasi_folder_id',
                'group'       => 'workspace',
                'scope'       => 'personal',
                'column'      => 'administrasi_folder_id',
                'label'       => 'Administrasi Guru',
                'short_label' => 'Administrasi Guru',
                'drive_name'  => 'Administrasi Guru',
                'aliases'     => ['Administrasi Guru'],
                'desc'        => 'Perangkat ajar, daftar hadir, jurnal mengajar & berkas kelas.',
                'badge'       => 'Ruang Kerja',
                'tone'        => 'sky',
                'icon_key'    => 'briefcase',
            ],
            'perencanaan_folder_id' => [
                'key'         => 'perencanaan_folder_id',
                'group'       => 'workspace',
                'scope'       => 'personal',
                'column'      => 'perencanaan_folder_id',
                'label'       => 'Perencanaan',
                'short_label' => 'Perencanaan',
                'drive_name'  => 'Perencanaan',
                'aliases'     => ['Perencanaan'],
                'desc'        => 'Program Tahunan (Prota), Promes, Modul Ajar, RPP & ATP.',
                'badge'       => 'Ruang Kerja',
                'tone'        => 'emerald',
                'icon_key'    => 'calendar',
            ],
            'asesmen_folder_id' => [
                'key'         => 'asesmen_folder_id',
                'group'       => 'workspace',
                'scope'       => 'personal',
                'column'      => 'asesmen_folder_id',
                'label'       => 'Asesmen & Evaluasi',
                'short_label' => 'Asesmen',
                'drive_name'  => 'Asesmen',
                'aliases'     => ['Asesmen'],
                'desc'        => 'Kisi-kisi soal, instrumen penilaian & rekap hasil belajar.',
                'badge'       => 'Ruang Kerja',
                'tone'        => 'indigo',
                'icon_key'    => 'check-square',
            ],

            /* Folder Program & Dokumen Mutu Sekolah (dari struktur Google Drive sekolah) */
            'g7kaih_folder_id' => [
                'key'         => 'g7kaih_folder_id',
                'group'       => 'program',
                'scope'       => 'school',
                'column'      => null,
                'label'       => 'Data Pendukung G7KAIH',
                'short_label' => 'Data Pendukung G7KAIH',
                'drive_name'  => 'data pendukung G7KAIH',
                'aliases'     => ['data pendukung G7KAIH', 'Data Pendukung G7KAIH'],
                'desc'        => 'Dokumentasi & bukti dukung Gerakan 7 Kebiasaan Anak Indonesia Hebat.',
                'badge'       => 'Program Sekolah',
                'tone'        => 'amber',
                'icon_key'    => 'star',
            ],
            'digitalisasi_folder_id' => [
                'key'         => 'digitalisasi_folder_id',
                'group'       => 'program',
                'scope'       => 'school',
                'column'      => null,
                'label'       => 'Digitalisasi Pembelajaran di Satuan Pendidikan',
                'short_label' => 'Digitalisasi Pembelajaran',
                'drive_name'  => 'Digitalisasi pembelajaran di satuan pendidikan',
                'aliases'     => [
                    'Digitalisasi pembelajaran di satuan pendidikan',
                    'Digitalisasi Pembelajaran di Satuan Pendidikan',
                ],
                'desc'        => 'Perangkat, media ajar digital & implementasi pembelajaran berbasis TIK.',
                'badge'       => 'Transformasi',
                'tone'        => 'cyan',
                'icon_key'    => 'monitor',
            ],
            'ppk_pembiasaan_folder_id' => [
                'key'         => 'ppk_pembiasaan_folder_id',
                'group'       => 'program',
                'scope'       => 'school',
                'column'      => null,
                'label'       => 'Implementasi Penguatan Pendidikan Karakter melalui Pembiasaan di Satuan Pendidikan',
                'short_label' => 'Penguatan Karakter (PPK)',
                'drive_name'  => 'Implementasi Penguatan Pendidikan Karakter melalui Pembiasaan di Satuan Pendidikan',
                'aliases'     => [
                    'Implementasi Penguatan Pendidikan Karakter melalui Pembiasaan di Satuan Pendidikan',
                    'mplementasi Penguatan Pendidikan Karakter melalui Pembiasaan di Satuan Pendidikan',
                ],
                'desc'        => 'Program pembiasaan positif, profil pelajar & penguatan karakter siswa.',
                'badge'       => 'Karakter',
                'tone'        => 'teal',
                'icon_key'    => 'heart',
            ],
            'dapodik_2026_folder_id' => [
                'key'         => 'dapodik_2026_folder_id',
                'group'       => 'program',
                'scope'       => 'school',
                'column'      => null,
                'label'       => 'Pemantauan Kualitas Data Dapodik 2026',
                'short_label' => 'Kualitas Data Dapodik 2026',
                'drive_name'  => 'Pemantauan Kualitas data Dapodik 2026',
                'aliases'     => [
                    'Pemantauan Kualitas data Dapodik 2026',
                    'Pemantauan Kualitas Data Dapodik 2026',
                ],
                'desc'        => 'Monitoring, sinkronisasi, validasi & residu data Dapodik tahun 2026.',
                'badge'       => 'Dapodik 2026',
                'tone'        => 'violet',
                'icon_key'    => 'database',
            ],
            'spmi_2026_folder_id' => [
                'key'         => 'spmi_2026_folder_id',
                'group'       => 'program',
                'scope'       => 'school',
                'column'      => null,
                'label'       => 'Sistem Penjaminan Mutu Internal Tahun 2026',
                'short_label' => 'SPMI Tahun 2026',
                'drive_name'  => 'Sistem Penjaminan Mutu Internal Tahun 2026',
                'aliases'     => ['Sistem Penjaminan Mutu Internal Tahun 2026'],
                'desc'        => 'Dokumen evaluasi diri, perencanaan mutu & tindak lanjut SPMI 2026.',
                'badge'       => 'SPMI 2026',
                'tone'        => 'rose',
                'icon_key'    => 'shield',
            ],
            'sk_spmb_2026_folder_id' => [
                'key'         => 'sk_spmb_2026_folder_id',
                'group'       => 'program',
                'scope'       => 'school',
                'column'      => null,
                'label'       => 'SK SPMB 2026/2027',
                'short_label' => 'SK SPMB 2026/2027',
                'drive_name'  => 'SK SPMB 2026/2027',
                'aliases'     => ['SK SPMB 2026/2027'],
                'desc'        => 'Surat Keputusan panitia, juknis & berkas SPMB tahun ajaran 2026/2027.',
                'badge'       => 'SPMB 2026/2027',
                'tone'        => 'orange',
                'icon_key'    => 'file-text',
            ],
        ];
    }
}

if (!function_exists('cg_storage_folder_labels')) {
    function cg_storage_folder_labels(): array
    {
        $out = [];
        foreach (cg_storage_folders_catalog() as $k => $item) {
            $out[$k] = (string)$item['label'];
        }
        return $out;
    }
}

if (!function_exists('cg_storage_folder_svg')) {
    function cg_storage_folder_svg(string $iconKey): string
    {
        $svgs = [
            'folder'       => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/></svg>',
            'briefcase'    => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M3 12h18"/></svg>',
            'calendar'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/><path d="M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"/></svg>',
            'check-square' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>',
            'star'         => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
            'monitor'      => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>',
            'heart'        => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>',
            'database'     => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.66 4.03 3 9 3s9-1.34 9-3V5"/><path d="M3 12c0 1.66 4.03 3 9 3s9-1.34 9-3"/></svg>',
            'shield'       => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/></svg>',
            'file-text'    => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/></svg>',
        ];
        return $svgs[$iconKey] ?? $svgs['folder'];
    }
}
