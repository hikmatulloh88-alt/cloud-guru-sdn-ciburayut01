<?php
declare(strict_types=1);

/**
 * Widget Showcase Publik Kepala Sekolah, Guru, dan Tenaga Kependidikan:
 * - Menggabungkan data Master SICIBU (absensi_sd.guru + wali kelas) & Cloud Guru (teachers)
 * - Menampilkan hanya informasi publik aman (tanpa NIK / No. HP / Email / Alamat)
 * - Spotlight foto besar + strip geser anggota + modal Data Diri yang bisa di-slide antar anggota
 */

if (!function_exists('cg_teacher_classify_role')) {
    function cg_teacher_classify_role(string $position, string $jenisPtk = ''): array
    {
        $hay = strtolower(trim($position . ' ' . $jenisPtk));
        if (strpos($hay, 'kepala sekolah') !== false || strpos($hay, 'kepsek') !== false || strpos($hay, 'plt. kepala') !== false) {
            return ['group' => 'kepsek', 'order' => 0, 'badge' => 'Kepala Sekolah', 'icon' => '👑'];
        }
        if (
            strpos($hay, 'guru') !== false
            || strpos($hay, 'wali kelas') !== false
            || strpos($hay, 'pendidik') !== false
            || strpos($hay, 'pembina') !== false
        ) {
            return ['group' => 'guru', 'order' => 1, 'badge' => 'Guru / Pendidik', 'icon' => '👨‍🏫'];
        }
        return ['group' => 'tendik', 'order' => 2, 'badge' => 'Tenaga Kependidikan & Staf', 'icon' => '💼'];
    }
}

if (!function_exists('cg_collect_public_teachers')) {
    function cg_collect_public_teachers(PDO $pdo): array
    {
        $absRows = [];
        $waliMap = [];
        $absDb = function_exists('cg_connect_absensi_db') ? cg_connect_absensi_db() : null;

        if ($absDb instanceof mysqli) {
            try {
                // Ambil daftar wali kelas aktif jika tabel kelas tersedia
                $chkKls = @$absDb->query("SHOW TABLES LIKE 'kelas'");
                if ($chkKls && $chkKls->num_rows > 0) {
                    $kCols = [];
                    $rkc = @$absDb->query('SHOW COLUMNS FROM kelas');
                    if ($rkc) {
                        while ($c = $rkc->fetch_assoc()) {
                            $kCols[(string)$c['Field']] = true;
                        }
                    }
                    if (isset($kCols['id_wali_kelas']) && isset($kCols['nama_kelas'])) {
                        $kw = ['id_wali_kelas IS NOT NULL', 'id_wali_kelas > 0'];
                        if (isset($kCols['status'])) {
                            $kw[] = "(status IS NULL OR status='' OR LOWER(TRIM(status))='aktif')";
                        }
                        if (isset($kCols['school_id'])) {
                            $kw[] = '(school_id = 1 OR school_id IS NULL OR school_id = 0)';
                        }
                        $kOrder = isset($kCols['tingkat']) ? 'tingkat ASC, nama_kelas ASC' : 'nama_kelas ASC';
                        $qk = @$absDb->query('SELECT id_wali_kelas, nama_kelas FROM kelas WHERE ' . implode(' AND ', $kw) . ' ORDER BY ' . $kOrder);
                        if ($qk) {
                            while ($kr = $qk->fetch_assoc()) {
                                $gid = (int)($kr['id_wali_kelas'] ?? 0);
                                $nmKls = trim((string)($kr['nama_kelas'] ?? ''));
                                if ($gid > 0 && $nmKls !== '') {
                                    $waliMap[$gid][] = $nmKls;
                                }
                            }
                        }
                    }
                }

                $gCols = [];
                $rg = @$absDb->query('SHOW COLUMNS FROM guru');
                if ($rg) {
                    while ($c = $rg->fetch_assoc()) {
                        $gCols[(string)$c['Field']] = true;
                    }
                }
                if ($gCols) {
                    $where = [];
                    if (isset($gCols['status'])) {
                        $where[] = "(status IS NULL OR status='' OR LOWER(TRIM(status))='aktif')";
                    }
                    if (isset($gCols['school_id'])) {
                        $where[] = '(school_id = 1 OR school_id IS NULL OR school_id = 0)';
                    }
                    $orderCol = isset($gCols['nama']) ? 'nama' : (isset($gCols['name']) ? 'name' : 'id_guru');
                    $sql = 'SELECT * FROM guru'
                        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
                        . " ORDER BY
                            CASE
                              WHEN LOWER(COALESCE(jabatan,'')) LIKE '%kepala sekolah%' THEN 0
                              WHEN LOWER(COALESCE(jenis_ptk,'')) LIKE '%kepala sekolah%' THEN 0
                              ELSE 1
                            END,
                            `$orderCol` ASC, id_guru ASC
                          LIMIT 120";
                    $q = @$absDb->query($sql);
                    if ($q) {
                        while ($r = $q->fetch_assoc()) {
                            $absRows[] = $r;
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('cg_collect_public_teachers absensi: ' . $e->getMessage());
                $absRows = [];
            }
        }

        $cloudAll = [];
        $cloudByNip = [];
        $cloudByName = [];
        try {
            $qCloud = $pdo->query('SELECT * FROM teachers ORDER BY sort_order ASC, id ASC LIMIT 120');
            if ($qCloud) {
                while ($c = $qCloud->fetch(PDO::FETCH_ASSOC)) {
                    $cloudAll[] = $c;
                    $cNip = trim((string)($c['nip'] ?? ''));
                    $cName = strtolower(trim((string)($c['name'] ?? '')));
                    if ($cNip !== '' && !isset($cloudByNip[$cNip])) {
                        $cloudByNip[$cNip] = $c;
                    }
                    if ($cName !== '' && !isset($cloudByName[$cName])) {
                        $cloudByName[$cName] = $c;
                    }
                }
            }
        } catch (Throwable $e) {
            $cloudAll = [];
        }

        $merged = [];
        $usedCloudIds = [];

        foreach ($absRows as $r) {
            $name = trim((string)($r['nama'] ?? $r['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $idGuru = (int)($r['id_guru'] ?? 0);
            $nip = trim((string)($r['nip'] ?? ''));
            $match = ($nip !== '' && isset($cloudByNip[$nip]))
                ? $cloudByNip[$nip]
                : ($cloudByName[strtolower($name)] ?? null);

            if ($match) {
                if (isset($match['id'])) {
                    $usedCloudIds[(int)$match['id']] = true;
                }
                if (isset($match['is_active']) && (int)$match['is_active'] === 0) {
                    continue;
                }
            }

            $posRaw = trim((string)(($match['position'] ?? '') !== '' ? $match['position'] : ($r['jabatan'] ?? $r['jenis_ptk'] ?? 'Guru')));
            $waliList = ($idGuru > 0 && !empty($waliMap[$idGuru])) ? implode(', ', array_unique($waliMap[$idGuru])) : '';
            $positionDisplay = $posRaw !== '' ? $posRaw : 'Tenaga Pendidik';
            if ($waliList !== '' && stripos($positionDisplay, $waliList) === false) {
                $positionDisplay .= ' • Wali Kelas ' . $waliList;
            }

            $jenisPtk = trim((string)($r['jenis_ptk'] ?? ''));
            $subject = trim((string)($match['subject'] ?? ''));
            $status = trim((string)($r['status'] ?? 'Aktif')) ?: 'Aktif';
            $photoRaw = trim((string)(($match['photo'] ?? '') !== '' ? $match['photo'] : ($r['foto'] ?? '')));
            $photoUrl = function_exists('cg_resolve_teacher_photo') ? cg_resolve_teacher_photo($photoRaw) : '';
            $roleMeta = cg_teacher_classify_role($positionDisplay, $jenisPtk);

            $merged[] = [
                'name'       => $name,
                'nip'        => $nip,
                'nuptk'      => trim((string)($r['nuptk'] ?? ($match['nuptk'] ?? ''))),
                'position'   => $positionDisplay,
                'jenis_ptk'  => $jenisPtk !== '' ? $jenisPtk : ($subject !== '' ? $subject : $posRaw),
                'subject'    => $subject,
                'wali_kelas' => $waliList,
                'education'  => trim((string)($match['education'] ?? '')),
                'status'     => $status,
                'bio'        => trim((string)($match['bio'] ?? '')),
                'photo'      => $photoUrl,
                'role_group' => $roleMeta['group'],
                'role_order' => $roleMeta['order'],
                'role_badge' => $roleMeta['badge'],
                'role_icon'  => $roleMeta['icon'],
                'sort_order' => isset($match['sort_order']) ? (int)$match['sort_order'] : 9999,
            ];
        }

        foreach ($cloudAll as $c) {
            $cid = (int)($c['id'] ?? 0);
            if ($cid > 0 && isset($usedCloudIds[$cid])) {
                continue;
            }
            if (isset($c['is_active']) && (int)$c['is_active'] === 0) {
                continue;
            }
            $cName = trim((string)($c['name'] ?? ''));
            if ($cName === '') {
                continue;
            }
            $posRaw = trim((string)($c['position'] ?? '')) ?: 'Tenaga Pendidik';
            $subject = trim((string)($c['subject'] ?? ''));
            $photoUrl = function_exists('cg_resolve_teacher_photo') ? cg_resolve_teacher_photo((string)($c['photo'] ?? '')) : '';
            $roleMeta = cg_teacher_classify_role($posRaw, $subject);

            $merged[] = [
                'name'       => $cName,
                'nip'        => trim((string)($c['nip'] ?? '')),
                'nuptk'      => trim((string)($c['nuptk'] ?? '')),
                'position'   => $posRaw,
                'jenis_ptk'  => $subject !== '' ? $subject : $posRaw,
                'subject'    => $subject,
                'wali_kelas' => '',
                'education'  => trim((string)($c['education'] ?? '')),
                'status'     => ((int)($c['is_active'] ?? 1) === 1) ? 'Aktif' : 'Tidak Aktif',
                'bio'        => trim((string)($c['bio'] ?? '')),
                'photo'      => $photoUrl,
                'role_group' => $roleMeta['group'],
                'role_order' => $roleMeta['order'],
                'role_badge' => $roleMeta['badge'],
                'role_icon'  => $roleMeta['icon'],
                'sort_order' => isset($c['sort_order']) ? (int)$c['sort_order'] : 9999,
            ];
        }

        usort($merged, static function (array $a, array $b): int {
            if ($a['role_order'] !== $b['role_order']) {
                return $a['role_order'] <=> $b['role_order'];
            }
            if ($a['sort_order'] !== $b['sort_order']) {
                return $a['sort_order'] <=> $b['sort_order'];
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return $merged;
    }
}

if (!function_exists('cg_render_public_teachers_showcase')) {
    function cg_render_public_teachers_showcase(PDO $pdo): string
    {
        $members = cg_collect_public_teachers($pdo);
        if (!$members) {
            return '<div class="teachers-empty"><b>Profil Kepala Sekolah &amp; Guru belum tersedia.</b><span>Data akan tampil setelah profil diaktifkan pada Aplikasi Absensi atau menu Kelola Profil Guru.</span></div>';
        }

        static $instanceCounter = 0;
        $instanceCounter++;
        $uid = 'cgGuruShowcase_' . $instanceCounter;

        $counts = ['all' => count($members), 'kepsek' => 0, 'guru' => 0, 'tendik' => 0];
        foreach ($members as $m) {
            $g = $m['role_group'] ?? 'guru';
            if (isset($counts[$g])) {
                $counts[$g]++;
            }
        }

        $first = $members[0];
        $firstInitial = strtoupper(function_exists('mb_substr') ? mb_substr($first['name'], 0, 1, 'UTF-8') : substr($first['name'], 0, 1)) ?: 'G';

        ob_start();
        ?>
<div class="cg-guru-showcase" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>">
  <style>
    .cg-guru-showcase{margin-top:24px}
    .cg-guru-toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:20px}
    .cg-guru-filters{display:flex;flex-wrap:wrap;gap:8px}
    .cg-guru-search{width:min(290px,100%);height:40px;padding:0 14px;border-radius:999px;border:1px solid #d4e0ee;background:#fff;color:#0f172a;font:inherit;font-size:13px;outline:none}
    .cg-guru-search:focus{border-color:#0284c7;box-shadow:0 0 0 3px rgba(2,132,199,.15)}
    .cg-filter-pill{border:1px solid #d4e0ee;background:#fff;color:#334e68;border-radius:999px;padding:8px 15px;font-size:13px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:6px;transition:all .18s ease}
    .cg-filter-pill:hover{border-color:#1565c0;color:#1565c0;background:#f0f7ff}
    .cg-filter-pill.is-active{background:linear-gradient(135deg,#0b4f9c,#0284c7);color:#fff;border-color:transparent;box-shadow:0 8px 20px rgba(2,132,199,.24)}

    /* SPOTLIGHT STAGE FOTO BESAR */
    .cg-stage-card{position:relative;display:grid;grid-template-columns:minmax(290px,420px) minmax(0,1fr);gap:28px;align-items:stretch;background:linear-gradient(145deg,#ffffff,#f4f8fd);border:1px solid #dbe6f2;border-radius:26px;padding:24px;box-shadow:0 20px 48px rgba(15,35,68,.09);margin-bottom:26px;overflow:hidden}
    .cg-stage-photo-wrap{position:relative;border-radius:20px;overflow:hidden;min-height:420px;height:420px;background:linear-gradient(135deg,#dbeafe,#eff6ff);cursor:pointer;box-shadow:0 16px 36px rgba(15,35,68,.14)}
    .cg-stage-photo-wrap img{width:100%;height:100%;object-fit:cover;object-position:top center;display:block;transition:transform .35s ease}
    .cg-stage-photo-wrap:hover img{transform:scale(1.03)}
    .cg-stage-avatar-fallback{width:100%;height:100%;display:grid;place-items:center;font-size:96px;font-weight:800;color:#0b4f9c;background:linear-gradient(145deg,#dbeafe,#e0f2fe)}
    .cg-stage-photo-badge{position:absolute;left:14px;bottom:14px;right:14px;padding:10px 14px;border-radius:14px;background:rgba(10,25,47,.78);color:#fff!important;backdrop-filter:blur(10px);font-size:12.5px;font-weight:700;display:flex;align-items:center;justify-content:space-between;gap:8px}
    .cg-stage-photo-badge span{color:#fff!important}
    .cg-stage-info{display:flex;flex-direction:column;justify-content:space-between;gap:18px;min-width:0;padding:8px 4px}
    .cg-stage-top-meta{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
    .cg-role-tag{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:999px;background:#e0f2fe;color:#0369a1;font-size:12px;font-weight:800;letter-spacing:.03em;text-transform:uppercase}
    .cg-role-tag.is-kepsek{background:#fef3c7;color:#b45309}
    .cg-slide-counter{font-size:13px;font-weight:800;color:#64748b;padding:5px 12px;border-radius:999px;background:#eef4fb}
    .cg-stage-name{margin:10px 0 6px;font-size:clamp(24px,3.2vw,34px);line-height:1.18;font-weight:800;color:#0f172a}
    .cg-stage-position{font-size:16px;font-weight:700;color:#0284c7;margin-bottom:16px}
    .cg-stage-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-bottom:16px}
    .cg-fact-box{padding:11px 14px;border-radius:14px;background:#fff;border:1px solid #e2eaf3}
    .cg-fact-box small{display:block;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.04em}
    .cg-fact-box strong{display:block;margin-top:3px;font-size:14px;color:#0f172a;word-break:break-word}
    .cg-stage-bio-excerpt{margin:0;font-size:14px;line-height:1.65;color:#475569;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
    .cg-stage-controls{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding-top:14px;border-top:1px solid #e2eaf3}
    .cg-btn-detail{border:0;border-radius:14px;padding:13px 20px;font:inherit;font-size:14px;font-weight:800;cursor:pointer;background:linear-gradient(135deg,#0b4f9c,#0284c7);color:#fff!important;display:inline-flex;align-items:center;gap:8px;box-shadow:0 10px 24px rgba(2,132,199,.25);transition:transform .16s ease,box-shadow .16s ease}
    .cg-btn-detail:hover{transform:translateY(-2px);box-shadow:0 14px 28px rgba(2,132,199,.32)}
    .cg-nav-arrows{display:flex;align-items:center;gap:8px}
    .cg-arrow-btn{height:44px;padding:0 16px;border-radius:12px;border:1px solid #cbd5e1;background:#fff;color:#0f172a;font:inherit;font-size:13.5px;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px;transition:all .16s ease}
    .cg-arrow-btn:hover{border-color:#0284c7;color:#0284c7;background:#f0f9ff}

    /* STRIP SLIDE HORIZONTAL ANGGOTA */
    .cg-strip-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px;flex-wrap:wrap}
    .cg-strip-head h3{margin:0;font-size:17px;font-weight:800;color:#0f172a}
    .cg-strip-wrap{position:relative}
    .cg-strip-track{display:flex;gap:16px;overflow-x:auto;scroll-snap-type:x mandatory;scroll-behavior:smooth;padding:6px 2px 14px;-webkit-overflow-scrolling:touch;scrollbar-width:thin;scrollbar-color:#94a3b8 transparent}
    .cg-strip-track::-webkit-scrollbar{height:7px}
    .cg-strip-track::-webkit-scrollbar-thumb{background:#cbd5e1;border-radius:99px}
    .cg-member-slide{flex:0 0 248px;scroll-snap-align:start;background:#fff;border:2px solid #e2eaf3;border-radius:20px;overflow:hidden;box-shadow:0 10px 26px rgba(15,35,68,.06);display:flex;flex-direction:column;transition:transform .2s ease,border-color .2s ease,box-shadow .2s ease;cursor:pointer}
    .cg-member-slide:hover{transform:translateY(-4px);border-color:#38bdf8;box-shadow:0 16px 34px rgba(2,132,199,.14)}
    .cg-member-slide.is-current{border-color:#0284c7;box-shadow:0 14px 32px rgba(2,132,199,.2)}
    .cg-member-thumb{width:100%;height:260px;position:relative;overflow:hidden;background:linear-gradient(135deg,#eef5ff,#f8fafc)}
    .cg-member-thumb img{width:100%;height:100%;object-fit:cover;object-position:top center;display:block}
    .cg-member-thumb-fallback{width:100%;height:100%;display:grid;place-items:center;font-size:64px;font-weight:800;color:#0b4f9c}
    .cg-member-pill{position:absolute;top:10px;left:10px;padding:4px 10px;border-radius:999px;background:rgba(15,23,42,.76);color:#fff!important;font-size:11px;font-weight:800;backdrop-filter:blur(8px)}
    .cg-member-pill.is-kepsek{background:rgba(180,83,9,.92);color:#fff!important}
    .cg-member-body{padding:15px;display:flex;flex-direction:column;gap:6px;flex:1}
    .cg-member-body h4{margin:0;font-size:15.5px;line-height:1.3;font-weight:800;color:#0f172a}
    .cg-member-pos{font-size:12.5px;font-weight:700;color:#0284c7}
    .cg-member-cta{margin-top:auto;padding-top:8px}
    .cg-btn-card-bio{width:100%;border:1px solid #bfdbfe;background:#eff6ff;color:#0369a1;border-radius:10px;padding:9px 12px;font:inherit;font-size:12.5px;font-weight:800;cursor:pointer;transition:all .15s}
    .cg-btn-card-bio:hover{background:#0284c7;color:#fff;border-color:#0284c7}

    /* MODAL DATA DIRI + SLIDER ANTAR ANGGOTA */
    .cg-td-modal{position:fixed;inset:0;z-index:14000;display:none;align-items:center;justify-content:center;padding:18px;background:rgba(2,6,23,.78);backdrop-filter:blur(8px)}
    .cg-td-modal.is-open{display:flex}
    .cg-td-dialog{position:relative;width:min(880px,100%);max-height:92vh;overflow-y:auto;background:#fff;border-radius:26px;border:1px solid #dbe4f0;box-shadow:0 30px 70px rgba(2,6,23,.48);padding:26px;display:grid;grid-template-columns:minmax(240px,330px) minmax(0,1fr);gap:24px;align-items:start}
    .cg-td-close{position:absolute;top:14px;right:14px;width:40px;height:40px;border-radius:12px;border:1px solid #e2e8f0;background:#f8fafc;color:#0f172a;font-size:20px;font-weight:800;cursor:pointer;display:grid;place-items:center}
    .cg-td-close:hover{background:#fee2e2;color:#b91c1c;border-color:#fecaca}
    .cg-td-photo-box{border-radius:20px;overflow:hidden;height:390px;background:linear-gradient(135deg,#dbeafe,#eff6ff);box-shadow:0 14px 32px rgba(15,35,68,.15)}
    .cg-td-photo-box img{width:100%;height:100%;object-fit:cover;object-position:top center;display:block}
    .cg-td-photo-fallback{width:100%;height:100%;display:grid;place-items:center;font-size:88px;font-weight:800;color:#0b4f9c}
    .cg-td-info{padding-top:6px;min-width:0}
    .cg-td-info h3{margin:10px 0 4px;font-size:24px;line-height:1.22;font-weight:800;color:#0f172a;padding-right:36px}
    .cg-td-sub{font-size:15px;font-weight:700;color:#0284c7;margin-bottom:16px}
    .cg-td-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:16px}
    .cg-td-item{padding:11px 13px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0}
    .cg-td-item small{display:block;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase}
    .cg-td-item strong{display:block;margin-top:3px;font-size:13.5px;color:#0f172a;word-break:break-word}
    .cg-td-bio{padding:13px 15px;border-radius:14px;background:#f8fafc;border:1px solid #e2e8f0;font-size:13.5px;line-height:1.65;color:#334155;margin-bottom:16px}
    .cg-td-nav{display:flex;align-items:center;justify-content:space-between;gap:10px;padding-top:14px;border-top:1px solid #e2e8f0;flex-wrap:wrap}

    /* TEMA CYBER-ROBOTICS DARK MODE */
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-guru-search,
    html[data-theme="cyber"] .cg-guru-showcase .cg-guru-search,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-filter-pill:not(.is-active),
    html[data-theme="cyber"] .cg-guru-showcase .cg-filter-pill:not(.is-active),
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-arrow-btn,
    html[data-theme="cyber"] .cg-guru-showcase .cg-arrow-btn{background:rgba(15,28,48,.88)!important;border-color:rgba(0,229,255,.32)!important;color:#e2e8f0!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-filter-pill:hover,
    html[data-theme="cyber"] .cg-guru-showcase .cg-filter-pill:hover,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-arrow-btn:hover,
    html[data-theme="cyber"] .cg-guru-showcase .cg-arrow-btn:hover{border-color:#00e5ff!important;color:#00e5ff!important;background:rgba(0,229,255,.14)!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-filter-pill.is-active,
    html[data-theme="cyber"] .cg-guru-showcase .cg-filter-pill.is-active,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-btn-detail,
    html[data-theme="cyber"] .cg-guru-showcase .cg-btn-detail{background:linear-gradient(120deg,#00e5ff,#2979ff)!important;color:#041021!important;box-shadow:0 10px 26px rgba(0,229,255,.28)!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-stage-card,
    html[data-theme="cyber"] .cg-guru-showcase .cg-stage-card,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-member-slide,
    html[data-theme="cyber"] .cg-guru-showcase .cg-member-slide{background:linear-gradient(155deg,rgba(18,36,66,.78),rgba(10,21,40,.88))!important;border-color:rgba(0,229,255,.3)!important;color:#f8fafc!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-member-slide.is-current,
    html[data-theme="cyber"] .cg-guru-showcase .cg-member-slide.is-current{border-color:#00e5ff!important;box-shadow:0 0 26px rgba(0,229,255,.25)!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-stage-name,
    html[data-theme="cyber"] .cg-guru-showcase .cg-stage-name,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-strip-head h3,
    html[data-theme="cyber"] .cg-guru-showcase .cg-strip-head h3,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-member-body h4,
    html[data-theme="cyber"] .cg-guru-showcase .cg-member-body h4,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-fact-box strong,
    html[data-theme="cyber"] .cg-guru-showcase .cg-fact-box strong,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-info h3,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-info h3,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-item strong,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-item strong{color:#f8fafc!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-stage-position,
    html[data-theme="cyber"] .cg-guru-showcase .cg-stage-position,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-member-pos,
    html[data-theme="cyber"] .cg-guru-showcase .cg-member-pos,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-sub,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-sub{color:#00e5ff!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-role-tag,
    html[data-theme="cyber"] .cg-guru-showcase .cg-role-tag{background:rgba(0,229,255,.16)!important;color:#7dd3fc!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-role-tag.is-kepsek,
    html[data-theme="cyber"] .cg-guru-showcase .cg-role-tag.is-kepsek{background:rgba(245,158,11,.2)!important;color:#fde68a!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-fact-box,
    html[data-theme="cyber"] .cg-guru-showcase .cg-fact-box,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-item,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-item,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-bio,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-bio{background:rgba(9,19,36,.84)!important;border-color:rgba(0,229,255,.24)!important;color:#e2e8f0!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-fact-box small,
    html[data-theme="cyber"] .cg-guru-showcase .cg-fact-box small,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-item small,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-item small,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-stage-bio-excerpt,
    html[data-theme="cyber"] .cg-guru-showcase .cg-stage-bio-excerpt{color:#cbd5e1!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-slide-counter,
    html[data-theme="cyber"] .cg-guru-showcase .cg-slide-counter{background:rgba(0,229,255,.14)!important;color:#7dd3fc!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-stage-controls,
    html[data-theme="cyber"] .cg-guru-showcase .cg-stage-controls,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-nav,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-nav{border-color:rgba(0,229,255,.2)!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-btn-card-bio,
    html[data-theme="cyber"] .cg-guru-showcase .cg-btn-card-bio{background:rgba(0,229,255,.14)!important;border-color:rgba(0,229,255,.35)!important;color:#00e5ff!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-btn-card-bio:hover,
    html[data-theme="cyber"] .cg-guru-showcase .cg-btn-card-bio:hover{background:#00e5ff!important;color:#041021!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-stage-avatar-fallback,
    html[data-theme="cyber"] .cg-guru-showcase .cg-stage-avatar-fallback,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-member-thumb-fallback,
    html[data-theme="cyber"] .cg-guru-showcase .cg-member-thumb-fallback,
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-photo-fallback,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-photo-fallback{background:linear-gradient(135deg,#0d1e38,#14325c)!important;color:#7dd3fc!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-dialog,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-dialog{background:#0b172a!important;border-color:rgba(0,229,255,.35)!important;color:#f8fafc!important}
    html[data-public-theme="cyber"] .cg-guru-showcase .cg-td-close,
    html[data-theme="cyber"] .cg-guru-showcase .cg-td-close{background:#132440!important;border-color:rgba(0,229,255,.3)!important;color:#f8fafc!important}

    @media(max-width:860px){
      .cg-stage-card{grid-template-columns:1fr;padding:18px;gap:18px}
      .cg-stage-photo-wrap{height:360px;min-height:360px}
      .cg-td-dialog{grid-template-columns:1fr;padding:18px}
      .cg-td-photo-box{height:320px}
    }
    @media(max-width:540px){
      .cg-stage-photo-wrap{height:310px;min-height:310px}
      .cg-stage-facts,.cg-td-grid{grid-template-columns:1fr}
      .cg-member-slide{flex:0 0 218px}
      .cg-member-thumb{height:230px}
      .cg-stage-controls{flex-direction:column;align-items:stretch}
      .cg-btn-detail{justify-content:center}
      .cg-nav-arrows{justify-content:space-between}
    }
  </style>

  <div class="cg-guru-toolbar">
    <div class="cg-guru-filters" role="tablist" aria-label="Filter Kepala Sekolah, Guru, dan Staf">
      <button type="button" class="cg-filter-pill is-active" data-filter="all">👥 Semua (<?= $counts['all'] ?>)</button>
      <?php if ($counts['kepsek'] > 0): ?>
        <button type="button" class="cg-filter-pill" data-filter="kepsek">👑 Kepala Sekolah (<?= $counts['kepsek'] ?>)</button>
      <?php endif; ?>
      <?php if ($counts['guru'] > 0): ?>
        <button type="button" class="cg-filter-pill" data-filter="guru">👨‍🏫 Guru (<?= $counts['guru'] ?>)</button>
      <?php endif; ?>
      <?php if ($counts['tendik'] > 0): ?>
        <button type="button" class="cg-filter-pill" data-filter="tendik">💼 Lainnya / Staf (<?= $counts['tendik'] ?>)</button>
      <?php endif; ?>
    </div>
    <input type="search" class="cg-guru-search" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_search" placeholder="🔍 Cari nama, jabatan, NIP...">
  </div>

  <!-- STAGE FOTO BESAR UTAMA (BISA DI-SLIDE & KLIK DATA DIRI) -->
  <div class="cg-stage-card" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_stage">
    <div class="cg-stage-photo-wrap" data-open-bio="1" title="Klik untuk lihat Data Diri lengkap">
      <?php if ($first['photo'] !== ''): ?>
        <img id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_stageImg" src="<?= htmlspecialchars($first['photo'], ENT_QUOTES, 'UTF-8') ?>" alt="Foto <?= htmlspecialchars($first['name'], ENT_QUOTES, 'UTF-8') ?>">
      <?php else: ?>
        <div id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_stageImgFallback" class="cg-stage-avatar-fallback"><?= htmlspecialchars($firstInitial, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>
      <div class="cg-stage-photo-badge">
        <span>📷 Klik foto untuk Data Diri</span>
        <span>⇄ Geser slide</span>
      </div>
    </div>

    <div class="cg-stage-info">
      <div>
        <div class="cg-stage-top-meta">
          <span class="cg-role-tag <?= $first['role_group'] === 'kepsek' ? 'is-kepsek' : '' ?>" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_roleTag">
            <?= htmlspecialchars($first['role_icon'] . ' ' . $first['role_badge'], ENT_QUOTES, 'UTF-8') ?>
          </span>
          <span class="cg-slide-counter" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_counter">1 / <?= count($members) ?></span>
        </div>
        <h2 class="cg-stage-name" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_name"><?= htmlspecialchars($first['name'], ENT_QUOTES, 'UTF-8') ?></h2>
        <div class="cg-stage-position" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_pos"><?= htmlspecialchars($first['position'], ENT_QUOTES, 'UTF-8') ?></div>

        <div class="cg-stage-facts">
          <div class="cg-fact-box">
            <small>NIP</small>
            <strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_nip"><?= htmlspecialchars($first['nip'] ?: '—', ENT_QUOTES, 'UTF-8') ?></strong>
          </div>
          <div class="cg-fact-box">
            <small>NUPTK</small>
            <strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_nuptk"><?= htmlspecialchars($first['nuptk'] ?: '—', ENT_QUOTES, 'UTF-8') ?></strong>
          </div>
          <div class="cg-fact-box">
            <small>Jenis PTK / Bidang</small>
            <strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_ptk"><?= htmlspecialchars($first['jenis_ptk'] ?: '—', ENT_QUOTES, 'UTF-8') ?></strong>
          </div>
          <div class="cg-fact-box">
            <small>Status</small>
            <strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_status"><?= htmlspecialchars($first['status'] ?: 'Aktif', ENT_QUOTES, 'UTF-8') ?></strong>
          </div>
        </div>

        <p class="cg-stage-bio-excerpt" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_bioShort"><?= htmlspecialchars($first['bio'], ENT_QUOTES, 'UTF-8') ?></p>
      </div>

      <div class="cg-stage-controls">
        <button type="button" class="cg-btn-detail" data-open-bio="1">🪪 Klik Data Diri Lengkap</button>
        <div class="cg-nav-arrows">
          <button type="button" class="cg-arrow-btn" data-slide-prev="1" aria-label="Anggota sebelumnya">‹ Sebelumnya</button>
          <button type="button" class="cg-arrow-btn" data-slide-next="1" aria-label="Anggota berikutnya">Berikutnya ›</button>
        </div>
      </div>
    </div>
  </div>

  <!-- DAFTAR SLIDE HORIZONTAL SEMUA ANGGOTA -->
  <div class="cg-strip-head">
    <h3>📸 Daftar Kepala Sekolah, Guru &amp; Staf (<span id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_visibleCount"><?= count($members) ?></span>)</h3>
    <div class="cg-nav-arrows">
      <button type="button" class="cg-arrow-btn" data-strip-prev="1" title="Geser daftar ke kiri">‹ Geser</button>
      <button type="button" class="cg-arrow-btn" data-strip-next="1" title="Geser daftar ke kanan">Geser ›</button>
    </div>
  </div>

  <div class="cg-strip-wrap">
    <div class="cg-strip-track" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_track">
      <?php foreach ($members as $idx => $m):
        $mIni = strtoupper(function_exists('mb_substr') ? mb_substr($m['name'], 0, 1, 'UTF-8') : substr($m['name'], 0, 1)) ?: 'G';
      ?>
        <article class="cg-member-slide <?= $idx === 0 ? 'is-current' : '' ?>" data-member-idx="<?= $idx ?>" data-group="<?= htmlspecialchars($m['role_group'], ENT_QUOTES, 'UTF-8') ?>">
          <div class="cg-member-thumb">
            <?php if ($m['photo'] !== ''): ?>
              <img src="<?= htmlspecialchars($m['photo'], ENT_QUOTES, 'UTF-8') ?>" alt="Foto <?= htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
            <?php else: ?>
              <div class="cg-member-thumb-fallback"><?= htmlspecialchars($mIni, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <span class="cg-member-pill <?= $m['role_group'] === 'kepsek' ? 'is-kepsek' : '' ?>">
              <?= htmlspecialchars($m['role_icon'] . ' ' . ($m['role_group'] === 'kepsek' ? 'Kepala Sekolah' : ($m['role_group'] === 'guru' ? 'Guru' : 'Staf')), ENT_QUOTES, 'UTF-8') ?>
            </span>
          </div>
          <div class="cg-member-body">
            <h4><?= htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') ?></h4>
            <div class="cg-member-pos"><?= htmlspecialchars($m['position'], ENT_QUOTES, 'UTF-8') ?></div>
            <div class="cg-member-cta">
              <button type="button" class="cg-btn-card-bio" data-card-bio="<?= $idx ?>">🪪 Data Diri</button>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="teachers-empty" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_empty" style="display:none;margin-bottom:20px;">
    <b>Tidak ada anggota yang cocok dengan pencarian atau filter.</b>
    <span>Coba ubah kata kunci pencarian atau pilih kategori "Semua".</span>
  </div>

  <!-- MODAL DATA DIRI DENGAN NAVIGASI SLIDE -->
  <div class="cg-td-modal" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_modal" role="dialog" aria-modal="true" aria-hidden="true">
    <div class="cg-td-dialog" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_dialog">
      <button type="button" class="cg-td-close" data-modal-close="1" aria-label="Tutup">&times;</button>
      <div class="cg-td-photo-box" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mPhotoBox"></div>
      <div class="cg-td-info">
        <span class="cg-role-tag" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mRoleTag"></span>
        <h3 id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mName">-</h3>
        <div class="cg-td-sub" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mPos">-</div>
        <div class="cg-td-grid">
          <div class="cg-td-item"><small>NIP</small><strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mNip">—</strong></div>
          <div class="cg-td-item"><small>NUPTK</small><strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mNuptk">—</strong></div>
          <div class="cg-td-item"><small>Jenis PTK / Bidang</small><strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mPtk">—</strong></div>
          <div class="cg-td-item"><small>Status</small><strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mStatus">—</strong></div>
          <div class="cg-td-item" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mWaliWrap" style="display:none;"><small>Wali Kelas</small><strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mWali">—</strong></div>
          <div class="cg-td-item" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mEduWrap" style="display:none;"><small>Pendidikan</small><strong id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mEdu">—</strong></div>
        </div>
        <div class="cg-td-bio" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mBioWrap" style="display:none;"></div>
        <div class="cg-td-nav">
          <span class="cg-slide-counter" id="<?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?>_mCounter">1 / <?= count($members) ?></span>
          <div class="cg-nav-arrows">
            <button type="button" class="cg-arrow-btn" data-modal-prev="1">‹ Sebelumnya</button>
            <button type="button" class="cg-arrow-btn" data-modal-next="1">Berikutnya ›</button>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
(function(){
  var root = document.getElementById(<?= json_encode($uid) ?>);
  if (!root || root.dataset.cgInit === '1') return;
  root.dataset.cgInit = '1';

  var members = <?= json_encode($members, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
  if (!Array.isArray(members) || !members.length) return;

  var filteredIndices = members.map(function(_, idx){ return idx; });
  var posInFiltered = 0;

  var p = <?= json_encode($uid . '_') ?>;
  var stage = document.getElementById(p + 'stage');
  var track = document.getElementById(p + 'track');
  var modal = document.getElementById(p + 'modal');
  var dialog = document.getElementById(p + 'dialog');
  var visibleCountEl = document.getElementById(p + 'visibleCount');
  var searchEl = document.getElementById(p + 'search');
  var activeGroup = 'all';
  var searchQuery = '';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>'"]/g, function(c){
      return ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'})[c];
    });
  }
  function initialChar(name) {
    return String(name || 'G').trim().charAt(0).toUpperCase() || 'G';
  }
  function renderPhotoNode(container, m, fallbackClass) {
    if (!container) return;
    if (m.photo) {
      container.innerHTML = '<img src="' + esc(m.photo) + '" alt="Foto ' + esc(m.name) + '">';
    } else {
      container.innerHTML = '<div class="' + fallbackClass + '">' + esc(initialChar(m.name)) + '</div>';
    }
  }

  function currentMemberIndex() {
    if (!filteredIndices.length) return 0;
    return typeof filteredIndices[posInFiltered] !== 'undefined' ? filteredIndices[posInFiltered] : filteredIndices[0];
  }

  function syncStageAndModal() {
    if (!filteredIndices.length) return;
    var globalIdx = currentMemberIndex();
    var m = members[globalIdx];
    if (!m) return;

    var photoWrap = stage.querySelector('.cg-stage-photo-wrap');
    if (photoWrap) {
      var badge = photoWrap.querySelector('.cg-stage-photo-badge');
      var badgeHtml = badge ? badge.outerHTML : '';
      if (m.photo) {
        photoWrap.innerHTML = '<img src="' + esc(m.photo) + '" alt="Foto ' + esc(m.name) + '">' + badgeHtml;
      } else {
        photoWrap.innerHTML = '<div class="cg-stage-avatar-fallback">' + esc(initialChar(m.name)) + '</div>' + badgeHtml;
      }
    }

    var roleTag = document.getElementById(p + 'roleTag');
    if (roleTag) {
      roleTag.className = 'cg-role-tag' + (m.role_group === 'kepsek' ? ' is-kepsek' : '');
      roleTag.textContent = (m.role_icon || '') + ' ' + (m.role_badge || 'Guru');
    }
    var counter = document.getElementById(p + 'counter');
    if (counter) counter.textContent = (posInFiltered + 1) + ' / ' + filteredIndices.length;

    document.getElementById(p + 'name').textContent = m.name || '-';
    document.getElementById(p + 'pos').textContent = m.position || '-';
    document.getElementById(p + 'nip').textContent = m.nip || '—';
    document.getElementById(p + 'nuptk').textContent = m.nuptk || '—';
    document.getElementById(p + 'ptk').textContent = m.jenis_ptk || '—';
    document.getElementById(p + 'status').textContent = m.status || 'Aktif';
    var bioShort = document.getElementById(p + 'bioShort');
    if (bioShort) {
      bioShort.textContent = m.bio || '';
      bioShort.style.display = m.bio ? '' : 'none';
    }

    track.querySelectorAll('.cg-member-slide').forEach(function(card){
      var idx = parseInt(card.getAttribute('data-member-idx') || '-1', 10);
      var isMatch = (idx === globalIdx);
      card.classList.toggle('is-current', isMatch);
      if (isMatch && card.style.display !== 'none') {
        card.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'nearest' });
      }
    });

    if (modal && modal.classList.contains('is-open')) {
      populateModal(m);
    }
  }

  function populateModal(m) {
    renderPhotoNode(document.getElementById(p + 'mPhotoBox'), m, 'cg-td-photo-fallback');
    var mRole = document.getElementById(p + 'mRoleTag');
    mRole.className = 'cg-role-tag' + (m.role_group === 'kepsek' ? ' is-kepsek' : '');
    mRole.textContent = (m.role_icon || '') + ' ' + (m.role_badge || 'Guru');
    document.getElementById(p + 'mName').textContent = m.name || '-';
    document.getElementById(p + 'mPos').textContent = m.position || '-';
    document.getElementById(p + 'mNip').textContent = m.nip || '—';
    document.getElementById(p + 'mNuptk').textContent = m.nuptk || '—';
    document.getElementById(p + 'mPtk').textContent = m.jenis_ptk || '—';
    document.getElementById(p + 'mStatus').textContent = m.status || 'Aktif';

    var waliWrap = document.getElementById(p + 'mWaliWrap');
    if (waliWrap) {
      waliWrap.style.display = m.wali_kelas ? '' : 'none';
      document.getElementById(p + 'mWali').textContent = m.wali_kelas || '—';
    }
    var eduWrap = document.getElementById(p + 'mEduWrap');
    if (eduWrap) {
      eduWrap.style.display = m.education ? '' : 'none';
      document.getElementById(p + 'mEdu').textContent = m.education || '—';
    }
    var bioWrap = document.getElementById(p + 'mBioWrap');
    if (bioWrap) {
      bioWrap.style.display = m.bio ? '' : 'none';
      bioWrap.textContent = m.bio || '';
    }
    var mCounter = document.getElementById(p + 'mCounter');
    if (mCounter) mCounter.textContent = (posInFiltered + 1) + ' / ' + filteredIndices.length;
  }

  function stepSlide(delta) {
    if (!filteredIndices.length) return;
    posInFiltered = (posInFiltered + delta + filteredIndices.length) % filteredIndices.length;
    syncStageAndModal();
  }

  function openBioAt(globalIdx) {
    var fIdx = filteredIndices.indexOf(globalIdx);
    if (fIdx !== -1) posInFiltered = fIdx;
    syncStageAndModal();
    var m = members[currentMemberIndex()];
    if (m && modal) {
      populateModal(m);
      modal.classList.add('is-open');
      modal.setAttribute('aria-hidden', 'false');
    }
  }

  function closeModal() {
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
  }

  function applyFilter() {
    filteredIndices = [];
    track.querySelectorAll('.cg-member-slide').forEach(function(card){
      var idx = parseInt(card.getAttribute('data-member-idx') || '-1', 10);
      var cardGrp = card.getAttribute('data-group') || 'guru';
      var m = members[idx] || {};
      var hay = (String(m.name || '') + ' ' + String(m.position || '') + ' ' + String(m.nip || '') + ' ' + String(m.nuptk || '') + ' ' + String(m.jenis_ptk || '')).toLowerCase();
      var show = (activeGroup === 'all' || cardGrp === activeGroup) && (!searchQuery || hay.indexOf(searchQuery) !== -1);
      card.style.display = show ? '' : 'none';
      if (show && idx >= 0) filteredIndices.push(idx);
    });
    var hasAny = filteredIndices.length > 0;
    var emptyEl = document.getElementById(p + 'empty');
    if (stage) stage.style.display = hasAny ? '' : 'none';
    if (track && track.parentElement) track.parentElement.style.display = hasAny ? '' : 'none';
    if (emptyEl) emptyEl.style.display = hasAny ? 'none' : '';
    if (visibleCountEl) visibleCountEl.textContent = String(filteredIndices.length);
    posInFiltered = 0;
    if (hasAny) syncStageAndModal();
  }

  root.querySelectorAll('.cg-filter-pill').forEach(function(btn){
    btn.addEventListener('click', function(){
      activeGroup = btn.getAttribute('data-filter') || 'all';
      root.querySelectorAll('.cg-filter-pill').forEach(function(b){ b.classList.toggle('is-active', b === btn); });
      applyFilter();
    });
  });

  if (searchEl) {
    searchEl.addEventListener('input', function(){
      searchQuery = searchEl.value.trim().toLowerCase();
      applyFilter();
    });
  }

  root.addEventListener('click', function(e){
    if (e.target.closest('[data-slide-prev]') || e.target.closest('[data-modal-prev]')) {
      stepSlide(-1);
      return;
    }
    if (e.target.closest('[data-slide-next]') || e.target.closest('[data-modal-next]')) {
      stepSlide(1);
      return;
    }
    if (e.target.closest('[data-strip-prev]')) {
      track.scrollBy({ left: -300, behavior: 'smooth' });
      return;
    }
    if (e.target.closest('[data-strip-next]')) {
      track.scrollBy({ left: 300, behavior: 'smooth' });
      return;
    }
    var bioBtn = e.target.closest('[data-card-bio]');
    if (bioBtn) {
      e.stopPropagation();
      openBioAt(parseInt(bioBtn.getAttribute('data-card-bio') || '0', 10));
      return;
    }
    if (e.target.closest('[data-open-bio]')) {
      openBioAt(currentMemberIndex());
      return;
    }
    var card = e.target.closest('.cg-member-slide');
    if (card) {
      var idx = parseInt(card.getAttribute('data-member-idx') || '0', 10);
      openBioAt(idx);
      return;
    }
    if (e.target.closest('[data-modal-close]') || e.target === modal) {
      closeModal();
    }
  });

  document.addEventListener('keydown', function(e){
    if (!modal || !modal.classList.contains('is-open')) return;
    if (e.key === 'Escape') closeModal();
    else if (e.key === 'ArrowLeft') stepSlide(-1);
    else if (e.key === 'ArrowRight') stepSlide(1);
  });

  /* Swipe sentuh horizontal pada stage foto besar dan modal Data Diri */
  function attachSwipe(el) {
    if (!el) return;
    var sx = 0, sy = 0;
    el.addEventListener('touchstart', function(e){
      if (e.touches && e.touches.length === 1) {
        sx = e.touches[0].clientX;
        sy = e.touches[0].clientY;
      }
    }, { passive: true });
    el.addEventListener('touchend', function(e){
      if (!e.changedTouches || !e.changedTouches.length) return;
      var dx = e.changedTouches[0].clientX - sx;
      var dy = e.changedTouches[0].clientY - sy;
      if (Math.abs(dx) > 48 && Math.abs(dx) > Math.abs(dy) * 1.2) {
        stepSlide(dx < 0 ? 1 : -1);
      }
    }, { passive: true });
  }
  attachSwipe(stage);
  attachSwipe(dialog);
})();
</script>
        <?php
        return (string)ob_get_clean();
    }
}
