<?php
declare(strict_types=1);

/*
 * Cloud Guru Visual Page Editor
 * Visual editing happens on the real public page inside a same-origin preview.
 * Drafts are isolated from published content until the administrator publishes.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once dirname(__DIR__) . '/includes/compat.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/config/database.php';

wajib_login();
$cgRole = strtolower(trim((string)($_SESSION['role'] ?? '')));
if (!in_array($cgRole, ['admin', 'administrator'], true)) {
    http_response_code(403);
    exit('Editor Visual hanya untuk Administrator.');
}
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');

function cgvb_e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function cgvb_json(int $status, array $data): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function cgvb_valid_slug(string $slug): bool {
    return (bool) preg_match('/^[a-z0-9][a-z0-9-]{0,118}[a-z0-9]$|^[a-z0-9]$/', $slug);
}
function cgvb_columns(PDO $pdo, string $table): array {
    $result = [];
    $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . '`');
    foreach ($stmt ?: [] as $row) {
        $result[(string)$row['Field']] = $row;
    }
    return $result;
}
function cgvb_first_col(array $columns, array $candidates): ?string {
    foreach ($candidates as $candidate) {
        if (isset($columns[$candidate])) return $candidate;
    }
    return null;
}
function cgvb_page_columns(PDO $pdo): array {
    return cgvb_columns($pdo, 'website_builder_pages');
}
function cgvb_page_row(PDO $pdo, string $slug): ?array {
    $cols = cgvb_page_columns($pdo);
    $slugCol = cgvb_first_col($cols, ['slug', 'page_slug', 'url_slug']);
    if (!$slugCol) return null;
    $q = $pdo->prepare('SELECT * FROM website_builder_pages WHERE `' . $slugCol . '` = ? LIMIT 1');
    $q->execute([$slug]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}
function cgvb_page_list(PDO $pdo): array {
    try {
        $cols = cgvb_page_columns($pdo);
        $slugCol = cgvb_first_col($cols, ['slug', 'page_slug', 'url_slug']);
        $titleCol = cgvb_first_col($cols, ['title', 'judul', 'page_title', 'name']);
        $defaultPages = [['slug'=>'home','title'=>'Beranda'],['slug'=>'profil','title'=>'Profil Sekolah'],['slug'=>'informasi','title'=>'Informasi'],['slug'=>'guru','title'=>'Profil Guru'],['slug'=>'galeri','title'=>'Galeri Sekolah'],['slug'=>'contact','title'=>'Kontak Sekolah']];
        if (!$slugCol || !$titleCol) return $defaultPages;
        $rows = $pdo->query('SELECT `' . $slugCol . '` AS page_slug, `' . $titleCol . '` AS page_title FROM website_builder_pages ORDER BY ' . (isset($cols['id']) ? 'id' : '`' . $titleCol . '`') . ' ASC')->fetchAll(PDO::FETCH_ASSOC);
        $pages = $defaultPages;
        foreach ($rows as $row) {
            $slug = strtolower(trim((string)($row['page_slug'] ?? '')));
            if (!cgvb_valid_slug($slug) || $slug === 'home') continue;
            $title = trim((string)($row['page_title'] ?? '')) ?: ucwords(str_replace('-', ' ', $slug));
            $pages[] = ['slug'=>$slug, 'title'=>$title];
        }
        $bySlug = [];
        foreach ($pages as $page) $bySlug[$page['slug']] = $page;
        return array_values($bySlug);
    } catch (Throwable $e) {
        error_log('Cloud Guru Visual Builder page list: ' . $e->getMessage());
        return [['slug'=>'home','title'=>'Beranda'],['slug'=>'profil','title'=>'Profil Sekolah'],['slug'=>'informasi','title'=>'Informasi'],['slug'=>'guru','title'=>'Profil Guru'],['slug'=>'galeri','title'=>'Galeri Sekolah'],['slug'=>'contact','title'=>'Kontak Sekolah']];
    }
}
function cgvb_published(PDO $pdo, string $slug): ?string {
    try {
        $cols = cgvb_columns($pdo, 'website_builder_published');
        $slugCol = cgvb_first_col($cols, ['page_slug', 'slug']);
        if (!$slugCol || !isset($cols['content'])) return null;
        $q = $pdo->prepare('SELECT content FROM website_builder_published WHERE `' . $slugCol . '`=? LIMIT 1');
        $q->execute([$slug]);
        $value = $q->fetchColumn();
        return is_string($value) && trim($value) !== '' ? $value : null;
    } catch (Throwable $e) {
        return null;
    }
}
function cgvb_ensure_drafts(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS website_builder_visual_drafts (
        page_slug VARCHAR(120) NOT NULL PRIMARY KEY,
        page_title VARCHAR(190) NOT NULL DEFAULT '',
        content_html LONGTEXT NOT NULL,
        hero_json TEXT NULL,
        updated_by INT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function cgvb_get_draft(PDO $pdo, string $slug): ?array {
    try {
        $q = $pdo->prepare('SELECT page_title, content_html, hero_json, updated_at FROM website_builder_visual_drafts WHERE page_slug=? LIMIT 1');
        $q->execute([$slug]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}
function cgvb_safe_url(string $url, bool $image = false): string {
    $url = trim($url);
    if ($url === '') return '';
    if (preg_match('#^https?://#i', $url)) return $url;
    if (preg_match('#^(javascript|data|vbscript):#i', $url)) return '';
    if (str_starts_with($url, '/') || str_starts_with($url, '#') || str_starts_with($url, '?')) return $url;
    if (!$image && preg_match('#^(mailto|tel):#i', $url)) return $url;
    if (preg_match('#^[a-z0-9][a-z0-9/_\.-]*$#i', $url)) return '/' . ltrim($url, '/');
    return '';
}
function cgvb_sanitize_html(string $html): string {
    $html = trim($html);
    if ($html === '') return '';
    if (strlen($html) > 700000) {
        throw new RuntimeException('Konten terlalu besar. Kurangi jumlah gambar atau blok pada halaman.');
    }
    if (!class_exists('DOMDocument')) {
        // Safe fallback: remove executable elements and inline event attributes.
        $html = preg_replace('#<(script|iframe|object|embed|form|input|button|textarea|select|link|meta)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? '';
        $html = preg_replace('#<(script|iframe|object|embed|form|input|button|textarea|select|link|meta)\b[^>]*/?>#is', '', $html) ?? '';
        $html = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\x27[^\x27]*\x27|[^\s>]+)/i', '', $html) ?? '';
        return $html;
    }
    $allowed = array_flip(['section','div','span','h1','h2','h3','h4','h5','h6','p','br','hr','strong','b','em','i','u','s','small','ul','ol','li','a','img','figure','figcaption','blockquote','table','thead','tbody','tr','th','td','details','summary','article']);
    $allowedAttrs = array_flip(['class','id','href','src','alt','title','target','rel','style','width','height','loading','role','aria-label','aria-hidden','colspan','rowspan']);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?><div id="cgvb-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $root = null;
    foreach ($dom->getElementsByTagName('div') as $div) {
        if ($div->getAttribute('id') === 'cgvb-root') { $root = $div; break; }
    }
    if (!$root) return '';
    $walk = function(DOMNode $node) use (&$walk, $allowed, $allowedAttrs): void {
        for ($child = $node->firstChild; $child;) {
            $next = $child->nextSibling;
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (!isset($allowed[$tag])) {
                    if (in_array($tag, ['script','style','iframe','object','embed','form','input','button','textarea','select','link','meta','svg','math'], true)) {
                        $node->removeChild($child);
                    } else {
                        while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                        $node->removeChild($child);
                    }
                } else {
                    $remove = [];
                    foreach ($child->attributes as $attr) {
                        $name = strtolower($attr->name);
                        if (str_starts_with($name, 'on') || $name === 'contenteditable' || str_starts_with($name, 'data-cgvb-')) {
                            $remove[] = $name; continue;
                        }
                        if (!isset($allowedAttrs[$name]) && !str_starts_with($name, 'data-')) {
                            $remove[] = $name; continue;
                        }
                        if (in_array($name, ['href','src'], true)) {
                            $isImage = ($tag === 'img' && $name === 'src');
                            $safe = cgvb_safe_url((string)$attr->value, $isImage);
                            if ($safe === '') { $remove[] = $name; } else { $child->setAttribute($name, $safe); }
                        }
                        if ($name === 'style' && preg_match('/expression\s*\(|javascript:|vbscript:|url\s*\(\s*[\x22\x27]?\s*(data:|javascript:)/i', (string)$attr->value)) {
                            $remove[] = $name;
                        }
                    }
                    foreach (array_unique($remove) as $name) $child->removeAttribute($name);
                    if ($tag === 'a' && strtolower($child->getAttribute('target')) === '_blank') $child->setAttribute('rel', 'noopener noreferrer');
                    $walk($child);
                }
            }
            $child = $next;
        }
    };
    $walk($root);
    $out = '';
    foreach ($root->childNodes as $child) $out .= $dom->saveHTML($child);
    return $out;
}
function cgvb_store_draft(PDO $pdo, string $slug, string $title, string $html, ?array $hero, int $userId): void {
    cgvb_ensure_drafts($pdo);
    $heroJson = $hero ? json_encode($hero, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
    $q = $pdo->prepare("INSERT INTO website_builder_visual_drafts (page_slug,page_title,content_html,hero_json,updated_by)
        VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE page_title=VALUES(page_title), content_html=VALUES(content_html), hero_json=VALUES(hero_json), updated_by=VALUES(updated_by), updated_at=CURRENT_TIMESTAMP");
    $q->execute([$slug, $title, $html, $heroJson, $userId > 0 ? $userId : null]);
}
function cgvb_publish_html(PDO $pdo, string $slug, string $html, string $title): void {
    $cols = cgvb_columns($pdo, 'website_builder_published');
    $slugCol = cgvb_first_col($cols, ['page_slug', 'slug']);
    if (!$slugCol || !isset($cols['content'])) {
        throw new RuntimeException('Struktur tabel website_builder_published tidak memiliki kolom slug/content yang diperlukan.');
    }
    $exist = $pdo->prepare('SELECT 1 FROM website_builder_published WHERE `' . $slugCol . '`=? LIMIT 1');
    $exist->execute([$slug]);
    $hasRow = (bool)$exist->fetchColumn();
    $now = date('Y-m-d H:i:s');
    if ($hasRow) {
        $sets = ['content=?'];
        $params = [$html];
        foreach (['updated_at','published_at'] as $timeCol) {
            if (isset($cols[$timeCol])) { $sets[] = '`' . $timeCol . '`=?'; $params[] = $now; }
        }
        $params[] = $slug;
        $q = $pdo->prepare('UPDATE website_builder_published SET ' . implode(', ', $sets) . ' WHERE `' . $slugCol . '`=?');
        $q->execute($params);
    } else {
        $values = [$slugCol => $slug, 'content' => $html];
        foreach ($cols as $name => $meta) {
            if (isset($values[$name]) || ($meta['Default'] !== null) || $meta['Null'] === 'YES' || strpos((string)$meta['Extra'], 'auto_increment') !== false) continue;
            if (in_array($name, ['created_at','updated_at','published_at'], true)) $values[$name] = $now;
            elseif (in_array($name, ['title','judul','page_title'], true)) $values[$name] = $title;
            elseif (in_array($name, ['status','state'], true)) $values[$name] = 'published';
            elseif (in_array($name, ['created_by','updated_by','user_id','id_user'], true)) $values[$name] = (int)($_SESSION['user_id'] ?? 0);
            else throw new RuntimeException('Kolom wajib "' . $name . '" pada tabel halaman belum dikenali; publikasi dihentikan agar data tidak rusak.');
        }
        $names = array_keys($values);
        $quoted = array_map(fn($n) => '`' . $n . '`', $names);
        $marks = implode(',', array_fill(0, count($names), '?'));
        $q = $pdo->prepare('INSERT INTO website_builder_published (' . implode(',', $quoted) . ') VALUES (' . $marks . ')');
        $q->execute(array_values($values));
    }
}
function cgvb_update_page_status(PDO $pdo, string $slug, string $title): void {
    try {
        $cols = cgvb_page_columns($pdo);
        $slugCol = cgvb_first_col($cols, ['slug','page_slug','url_slug']);
        if (!$slugCol) return;
        $sets = [];
        $params = [];
        if (isset($cols['status'])) { $sets[] = '`status`=?'; $params[] = 'published'; }
        if (isset($cols['updated_at'])) { $sets[] = '`updated_at`=?'; $params[] = date('Y-m-d H:i:s'); }
        if ($slug !== 'home') {
            $titleCol = cgvb_first_col($cols, ['title','judul','page_title','name']);
            if ($titleCol && trim($title) !== '') { $sets[] = '`' . $titleCol . '`=?'; $params[] = $title; }
        }
        if ($sets) {
            $params[] = $slug;
            $q = $pdo->prepare('UPDATE website_builder_pages SET ' . implode(', ', $sets) . ' WHERE `' . $slugCol . '`=?');
            $q->execute($params);
        }
    } catch (Throwable $e) {
        error_log('Cloud Guru visual builder page status: ' . $e->getMessage());
    }
}
function cgvb_store_hero_settings(PDO $pdo, array $hero): void {
    $allowed = [
        'hero_image' => cgvb_safe_url((string)($hero['image'] ?? ''), true),
        'hero_eyebrow' => trim((string)($hero['eyebrow'] ?? '')),
        'hero_title' => trim((string)($hero['title'] ?? '')),
        'hero_subtitle' => trim((string)($hero['subtitle'] ?? '')),
        'hero_button_text' => trim((string)($hero['button_text'] ?? '')),
        'hero_button_url' => cgvb_safe_url((string)($hero['button_url'] ?? '')),
        'hero_button2_text' => trim((string)($hero['button2_text'] ?? '')),
        'hero_button2_url' => cgvb_safe_url((string)($hero['button2_url'] ?? '')),
    ];
    $cols = cgvb_columns($pdo, 'website_builder_settings');
    if (!isset($cols['setting_key'], $cols['setting_value'])) {
        throw new RuntimeException('Tabel pengaturan website tidak memiliki kolom setting_key/setting_value.');
    }
    $find = $pdo->prepare('SELECT 1 FROM website_builder_settings WHERE setting_key=? LIMIT 1');
    $update = $pdo->prepare('UPDATE website_builder_settings SET setting_value=? WHERE setting_key=?');
    $insert = $pdo->prepare('INSERT INTO website_builder_settings (setting_key,setting_value) VALUES (?,?)');
    foreach ($allowed as $key => $value) {
        if (in_array($key, ['hero_eyebrow','hero_title','hero_subtitle','hero_button_text','hero_button_url','hero_button2_text','hero_button2_url'], true) && $value === '') continue;
        $find->execute([$key]);
        if ($find->fetchColumn()) $update->execute([$value, $key]);
        else $insert->execute([$key, $value]);
    }
}
function cgvb_safe_page_payload(PDO $pdo, string $slug, string $title, int $userId): void {
    $action = (string)($_POST['action'] ?? '');
    $postedSlug = strtolower(trim((string)($_POST['page_slug'] ?? $slug)));
    if (!cgvb_valid_slug($postedSlug)) cgvb_json(400, ['ok'=>false,'message'=>'Alamat halaman tidak valid.']);
    if ($action === 'create_page') {
        $newTitle = trim((string)($_POST['new_title'] ?? ''));
        $newSlug = strtolower(trim((string)($_POST['new_slug'] ?? '')));
        if ($newTitle === '' || mb_strlen($newTitle, 'UTF-8') > 180 || !cgvb_valid_slug($newSlug)) {
            cgvb_json(400, ['ok'=>false,'message'=>'Isi judul dan alamat halaman (huruf kecil, angka, dan tanda hubung).']);
        }
        $cols = cgvb_page_columns($pdo);
        $slugCol = cgvb_first_col($cols, ['slug','page_slug','url_slug']);
        $titleCol = cgvb_first_col($cols, ['title','judul','page_title','name']);
        if (!$slugCol || !$titleCol) cgvb_json(500, ['ok'=>false,'message'=>'Struktur tabel halaman tidak cocok. Halaman baru belum dibuat.']);
        $existing = $pdo->prepare('SELECT 1 FROM website_builder_pages WHERE `' . $slugCol . '`=? LIMIT 1');
        $existing->execute([$newSlug]);
        if ($existing->fetchColumn() || in_array($newSlug, ['home','profil','informasi','guru','galeri','contact'], true)) cgvb_json(409, ['ok'=>false,'message'=>'Alamat halaman sudah dipakai oleh halaman bawaan atau halaman lain. Pilih slug lain.']);
        $values = [$slugCol=>$newSlug, $titleCol=>$newTitle];
        foreach ($cols as $name => $meta) {
            if (isset($values[$name]) || $meta['Default'] !== null || $meta['Null'] === 'YES' || strpos((string)$meta['Extra'],'auto_increment') !== false) continue;
            if (in_array($name,['small_label','label_small','eyebrow','label'],true)) $values[$name]='HALAMAN SEKOLAH';
            elseif (in_array($name,['intro','pengantar','subtitle','description','deskripsi','content','isi','body','html','image_url','gambar_url'],true)) $values[$name]='';
            elseif (in_array($name,['status','state'],true)) $values[$name]='draft';
            elseif (in_array($name,['created_at','updated_at'],true)) $values[$name]=date('Y-m-d H:i:s');
            elseif (in_array($name,['created_by','user_id','id_user'],true)) $values[$name]=$userId;
            elseif (in_array($name,['sort_order','urutan','position'],true)) $values[$name]=0;
            else cgvb_json(500, ['ok'=>false,'message'=>'Kolom wajib "' . $name . '" belum dikenali. Halaman baru tidak dibuat.']);
        }
        try {
            $names = array_keys($values);
            $quoted = array_map(fn($n) => '`'.$n.'`', $names);
            $q = $pdo->prepare('INSERT INTO website_builder_pages (' . implode(',', $quoted) . ') VALUES (' . implode(',', array_fill(0,count($names),'?')) . ')');
            $q->execute(array_values($values));
            cgvb_ensure_drafts($pdo);
            $starter = '<section class="public-page-section" style="max-width:1100px;margin:40px auto;padding:0 24px"><div class="eyebrow">HALAMAN SEKOLAH</div><h1>' . cgvb_e($newTitle) . '</h1><p>Klik teks ini untuk mengganti dengan pengantar halaman.</p></section>';
            cgvb_store_draft($pdo,$newSlug,$newTitle,$starter,null,$userId);
            cgvb_json(200, ['ok'=>true,'message'=>'Halaman baru berhasil dibuat.','url'=>'/builder/?page='.rawurlencode($newSlug)]);
        } catch (Throwable $e) {
            error_log('Cloud Guru visual builder create page: '.$e->getMessage());
            cgvb_json(500, ['ok'=>false,'message'=>'Halaman belum bisa dibuat. Periksa skema tabel website_builder_pages dan log server.']);
        }
    }
    $pageRow = cgvb_page_row($pdo, $postedSlug);
    $titleCol = [];
    if ($pageRow) {
        try { $titleCol = cgvb_page_columns($pdo); } catch (Throwable $e) { $titleCol = []; }
    }
    $publishedContent = cgvb_published($pdo, $postedSlug);
    $pageTitle = trim((string)($_POST['page_title'] ?? ''));
    if ($pageTitle === '' && $pageRow) {
        foreach (['title','judul','page_title','name'] as $key) if (!empty($pageRow[$key])) { $pageTitle=(string)$pageRow[$key]; break; }
    }
    if ($pageTitle === '') $pageTitle = $postedSlug === 'home' ? 'Beranda' : ucwords(str_replace('-', ' ', $postedSlug));
    $rawHtml = (string)($_POST['content_html'] ?? '');
    try {
        $html = cgvb_sanitize_html($rawHtml);
        if (strlen($html) > 600000) cgvb_json(413, ['ok'=>false,'message'=>'Konten halaman terlalu besar setelah disaring.']);
        $hero = null;
        if ($postedSlug === 'home') {
            $heroRaw = json_decode((string)($_POST['hero_json'] ?? ''), true);
            if (is_array($heroRaw)) {
                $hero = [];
                foreach (['image','eyebrow','title','subtitle','button_text','button_url','button2_text','button2_url'] as $key) {
                    $hero[$key] = trim((string)($heroRaw[$key] ?? ''));
                }
                $hero['image'] = cgvb_safe_url($hero['image'], true);
                $hero['button_url'] = cgvb_safe_url($hero['button_url']);
                $hero['button2_url'] = cgvb_safe_url($hero['button2_url']);
            }
        }
        cgvb_store_draft($pdo, $postedSlug, $pageTitle, $html, $hero, $userId);
        if ($action === 'publish') {
            if ($postedSlug === 'home' && $hero !== null) cgvb_store_hero_settings($pdo, $hero);
            cgvb_publish_html($pdo, $postedSlug, $html, $pageTitle);
            cgvb_update_page_status($pdo, $postedSlug, $pageTitle);
            cgvb_json(200, ['ok'=>true,'message'=>'Halaman berhasil dipublikasikan.','url'=>$postedSlug==='home'?'/?page=home':'/?page='.rawurlencode($postedSlug)]);
        }
        cgvb_json(200, ['ok'=>true,'message'=>'Draft berhasil disimpan.','updated_at'=>date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        error_log('Cloud Guru visual builder save: '.$e->getMessage());
        cgvb_json(500, ['ok'=>false,'message'=>$e instanceof RuntimeException ? $e->getMessage() : 'Penyimpanan gagal. Tidak ada perubahan yang dipublikasikan.']);
    }
}

try {
    cgvb_ensure_drafts($pdo);
} catch (Throwable $e) {
    error_log('Cloud Guru visual builder draft schema: '.$e->getMessage());
    http_response_code(503);
    exit('Editor Visual belum siap: tabel draft tidak dapat disiapkan. Hubungi administrator hosting untuk memeriksa hak akses database.');
}
$userId = (int)($_SESSION['user_id'] ?? 0);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try { cloudguru_csrf_require_valid(); }
    catch (Throwable $e) { cgvb_json(403, ['ok'=>false,'message'=>'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.']); }
    cgvb_safe_page_payload($pdo, '', '', $userId);
}

$pages = cgvb_page_list($pdo);
$pageSlug = strtolower(trim((string)($_GET['page'] ?? 'home')));
if (!cgvb_valid_slug($pageSlug)) $pageSlug = 'home';
$current = null;
foreach ($pages as $p) if ($p['slug'] === $pageSlug) { $current = $p; break; }
if (!$current) {
    $row = cgvb_page_row($pdo, $pageSlug);
    if ($row) {
        $title = '';
        foreach (['title','judul','page_title','name'] as $key) if (!empty($row[$key])) { $title=(string)$row[$key]; break; }
        $current = ['slug'=>$pageSlug,'title'=>$title ?: ucwords(str_replace('-',' ',$pageSlug))];
        $pages[] = $current;
    } else {
        $pageSlug = 'home';
        $current = ['slug'=>'home','title'=>'Beranda'];
    }
}
$pageRow = cgvb_page_row($pdo, $pageSlug);
$publishedContent = cgvb_published($pdo, $pageSlug);
$draft = cgvb_get_draft($pdo, $pageSlug);
$initialHtml = '';
if (!$publishedContent && $pageSlug !== 'home' && $pageRow) {
    $find = static function(array $row, array $keys): string {
        foreach ($keys as $key) if (isset($row[$key]) && trim((string)$row[$key]) !== '') return (string)$row[$key];
        return '';
    };
    $label = $find($pageRow,['small_label','label_small','eyebrow','label','category']) ?: 'HALAMAN SEKOLAH';
    $title = $find($pageRow,['title','judul','page_title','name']) ?: $current['title'];
    $intro = $find($pageRow,['intro','pengantar','subtitle','description','deskripsi']);
    $image = cgvb_safe_url($find($pageRow,['image_url','gambar_url','image','gambar']), true);
    $body = $find($pageRow,['content','isi','body','html']);
    $initialHtml = '<section class="public-page-section" style="max-width:1100px;margin:40px auto;padding:0 24px"><div class="eyebrow">'.cgvb_e($label).'</div><h1>'.cgvb_e($title).'</h1>';
    if ($intro !== '') $initialHtml .= '<p>'.nl2br(cgvb_e($intro)).'</p>';
    if ($image !== '') $initialHtml .= '<figure><img style="display:block;max-width:100%;height:auto;border-radius:16px" src="'.cgvb_e($image).'" alt="'.cgvb_e($title).'"></figure>';
    if ($body !== '') $initialHtml .= '<div class="public-page-content">'.nl2br(cgvb_e($body)).'</div>';
    $initialHtml .= '</section>';
}
$csrf = cloudguru_csrf_token();
$config = [
    'slug'=>$pageSlug,
    'title'=>$current['title'],
    'pages'=>$pages,
    'csrf'=>$csrf,
    'publishedUrl'=>$pageSlug==='home'?'/?page=home':'/?page='.rawurlencode($pageSlug),
    'initialHtml'=>$initialHtml,
    'draft'=> $draft ? [
        'content_html'=>(string)$draft['content_html'],
        'hero_json'=>json_decode((string)($draft['hero_json'] ?? ''),true) ?: null,
        'updated_at'=>(string)($draft['updated_at'] ?? '')
    ] : null
];
?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="cg-visual-csrf" content="<?=cgvb_e($csrf)?>">
<title>Editor Visual - Cloud Guru</title>
<style>
:root{--blue:#155eef;--ink:#192537;--muted:#63748b;--line:#dce4ef;--bg:#eef3f9;--panel:#fff;--green:#16803d}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif}
button,input,select{font:inherit}button{border:0;border-radius:9px;padding:10px 13px;font-weight:750;cursor:pointer;background:#eef3fa;color:#25364c}button:hover{filter:brightness(.97)}button:disabled{opacity:.55;cursor:wait}
.topbar{position:sticky;top:0;z-index:50;display:flex;align-items:center;flex-wrap:wrap;gap:8px;padding:10px 14px;background:#fff;border-bottom:1px solid var(--line);box-shadow:0 3px 12px #13284b08}
.brand{font-size:15px;font-weight:850;white-space:nowrap;margin-right:4px}.brand small{display:block;font-size:11px;color:var(--muted);font-weight:500}
.page-select{max-width:210px;min-width:140px;padding:9px 10px;border:1px solid var(--line);border-radius:9px;background:#fff;color:var(--ink);font-weight:700}
.top-spacer{flex:1}.btn-primary{background:var(--blue);color:#fff}.btn-green{background:#138044;color:#fff}.btn-outline{border:1px solid var(--line);background:#fff;color:#1e293b;text-decoration:none}.btn-danger{background:#fff0ef;color:#b42318}.status{font-size:12px;color:var(--muted);min-width:90px}.status[data-kind=error]{color:#b42318}.status[data-kind=success]{color:#137333}
.top-pill{display:inline-flex;align-items:center;gap:5px;padding:8px 11px;border:1px solid #dbe4f0;border-radius:9px;background:#f8fafc;color:#1e293b;font-size:12.5px;font-weight:700;text-decoration:none;cursor:pointer;white-space:nowrap}.top-pill:hover{background:#eff6ff;border-color:#93c5fd;color:#1d4ed8}
.workspace{display:grid;grid-template-columns:218px minmax(320px,1fr) 252px;gap:12px;padding:12px;min-height:calc(100vh - 64px)}
.panel{background:var(--panel);border:1px solid var(--line);border-radius:13px;box-shadow:0 4px 18px #13284b05;min-width:0}
.panel-title{font-size:11.5px;letter-spacing:.35px;text-transform:uppercase;font-weight:850;color:#60718a;padding:14px 14px 8px}
.insert-list{display:grid;gap:6px;padding:0 11px 12px}.insert-button,.quick-setting-btn{display:flex;align-items:center;gap:9px;width:100%;text-align:left;padding:9px 10px;border:1px solid #e6ebf3;background:#fff;font-size:12.5px;font-weight:700;border-radius:10px;color:#1e293b;cursor:pointer}.insert-button:hover,.quick-setting-btn:hover{border-color:#93c5fd;background:#f8fbff}.insert-button .ico{display:grid;place-items:center;width:26px;height:26px;border-radius:7px;background:#eff5ff;font-size:14px;flex:none}
.quick-setting-btn{background:#f8fafc;border-color:#dbe4f0;color:#0f4c9c}.quick-setting-btn:hover{background:#eff6ff;border-color:#60a5fa}
.left-tip{margin:4px 11px 12px;padding:10px;border-radius:10px;background:#f4f8ff;color:#475569;font-size:11.5px;line-height:1.5}
.hero-quick-box{margin-bottom:12px;padding:12px;border-radius:12px;background:linear-gradient(135deg,#eff6ff,#f0f9ff);border:1px solid #bfdbfe}
.hero-quick-box strong{display:block;font-size:12.5px;color:#1e3a8a;margin-bottom:4px}
.hero-quick-box p{margin:0 0 9px;font-size:11.5px;color:#475569;line-height:1.45}
.hero-quick-box button{width:100%;background:#155eef;color:#fff;font-size:12px;padding:9px 10px}
.canvas-head{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:10px 12px;border-bottom:1px solid var(--line)}
.canvas-head b{margin-right:auto;font-size:13px}.device-button{padding:7px 10px;font-size:12px}.device-button.active{background:#e4efff;color:#1254ca}
.canvas-wrap{padding:14px;background:#e8edf5;min-height:calc(100vh - 126px);overflow:auto;display:flex;align-items:flex-start;justify-content:center}
#siteFrame{width:100%;height:calc(100vh - 165px);min-height:570px;border:1px solid #d7dfeb;border-radius:8px;background:white;box-shadow:0 8px 25px #152c4b14;transition:width .2s ease}
.right-body{padding:0 14px 14px}.tool-help{font-size:12px;color:#60718a;line-height:1.65}.selected-info{padding:11px;border:1px solid #d4e4ff;border-radius:10px;background:#f4f8ff;font-size:12px;color:#345273;line-height:1.55}.actions-grid{display:grid;grid-template-columns:1fr 1fr;gap:7px;margin-top:10px}.actions-grid button{padding:9px 7px;font-size:12px}
.newpage{display:none}
.cgv-newpage-overlay{position:fixed;inset:0;z-index:10000;background:rgba(12,27,48,.52);display:flex;align-items:center;justify-content:center;padding:16px}
.cgv-newpage-overlay[hidden]{display:none!important}
.cgv-newpage-card{width:min(490px,100%);background:#fff;border:1px solid #dfe6f0;border-radius:16px;box-shadow:0 24px 80px rgba(10,25,48,.26);overflow:hidden}
.cgv-newpage-header{display:flex;align-items:flex-start;gap:14px;padding:21px 22px;border-bottom:1px solid #e8edf4}
.cgv-newpage-header>div{flex:1}.cgv-newpage-header h2{font-size:20px;margin:0 0 4px;color:#192537}.cgv-newpage-header p{font-size:12px;color:#69798e;margin:0;line-height:1.6}
.cgv-newpage-header button{border:1px solid #dce4ef;background:#fff;border-radius:9px;width:34px;height:34px;font-size:22px;line-height:1;cursor:pointer}
.cgv-newpage-fields{display:grid;gap:7px;padding:20px 22px 8px}.cgv-newpage-fields label{font-size:12px;font-weight:800;color:#34445b;margin-top:5px}
.cgv-newpage-fields input{box-sizing:border-box;width:100%;min-width:0;border:1px solid #ccd7e6;border-radius:9px;padding:12px;font:14px system-ui;color:#1f2937;outline-offset:2px}
.cgv-newpage-slug{display:flex;align-items:center;gap:0;border:1px solid #ccd7e6;border-radius:9px;overflow:hidden}.cgv-newpage-slug span{font-size:11px;color:#728096;background:#f5f7fb;padding:13px 8px;white-space:nowrap;border-right:1px solid #ccd7e6}.cgv-newpage-slug input{border:0;border-radius:0}
.cgv-newpage-help{font-size:11px;line-height:1.5;color:#77859a;margin:0}.cgv-newpage-error{padding:0 22px;color:#b42318;font-size:12px;min-height:5px}.cgv-newpage-actions{display:flex;justify-content:flex-end;gap:9px;padding:16px 22px 20px}
.canvas-hint{font-size:11px;color:#718098;margin-left:4px;line-height:1.35}
.canvas-head{gap:10px}
@media(max-width:1250px){.topbar{flex-wrap:wrap;gap:7px;padding:9px 11px}.top-spacer{display:none}.topbar button,.topbar .top-pill{padding:8px 10px;font-size:12px}}
@media(max-width:700px){.cgv-newpage-overlay{padding:8px}.cgv-newpage-header,.cgv-newpage-fields{padding-left:16px;padding-right:16px}.cgv-newpage-actions{padding:12px 16px 16px}.cgv-newpage-slug span{font-size:10px;padding:13px 6px}.canvas-hint{display:none}}

#imageFile{display:none}.bottom-status{display:flex;gap:10px;justify-content:space-between;align-items:center;padding:9px 14px;color:var(--muted);font-size:11px;border-top:1px solid var(--line)}
@media(max-width:1100px){.workspace{grid-template-columns:180px minmax(280px,1fr)}.right-panel{grid-column:1/-1}.right-panel .right-body{display:grid;grid-template-columns:1fr 1fr;gap:10px}.right-panel .panel-title{padding-bottom:7px}}
@media(max-width:700px){.topbar{flex-wrap:wrap;padding:9px}.brand{width:100%}.page-select{flex:1;max-width:none}.top-spacer{display:none}.status{flex:1}.workspace{display:flex;flex-direction:column;padding:8px}.left-panel{order:2}.center-panel{order:1}.right-panel{order:3}.insert-list{grid-template-columns:repeat(2,minmax(0,1fr))}.insert-button{font-size:12px;padding:8px}.insert-button .ico{flex-shrink:0}.canvas-wrap{padding:7px;min-height:420px}#siteFrame{height:68vh;min-height:430px}.right-panel .right-body{display:block}.topbar .btn-outline,.topbar .btn-primary,.topbar .btn-green{padding:9px;font-size:12px}}
</style>
<link rel="icon" type="image/svg+xml" href="/assets/images/logo-sekolah-ciburayut.svg">
<link rel="stylesheet" href="/assets/css/glass-ui.css?v=2">
</head>
<body class="cgv-editor">
<header class="topbar">
  <a class="top-pill" href="/dashboard/index.php">← Dashboard</a>
  <div class="brand">🧱 Editor Website <small>SDN Ciburayut 01</small></div>
  <select id="pageSelect" class="page-select" aria-label="Pilih halaman"></select>
  <button id="newPageButton" class="top-pill" type="button">＋ Halaman</button>
  <button id="websiteSettingsButton" class="top-pill" type="button">⚙️ Pengaturan Web</button>
  <a class="top-pill" href="/builder/news.php">📰 Berita</a>
  <a class="top-pill" href="/builder/agenda.php">📅 Agenda</a>
  <div class="top-spacer"></div>
  <span id="status" class="status" aria-live="polite">Memuat…</span>
  <button id="undoButton" class="btn-outline" type="button" disabled title="Batalkan perubahan terakhir">↩ Undo</button>
  <button id="saveDraftButton" class="btn-outline" type="button">💾 Draft</button>
  <button id="publishButton" class="btn-green" type="button">🚀 Publikasikan</button>
  <a id="viewPublic" class="top-pill" href="<?=cgvb_e($config['publishedUrl'])?>" target="_blank" rel="noopener">↗ Lihat Web</a>
</header>
<main class="workspace">
  <aside class="panel left-panel">
    <div class="panel-title">⚡ Pengaturan Cepat</div>
    <div class="insert-list" style="padding-bottom:6px">
      <button type="button" class="quick-setting-btn" data-open-settings="beranda">✨ Banner Beranda</button>
      <button type="button" class="quick-setting-btn" data-open-settings="identitas">🏫 Nama &amp; Logo</button>
      <button type="button" class="quick-setting-btn" data-open-settings="navigasi">🧭 Menu Navigasi</button>
      <button type="button" class="quick-setting-btn" data-open-settings="tema">🎨 Warna &amp; Footer</button>
    </div>
    <div class="panel-title" style="border-top:1px solid #eef2f6">＋ Tambah Isi Halaman</div>
    <div class="insert-list">
      <button class="insert-button" data-insert="heading"><span class="ico">T</span> Judul Besar</button>
      <button class="insert-button" data-insert="text"><span class="ico">¶</span> Paragraf Teks</button>
      <button class="insert-button" data-insert="image"><span class="ico">🖼</span> Upload Foto</button>
      <button class="insert-button" data-insert="button"><span class="ico">🔘</span> Tombol Tautan</button>
      <button class="insert-button" data-insert="columns"><span class="ico">▥</span> Dua Kolom</button>
      <button class="insert-button" data-insert="divider"><span class="ico">―</span> Garis Pemisah</button>
      <button class="insert-button" data-insert="spacer"><span class="ico">↕</span> Jarak Kosong</button>
    </div>
    <div class="left-tip"><b>Cara Edit:</b><br>Klik tulisan apa saja di tengah untuk mengetik langsung, lalu klik <b>🚀 Publikasikan</b>.</div>
  </aside>
  <section class="panel center-panel">
    <div class="canvas-head">
      <b id="canvasTitle">Mengedit Website</b><span class="canvas-hint">Klik langsung teks di bawah untuk mengubah kata-kata</span>
      <button class="device-button active" data-device="desktop">🖥 Desktop</button>
      <button class="device-button" data-device="mobile">📱 HP</button>
      <span id="draftLabel" class="status"></span>
    </div>
    <div class="canvas-wrap"><iframe id="siteFrame" title="Pratinjau halaman yang dapat diedit" src="<?=cgvb_e($config['publishedUrl'])?>&cgvisual=1" sandbox="allow-same-origin allow-forms allow-popups"></iframe></div>
    <div class="bottom-status"><span>Perubahan baru tampil di website publik setelah Anda klik <b>Publikasikan</b>.</span><span>Klik Undo jika salah hapus.</span></div>
  </section>
  <aside class="panel right-panel">
    <div class="panel-title">Alat Bagian Terpilih</div>
    <div class="right-body">
      <div id="heroQuickBox" class="hero-quick-box" style="<?= $pageSlug === 'home' ? '' : 'display:none' ?>">
        <strong>✨ Banner Utama Beranda</strong>
        <p>Ingin ganti judul besar, subjudul, foto utama, atau tombol di Beranda?</p>
        <button type="button" id="editHeroQuickBtn">Edit Banner Beranda</button>
      </div>
      <div id="selectionInfo" class="selected-info">Klik salah satu bagian atau foto di pratinjau tengah untuk memindahkan, mengganti gambar, atau menghapusnya.</div>
      <div id="linkEditor" style="display:none;margin-top:10px">
        <label for="linkPagePreset" style="display:block;font-size:11px;font-weight:800;color:#60718a;margin-bottom:4px">Arahkan tombol ke halaman:</label>
        <select id="linkPagePreset" style="width:100%;border:1px solid #dce4ef;border-radius:8px;padding:8px;margin-bottom:6px;background:#fff">
          <option value="/?page=home">Beranda</option>
          <option value="/?page=profil">Profil Sekolah</option>
          <option value="/?page=informasi">Informasi &amp; Berita</option>
          <option value="/?page=guru">Profil Guru</option>
          <option value="/?page=galeri">Galeri Sekolah</option>
          <option value="/?page=contact">Kontak Sekolah</option>
          <option value="__custom__">🔗 Link Kustom / Website Lain…</option>
        </select>
        <input id="selectedLinkUrl" type="text" placeholder="/?page=informasi atau https://..." style="width:100%;border:1px solid #dce4ef;border-radius:8px;padding:8px">
        <button id="applyLinkUrl" style="margin-top:7px;width:100%;background:#155eef;color:#fff">Pasang Alamat Tombol</button>
      </div>
      <div>
        <div class="actions-grid">
          <button id="moveUpButton">⬆ Geser Atas</button>
          <button id="moveDownButton">⬇ Geser Bawah</button>
          <button id="replaceImageButton">🖼 Ganti Gambar</button>
          <button id="backgroundImageButton">🎨 Foto Latar</button>
          <button id="removeBackgroundImageButton" class="btn-outline" style="display:none">✕ Hapus Latar</button>
          <button id="deleteBlockButton" class="btn-danger">🗑 Hapus Blok</button>
        </div>
        <p class="tool-help" style="margin:12px 0 0">Klik bagian di halaman untuk mengaktifkan tombol alat di atas.</p>
      </div>
    </div>
  </aside>
</main>
<input id="imageFile" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
<div id="newPageDialog" class="cgv-newpage-overlay" hidden>
  <section class="cgv-newpage-card" role="dialog" aria-modal="true" aria-labelledby="newPageDialogTitle">
    <div class="cgv-newpage-header">
      <div><h2 id="newPageDialogTitle">Buat halaman baru</h2><p>Mulai dari halaman kosong, lalu susun langsung di kanvas.</p></div>
      <button type="button" id="closeNewPageButton" aria-label="Tutup">×</button>
    </div>
    <div class="cgv-newpage-fields">
      <label for="newPageTitleDialog">Nama halaman</label>
      <input id="newPageTitleDialog" maxlength="180" placeholder="Contoh: Program Sekolah" autocomplete="off">
      <label for="newPageSlugDialog">Alamat halaman</label>
      <div class="cgv-newpage-slug"><span>sdnciburayut01.com/?page=</span><input id="newPageSlugDialog" maxlength="120" placeholder="program-sekolah" autocomplete="off"></div>
      <p class="cgv-newpage-help">Alamat dibuat otomatis dari nama halaman. Bisa diubah sebelum dibuat.</p>
    </div>
    <div id="newPageDialogError" class="cgv-newpage-error" aria-live="polite"></div>
    <div class="cgv-newpage-actions">
      <button type="button" id="cancelNewPageButton" class="btn-outline">Batal</button>
      <button type="button" id="createPageDialogButton" class="btn-primary">Buat Halaman →</button>
    </div>
  </section>
</div>
<script>
(function(){
'use strict';
var CFG = <?=json_encode($config, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
var frame=document.getElementById('siteFrame');
var statusEl=document.getElementById('status');
var selectionInfo=document.getElementById('selectionInfo');
var selectedBlock=null;
var selectedImage=null;
var selectedAnchor=null;
var uploadMode='image';
var currentMain=null;
var dragBlock=null;
var pageSlug=CFG.slug;
var csrf=CFG.csrf;
var loaded=false;
var pageDirty=false;
var undoStack=[];
var undoBtn=document.getElementById('undoButton');
function pushUndoSnapshot(){
 if(!currentMain)return;
 var snap=currentMain.innerHTML;
 if(undoStack.length&&undoStack[undoStack.length-1]===snap)return;
 undoStack.push(snap);
 if(undoStack.length>25)undoStack.shift();
 if(undoBtn)undoBtn.disabled=undoStack.length===0;
}
function friendlyBlockName(el){
 if(!el)return 'Bagian halaman';
 if(el.closest('.digital-hero'))return 'Banner Utama Beranda (Hero)';
 if(el.closest('.school-live-stats'))return 'Statistik Sekolah Otomatis';
 if(el.matches('[data-teachers-block],.public-teacher-grid'))return 'Daftar Guru (Otomatis dari SICIBU)';
 if(el.matches('[data-news-block],.public-news-grid,.news-placeholder'))return 'Daftar Berita (Kelola dari menu Berita)';
 if(el.matches('.cg-visual-columns')||el.querySelector('.cg-visual-columns'))return 'Blok Dua Kolom';
 var tag=String(el.tagName||'').toUpperCase();
 if(/^H[1-6]$/.test(tag))return 'Judul Halaman';
 if(tag==='P')return 'Paragraf Teks';
 if(tag==='IMG'||tag==='FIGURE')return 'Foto / Gambar';
 if(tag==='A')return 'Tombol / Tautan';
 if(tag==='UL'||tag==='OL')return 'Daftar Poin';
 if(tag==='HR')return 'Garis Pemisah';
 return 'Kartu / Bagian Konten';
}

function setStatus(message,kind){statusEl.textContent=message;statusEl.dataset.kind=kind||'';}
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
function currentUrl(){return pageSlug==='home'? '/?page=home' : '/?page='+encodeURIComponent(pageSlug);}
function fillPageSelect(){
 var select=document.getElementById('pageSelect');
 select.textContent='';
 CFG.pages.forEach(function(p){
  var opt=document.createElement('option');opt.value=p.slug;opt.textContent=p.title;select.appendChild(opt);
 });
 if(!Array.from(select.options).some(function(o){return o.value===pageSlug;})){
  var opt=document.createElement('option');opt.value=pageSlug;opt.textContent=CFG.title;select.appendChild(opt);
 }
 select.value=pageSlug;
 document.getElementById('canvasTitle').textContent='Mengedit: '+CFG.title;
 document.getElementById('viewPublic').href=currentUrl();
}
function getDoc(){try{return frame.contentDocument || frame.contentWindow.document;}catch(e){return null;}}
function isProtectedBlock(el){
 if(!el||el.nodeType!==1)return true;
 var cl=String(el.className||'');
 return el.matches('.digital-hero,.school-live-stats') || !!el.closest('.digital-hero,.school-live-stats') || /(^|\s)(digital-hero|school-live-stats)(\s|$)/.test(cl);
}
function clearDecoration(){
 if(!currentMain)return;
 currentMain.querySelectorAll('.cg-vb-selected').forEach(function(el){el.classList.remove('cg-vb-selected');});
 currentMain.querySelectorAll('[data-cgvb-index]').forEach(function(el){el.removeAttribute('data-cgvb-index');el.removeAttribute('draggable');});
 currentMain.querySelectorAll('[data-cgvb-selectable]').forEach(function(el){el.removeAttribute('data-cgvb-selectable');});
}
function decorateBlocks(){
 if(!currentMain)return;
 clearDecoration();
 Array.from(currentMain.children).forEach(function(el,index){
  el.dataset.cgvbIndex=String(index);
  el.draggable=true;
  el.style.cursor='move';
  el.title='Klik untuk memilih bagian · seret untuk mengatur urutan';
 });
 // Nested headings, paragraphs, figures and sections can be selected separately.
 currentMain.querySelectorAll('section,article,figure,h1,h2,h3,h4,h5,h6,p,blockquote,ul,ol,table,.eyebrow,.public-info-grid > div,[class*="info-grid"] > div,[class*="fact-grid"] > div,.public-page-content').forEach(function(el){
  if(el.parentElement===currentMain)return;
  if(el.closest('.digital-hero,.school-live-stats'))return;
  el.dataset.cgvbSelectable='1';
 });
 if(selectedBlock && selectedBlock.isConnected) selectedBlock.classList.add('cg-vb-selected');
}
function selectBlock(el){
 if(!el||!currentMain)return;
 selectedBlock=el;
 selectedImage=null;
 selectedAnchor=null;
 currentMain.querySelectorAll('.cg-vb-selected').forEach(function(x){x.classList.remove('cg-vb-selected');});
 el.classList.add('cg-vb-selected');
 var pickedLabel=isVisualSectionLabel(el)?(el.textContent||'').trim():'';
 var friendly=friendlyBlockName(el);
 var locked=isProtectedBlock(el);
 if(el.closest('.digital-hero')){
  selectionInfo.textContent='Banner Beranda dipilih. Gunakan tombol biru "Edit Banner Beranda" di atas untuk mengganti judul, subjudul, foto, atau tombol banner.';
 }else if(el.closest('.school-live-stats')){
  selectionInfo.textContent='Kotak Statistik Sekolah terisi otomatis dari database Siswa dan Guru SICIBU.';
 }else{
  selectionInfo.textContent=pickedLabel
   ? 'Terpilih: Bagian “'+pickedLabel+'”. Ketik langsung untuk ubah teks, atau pasang foto latar / atur posisi.'
   : 'Terpilih: '+friendly+'. Ketik langsung di kanvas untuk mengubah tulisan, atau gunakan tombol alat di bawah.';
 }

 var anchor=el.matches('a')?el:el.querySelector('a');
 if(anchor){
  selectedAnchor=anchor;
  var curHref=anchor.getAttribute('href')||'';
  document.getElementById('selectedLinkUrl').value=curHref;
  var presetSel=document.getElementById('linkPagePreset');
  if(presetSel){
   var matchPreset=Array.from(presetSel.options).some(function(o){return o.value===curHref;});
   presetSel.value=matchPreset?curHref:'__custom__';
   document.getElementById('selectedLinkUrl').style.display=matchPreset?'none':'block';
  }
  document.getElementById('linkEditor').style.display='block';
 }else{
  document.getElementById('linkEditor').style.display='none';
 }
 document.getElementById('moveUpButton').disabled=locked;
 document.getElementById('moveDownButton').disabled=locked;
 document.getElementById('deleteBlockButton').disabled=locked;
 document.getElementById('replaceImageButton').disabled=locked;
 document.getElementById('backgroundImageButton').disabled=locked;
 var remBgBtn=document.getElementById('removeBackgroundImageButton');
 var hasPhotoBg=!locked && el.classList.contains('cg-vb-photo-bg');
 remBgBtn.disabled=!hasPhotoBg;
 remBgBtn.style.display=hasPhotoBg?'block':'none';
}
function applyHero(hero){
 if(!currentMain||!hero)return;
 var section=currentMain.querySelector('.digital-hero');
 if(!section)return;
 var eyebrow=section.querySelector('.digital-eyebrow');
 var title=section.querySelector('h2');
 var subtitle=section.querySelector('.digital-hero-content p');
 var image=section.querySelector('.digital-photo img');
 var buttons=section.querySelectorAll('.digital-actions a');
 if(eyebrow && hero.eyebrow!=null)eyebrow.textContent=hero.eyebrow;
 if(title && hero.title!=null)title.textContent=hero.title;
 if(subtitle && hero.subtitle!=null)subtitle.textContent=hero.subtitle;
 if(image && hero.image){image.src=hero.image;section.style.setProperty('--hero-image','url("'+hero.image.replace(/["\\)]/g,'')+'")');}
 if(buttons[0]){if(hero.button_text)buttons[0].textContent=hero.button_text;if(hero.button_url)buttons[0].setAttribute('href',hero.button_url);}
 if(buttons[1]){if(hero.button2_text)buttons[1].textContent=hero.button2_text;if(hero.button2_url)buttons[1].setAttribute('href',hero.button2_url);}
}
function decorateMain(){
 var doc=getDoc();
 if(!doc){setStatus('Pratinjau tidak dapat diakses.','error');return;}
 if(doc.head && !doc.getElementById('cgvb-editor-style')){
  var editStyle=doc.createElement('style');editStyle.id='cgvb-editor-style';
  editStyle.textContent='.cg-vb-selected{outline:3px solid #155eef!important;outline-offset:3px!important}.published-wrap [data-cgvb-index]:hover,.published-wrap [data-cgvb-selectable]:hover{outline:1px dashed #70a0f5;outline-offset:2px}.published-wrap .cg-visual-section{cursor:move}.published-wrap .cg-visual-columns{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:24px}.published-wrap .cg-vb-photo-bg{background-image:var(--cg-photo-background)!important;background-color:transparent!important;background-size:cover!important;background-position:center!important;background-repeat:no-repeat!important;border-radius:18px!important;padding:clamp(22px,4vw,42px)!important;min-height:120px;isolation:isolate}.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light h1,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light h2,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light h3,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light h4,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light p,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light li,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light span,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light b,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light strong,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-light a:not(.digital-btn):not([style*="background"]){color:#fff!important;text-shadow:0 1px 3px rgba(0,0,0,.4)!important}.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark h1,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark h2,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark h3,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark h4,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark p,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark li,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark span,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark b,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark strong,.published-wrap .cg-vb-photo-bg.cg-vb-contrast-dark a:not(.digital-btn):not([style*="background"]){color:#102a43!important;text-shadow:0 1px 2px rgba(255,255,255,.25)!important}@media(max-width:620px){.published-wrap .cg-visual-columns{grid-template-columns:1fr!important}}';
  doc.head.appendChild(editStyle);
 }
 currentMain=doc.querySelector('.published-wrap');
 if(!currentMain){setStatus('Kontainer halaman publik tidak ditemukan.','error');return;}
 if(CFG.draft){
  if(pageSlug==='home'){
   var heroEl=currentMain.querySelector('.digital-hero');
   var statsEl=currentMain.querySelector('.school-live-stats');
   var heroHtml=heroEl?heroEl.outerHTML:'';
   var statsHtml=statsEl?statsEl.outerHTML:'';
   currentMain.innerHTML=heroHtml+statsHtml+(CFG.draft.content_html||'');
   currentMain=currentMain.ownerDocument.querySelector('.published-wrap');
   applyHero(CFG.draft.hero_json);
  }else{
   currentMain.innerHTML=CFG.draft.content_html||'';
  }
  document.getElementById('draftLabel').textContent='Draft tersimpan '+(CFG.draft.updated_at||'');
 }else if(CFG.initialHtml && pageSlug!=='home' && !currentMain.querySelector('.public-news-detail')){
  currentMain.innerHTML=CFG.initialHtml;
 }
 function rebindEditableEvents(){
  if(!currentMain)return;
  currentMain.contentEditable='true';
  currentMain.setAttribute('spellcheck','true');
  currentMain.querySelectorAll('input,textarea,select,button,form').forEach(function(el){el.contentEditable='false';});
  if(pageSlug==='home'){
   var schoolNameHeading=currentMain.querySelector('.digital-hero h1');
   if(schoolNameHeading){schoolNameHeading.contentEditable='false';schoolNameHeading.title='Nama sekolah diubah melalui Nama & Logo.';}
   var liveStats=currentMain.querySelector('.school-live-stats');
   if(liveStats){liveStats.contentEditable='false';liveStats.title='Statistik otomatis dari database SICIBU.';}
   currentMain.querySelectorAll('.digital-chips').forEach(function(el){el.contentEditable='false';});
  }
  currentMain.querySelectorAll('a').forEach(function(a){a.addEventListener('click',function(ev){ev.preventDefault();},true);});
  currentMain.querySelectorAll('form').forEach(function(form){form.addEventListener('submit',function(ev){ev.preventDefault();});});
  decorateBlocks();
 }
 rebindEditableEvents();
 undoStack=[];
 if(undoBtn)undoBtn.disabled=true;
 var inputUndoTimer=null;
 currentMain.addEventListener('beforeinput',function(){
  if(!inputUndoTimer){pushUndoSnapshot();inputUndoTimer=setTimeout(function(){inputUndoTimer=null;},1200);}
 });
 currentMain.addEventListener('click',function(ev){
  var clickedAnchor=ev.target.closest('a');
  if(clickedAnchor)ev.preventDefault();
  var img=ev.target.closest('img');
  if(img && currentMain.contains(img)){
   var block=img.closest('[data-cgvb-selectable]')||img.closest('[data-cgvb-index]')||img.parentElement;
   if(block&&currentMain.contains(block))selectBlock(block);
   selectedImage=img;
   if(img.closest('.digital-hero')){
    selectionInfo.textContent='Foto Banner Beranda dipilih. Klik "Edit Banner Beranda" di atas untuk menggantinya.';
   }else{
    selectionInfo.textContent='Foto dipilih. Klik "Ganti Gambar" untuk mengganti foto ini.';
   }
   return;
  }
  var block=ev.target.closest('[data-cgvb-selectable]') || ev.target.closest('[data-cgvb-index]') || ev.target.closest('section,article,figure');
  if(block&&currentMain.contains(block))selectBlock(block);
  if(clickedAnchor){
   selectedAnchor=clickedAnchor;
   var curHref=clickedAnchor.getAttribute('href')||'';
   document.getElementById('selectedLinkUrl').value=curHref;
   var presetSel=document.getElementById('linkPagePreset');
   if(presetSel){
    var matchPreset=Array.from(presetSel.options).some(function(o){return o.value===curHref;});
    presetSel.value=matchPreset?curHref:'__custom__';
    document.getElementById('selectedLinkUrl').style.display=matchPreset?'none':'block';
   }
   document.getElementById('linkEditor').style.display='block';
  }
 },true);
 currentMain.addEventListener('input',function(){pageDirty=true;setStatus('Ada perubahan (belum disimpan)','');});
 currentMain.addEventListener('dragstart',function(ev){
  var block=ev.target.closest('[data-cgvb-index]');
  if(!block||isProtectedBlock(block)){ev.preventDefault();return;}
  pushUndoSnapshot();
  dragBlock=block;
  if(ev.dataTransfer){ev.dataTransfer.effectAllowed='move';ev.dataTransfer.setData('text/plain',block.dataset.cgvbIndex||'');}
 });
 currentMain.addEventListener('dragover',function(ev){
  if(!dragBlock)return;
  var target=ev.target.closest('[data-cgvb-index]');
  if(!target||target===dragBlock||isProtectedBlock(target))return;
  ev.preventDefault();
  var rect=target.getBoundingClientRect();
  var after=ev.clientY>rect.top+rect.height/2;
  target.parentNode.insertBefore(dragBlock,after?target.nextSibling:target);
 });
 currentMain.addEventListener('drop',function(ev){if(dragBlock){ev.preventDefault();dragBlock=null;pageDirty=true;decorateBlocks();setStatus('Urutan berubah — klik Simpan/Publikasikan.','');}});
 currentMain.addEventListener('dragend',function(){dragBlock=null;decorateBlocks();});
 setStatus('Siap diedit. Klik teks langsung untuk mengubah.','success');
 loaded=true;
 if(undoBtn){
  undoBtn.onclick=function(){
   if(!currentMain||!undoStack.length)return;
   currentMain.innerHTML=undoStack.pop();
   undoBtn.disabled=undoStack.length===0;
   selectedBlock=null;selectedImage=null;selectedAnchor=null;
   rebindEditableEvents();
   pageDirty=true;
   setStatus('Perubahan dibatalkan (Undo).','success');
  };
 }
}
frame.addEventListener('load',function(){
 try{decorateMain();}catch(e){setStatus('Gagal menyiapkan kanvas: '+e.message,'error');}
});
document.getElementById('pageSelect').addEventListener('change',function(){if(pageDirty&&!window.confirm('Ada perubahan halaman yang belum disimpan. Tetap pindah halaman? Perubahan ini akan ditinggalkan.')){this.value=pageSlug;return;}pageDirty=false;window.location.href='/builder/?page='+encodeURIComponent(this.value);});
document.querySelectorAll('[data-device]').forEach(function(button){
 button.addEventListener('click',function(){
  document.querySelectorAll('[data-device]').forEach(function(b){b.classList.toggle('active',b===button);});
  frame.style.width=button.dataset.device==='mobile'?'390px':'100%';
 });
});
function addSection(type){
 if(!currentMain){setStatus('Tunggu sampai pratinjau siap.','error');return;}
 var doc=getDoc();
 var html='';
 var outer='max-width:1100px;margin:32px auto;padding:0 24px;';
 if(type==='heading')html='<section class="cg-visual-section" style="'+outer+'"><h2>Judul bagian baru</h2></section>';
 if(type==='text')html='<section class="cg-visual-section" style="'+outer+'"><p style="font-size:17px;line-height:1.8;color:#334155">Klik di sini untuk menulis teks halaman.</p></section>';
 if(type==='image')html='<section class="cg-visual-section" style="'+outer+'"><figure style="margin:0"><img src="" alt="Gambar halaman" style="display:block;max-width:100%;height:auto;border-radius:16px"><figcaption>Keterangan gambar</figcaption></figure></section>';
 if(type==='button')html='<section class="cg-visual-section" style="'+outer+'"><a href="/?page=informasi" style="display:inline-flex;padding:12px 18px;border-radius:10px;background:#155eef;color:#fff;text-decoration:none;font-weight:800">Buka informasi</a></section>';
 if(type==='columns')html='<section class="cg-visual-section" style="'+outer+'"><div class="cg-visual-columns" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:24px"><div><h2>Kolom kiri</h2><p>Isi penjelasan di sini.</p></div><div><h2>Kolom kanan</h2><p>Tambahkan informasi di sini.</p></div></div></section>';
 if(type==='divider')html='<hr class="cg-visual-section" style="max-width:1100px;margin:34px auto;border:0;border-top:1px solid #d8e0ea">';
 if(type==='spacer')html='<div class="cg-visual-section" style="height:56px" aria-label="Jarak bagian"></div>';
 if(!html)return;
 var temp=doc.createElement('div');temp.innerHTML=html;var element=temp.firstElementChild;
 pushUndoSnapshot();
 currentMain.appendChild(element);
 pageDirty=true;
 decorateBlocks();selectBlock(element);
 setStatus('Bagian baru ditambahkan; klik Publikasikan agar tayang.','success');
}
window.CGVisualBuilderAddImage=function(url,alt){
 if(!url||!currentMain){setStatus('Kanvas belum siap. Tunggu sampai pratinjau selesai dimuat lalu coba lagi.','error');return;}
 addSection('image');
 var img=selectedBlock&&selectedBlock.querySelector('img');
 if(img){
  img.setAttribute('src',url);
  img.setAttribute('alt',alt||'Gambar halaman');
  img.setAttribute('loading','lazy');
  selectedImage=img;
  img.scrollIntoView({behavior:'smooth',block:'center'});
 }
 pageDirty=true;
 setStatus('Gambar sudah dipasang di kanvas. Klik Simpan Draft untuk menyimpannya.','success');
};
window.CGVisualBuilderApplyHeroImage=function(url){
 if(!url||pageSlug!=='home'||!currentMain)return;
 var hero=currentMain.querySelector('.digital-hero');
 var img=hero&&hero.querySelector('.digital-photo img');
 if(img){img.setAttribute('src',url);img.removeAttribute('srcset');hero.style.setProperty('--hero-image','url("'+url.replace(/["\\)]/g,'')+'")');}
 pageDirty=true;
 setStatus('Foto Hero sudah diperbarui di pratinjau. Simpan atau publikasikan untuk menerapkan perubahan.','success');
};
document.querySelectorAll('[data-insert]').forEach(function(button){button.addEventListener('click',function(){if(button.dataset.insert==='image'){uploadMode='image';document.getElementById('imageFile').click();}else addSection(button.dataset.insert);});});
document.getElementById('moveUpButton').addEventListener('click',function(){
 if(!selectedBlock||isProtectedBlock(selectedBlock))return;
 var prev=selectedBlock.previousElementSibling;
 while(prev&&isProtectedBlock(prev))prev=prev.previousElementSibling;
 if(prev){pushUndoSnapshot();selectedBlock.parentNode.insertBefore(selectedBlock,prev);}
 pageDirty=true;
 decorateBlocks();selectBlock(selectedBlock);setStatus('Bagian digeser ke atas.','');
});
document.getElementById('moveDownButton').addEventListener('click',function(){
 if(!selectedBlock||isProtectedBlock(selectedBlock))return;
 var next=selectedBlock.nextElementSibling;
 while(next&&isProtectedBlock(next))next=next.nextElementSibling;
 if(next){pushUndoSnapshot();selectedBlock.parentNode.insertBefore(next,selectedBlock);}
 pageDirty=true;
 decorateBlocks();selectBlock(selectedBlock);setStatus('Bagian digeser ke bawah.','');
});
document.getElementById('deleteBlockButton').addEventListener('click',function(){
 if(!selectedBlock||isProtectedBlock(selectedBlock))return;
 if(!window.confirm('Hapus bagian yang dipilih? (Bisa dikembalikan dengan tombol Undo)'))return;
 pushUndoSnapshot();
 var old=selectedBlock;selectedBlock=null;old.remove();pageDirty=true;decorateBlocks();selectionInfo.textContent='Bagian dihapus. Klik Undo untuk membatalkan.';
 setStatus('Bagian dihapus; simpan/publikasikan perubahan.','');
});
var linkPreset=document.getElementById('linkPagePreset');
if(linkPreset){
 linkPreset.addEventListener('change',function(){
  var urlIn=document.getElementById('selectedLinkUrl');
  if(this.value==='__custom__'){urlIn.style.display='block';urlIn.focus();}
  else{urlIn.value=this.value;urlIn.style.display='none';}
 });
}
document.querySelectorAll('[data-open-settings]').forEach(function(btn){
 btn.addEventListener('click',function(){
  if(typeof window.CGVisualSettingsOpen==='function')window.CGVisualSettingsOpen(btn.getAttribute('data-open-settings'));
 });
});
var editHeroQuick=document.getElementById('editHeroQuickBtn');
if(editHeroQuick){
 editHeroQuick.addEventListener('click',function(){
  if(typeof window.CGVisualSettingsOpen==='function')window.CGVisualSettingsOpen('beranda');
 });
}
document.getElementById('applyLinkUrl').addEventListener('click',function(){
 if(!selectedAnchor||!currentMain||!currentMain.contains(selectedAnchor)){setStatus('Pilih tautan atau tombol pada pratinjau terlebih dahulu.','error');return;}
 var url=document.getElementById('selectedLinkUrl').value.trim();
 if(!url){setStatus('Isi alamat tujuan tautan.','error');return;}
 if(/^(javascript|data|vbscript):/i.test(url)){setStatus('Alamat tautan tidak aman.','error');return;}
 if(!/^(https?:\/\/|\/|#|\?|mailto:|tel:)/i.test(url))url='https://' + url;
 selectedAnchor.setAttribute('href',url);
 setStatus('Alamat tautan diperbarui; simpan draft untuk menyimpan.','success');
});
document.getElementById('replaceImageButton').addEventListener('click',function(){uploadMode='image';document.getElementById('imageFile').click();});
document.getElementById('backgroundImageButton').addEventListener('click',function(){
 if(!selectedBlock||!currentMain.contains(selectedBlock)){setStatus('Klik bagian yang ingin diberi foto latar terlebih dahulu.','error');return;}
 if(isProtectedBlock(selectedBlock)){setStatus('Bagian otomatis ini tidak bisa diberi foto latar dari kanvas.','error');return;}
 var labels=Array.from(selectedBlock.querySelectorAll('.eyebrow')).filter(isVisualSectionLabel);
 if(selectedBlock===currentMain.children[0]&&labels.length>=2&&!selectedBlock.classList.contains('cg-vb-photo-bg')){
  if(!window.confirm('Yang dipilih adalah kartu halaman secara keseluruhan. Untuk memasang foto hanya di VISI, MISI, atau SEJARAH, tekan Batal lalu klik label bagian tersebut. Tetap pasang foto di seluruh kartu?'))return;
 }
 uploadMode='background';
 document.getElementById('imageFile').click();
});
document.getElementById('removeBackgroundImageButton').addEventListener('click',function(){
 if(selectedBlock&&currentMain.contains(selectedBlock))removePhotoBackground(selectedBlock);
});

document.getElementById('imageFile').addEventListener('change',function(){
 var file=this.files&&this.files[0];if(!file)return;
 if(file.size>8*1024*1024){setStatus('Ukuran maksimum gambar 8 MB.','error');this.value='';return;}
 if(!/^image\/(jpeg|png|webp|gif)$/i.test(file.type)){setStatus('Gunakan JPG, PNG, WEBP, atau GIF.','error');this.value='';return;}
 uploadImage(file,this);
});
function averageImageLuminance(url){
 return new Promise(function(resolve){
  var image=new Image();
  image.onload=function(){
   try{
    var canvas=document.createElement('canvas');
    var size=24;
    canvas.width=size;canvas.height=size;
    var ctx=canvas.getContext('2d',{willReadFrequently:true});
    if(!ctx){resolve(128);return;}
    ctx.drawImage(image,0,0,size,size);
    var pixels=ctx.getImageData(0,0,size,size).data;
    var total=0,count=0;
    for(var i=0;i<pixels.length;i+=4){
     var r=pixels[i]/255,g=pixels[i+1]/255,b=pixels[i+2]/255;
     var linear=[r,g,b].map(function(v){return v<=0.04045?v/12.92:Math.pow((v+0.055)/1.055,2);});
     total+=(0.2126*linear[0]+0.7152*linear[1]+0.0722*linear[2])*255;
     count++;
    }
    resolve(count?total/count:128);
   }catch(e){resolve(128);}
  };
  image.onerror=function(){resolve(128);};
  image.src=url;
 });
}
function isVisualSectionLabel(el){
 if(!el||!el.matches('.eyebrow'))return false;
 var label=(el.textContent||'').replace(/\s+/g,' ').trim().toLocaleUpperCase('id-ID');
 return ['PROFIL SEKOLAH','VISI','MISI','SEJARAH','TUJUAN','PROGRAM SEKOLAH','KEGIATAN SEKOLAH','GALERI SEKOLAH','INFORMASI SEKOLAH','KONTAK SEKOLAH'].indexOf(label)!==-1;
}
function groupHeadingWithItsContent(element){
 if(!element||element.closest('.digital-hero,.school-live-stats'))return element;
 var existingPhotoSection=element.closest('.cg-vb-photo-bg');
 if(existingPhotoSection)return existingPhotoSection;
 var isHeading=/^H[1-6]$/.test(element.tagName);
 var isLabel=isVisualSectionLabel(element);
 if(!isHeading&&!isLabel)return element;
 if(element.classList.contains('cg-vb-photo-bg'))return element;
 var level=isHeading?parseInt(element.tagName.substring(1),10):null;
 var parent=element.parentElement;
 if(!parent)return element;
 var wrapper=element.ownerDocument.createElement('section');
 wrapper.className='cg-vb-photo-section';
 wrapper.style.margin='24px 0';
 parent.insertBefore(wrapper,element);
 var node=element;
 while(node){
  if(node!==element){
   if(isLabel&&isVisualSectionLabel(node))break;
   if(isHeading&&/^H[1-6]$/.test(node.tagName)&&parseInt(node.tagName.substring(1),10)<=level)break;
   if(isHeading&&isVisualSectionLabel(node))break;
  }
  var next=node.nextElementSibling;
  wrapper.appendChild(node);
  node=next;
 }
 wrapper.dataset.cgvbSelectable='1';
 return wrapper;
}
function promoteImageBlockToBackground(element){
 if(!element||!element.classList||!element.classList.contains('cg-visual-section'))return;
 // If this is a standalone picture block, convert it into a background instead of layering
 // the same image on top of the newly uploaded background.
 var image=element.querySelector('figure > img, img');
 if(!image)return;
 var figure=image.closest('figure');
 image.remove();
 if(figure && !figure.querySelector('img') && !figure.textContent.trim())figure.remove();
}
function markReadableInnerCards(element){
 if(!element)return;
 element.querySelectorAll('div,article,aside,li').forEach(function(card){
  if(card===element)return;
  var hasLabel=card.querySelector(':scope > b, :scope > strong, :scope > label');
  var hasValue=card.querySelector(':scope > span, :scope > p, :scope > small');
  var computed=frame.contentWindow.getComputedStyle(card);
  var bg=String(computed.backgroundColor||'');
  var match=bg.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
  if(!match)return;
  var alpha=match[4]===undefined?1:Number(match[4]);
  if(alpha<0.65)return;
  var red=Number(match[1]),green=Number(match[2]),blue=Number(match[3]);
  var luminance=(0.2126*red+0.7152*green+0.0722*blue);
  if(luminance<150)return;
  if(hasLabel&&hasValue)card.classList.add('cg-vb-contrast-preserve-card');
 });
}
function applyPhotoBackground(element,url){
 if(!element||!url)return Promise.reject(new Error('Pilih bagian halaman terlebih dahulu.'));
 element=groupHeadingWithItsContent(element);
 selectedBlock=element;
 if(element.dataset)element.dataset.cgvbSelectable='1';
 selectBlock(element);
 return averageImageLuminance(url).then(function(luminance){
  if(!element.classList.contains('cg-vb-photo-bg')){
   element._cgVbPhotoPrevious={
    backgroundImage:element.style.backgroundImage||'',
    backgroundSize:element.style.backgroundSize||'',
    backgroundPosition:element.style.backgroundPosition||'',
    backgroundRepeat:element.style.backgroundRepeat||''
   };
  }
  promoteImageBlockToBackground(element);
  element.classList.add('cg-vb-photo-bg');
  element.classList.remove('cg-vb-contrast-light','cg-vb-contrast-dark');
  var safeUrl=url.replace(/["\\\\)]/g,'');
  var backgroundValue;
  if(luminance>=145){
   // Bright photo: soften it with a light veil and use dark, readable text.
   element.classList.add('cg-vb-contrast-dark');
   backgroundValue='linear-gradient(135deg, rgba(255,255,255,.78), rgba(255,255,255,.56)), url("'+safeUrl+'")';
  }else{
   // Dark photo: add a dark veil and use light, readable text.
   element.classList.add('cg-vb-contrast-light');
   backgroundValue='linear-gradient(135deg, rgba(3,15,31,.74), rgba(3,15,31,.42)), url("'+safeUrl+'")';
  }
  // Force the photo to win against existing theme/card backgrounds.
  element.style.setProperty('background-image',backgroundValue,'important');
  element.style.setProperty('background-size','cover','important');
  element.style.setProperty('background-position','center','important');
  element.style.setProperty('background-repeat','no-repeat','important');
  element.style.setProperty('background-color','transparent','important');
  element.style.setProperty('color',luminance>=145?'#102a43':'#ffffff','important');
  markReadableInnerCards(element);
  element.scrollIntoView({behavior:'smooth',block:'center'});
 });
}
function removePhotoBackground(element){
 if(!element||!element.classList.contains('cg-vb-photo-bg'))return;
 element.classList.remove('cg-vb-photo-bg','cg-vb-contrast-light','cg-vb-contrast-dark');
 var previous=element._cgVbPhotoPrevious||{};
 element.style.removeProperty('background-image');
 element.style.removeProperty('background-size');
 element.style.removeProperty('background-position');
 element.style.removeProperty('background-repeat');
 element.style.removeProperty('background-color');
 element.style.removeProperty('color');
 if(previous.backgroundImage)element.style.setProperty('background-image',previous.backgroundImage);
 if(previous.backgroundSize)element.style.setProperty('background-size',previous.backgroundSize);
 if(previous.backgroundPosition)element.style.setProperty('background-position',previous.backgroundPosition);
 if(previous.backgroundRepeat)element.style.setProperty('background-repeat',previous.backgroundRepeat);
 delete element._cgVbPhotoPrevious;
 pageDirty=true;
 setStatus('Foto latar dihapus. Klik Simpan Draft atau Publikasikan untuk menerapkan.','success');
 var remBtn=document.getElementById('removeBackgroundImageButton');
 remBtn.disabled=true;
 remBtn.style.display='none';
}
function uploadImage(file,input){
 setStatus('Mengunggah gambar…','');
 input.disabled=true;
 var fd=new FormData();fd.append('image',file,file.name);fd.append('csrf_token',csrf);
 fetch('/admin/tampilan/upload_page_image.php',{method:'POST',credentials:'same-origin',body:fd,headers:{'Accept':'application/json'}})
 .then(function(resp){
  return resp.text().then(function(text){
   var data;
   try{data=JSON.parse(text);}catch(parseError){
    if(resp.redirected||/<html|<!doctype/i.test(text))throw new Error('Sesi login tidak terbaca. Muat ulang Editor Visual, login kembali bila diminta, lalu coba upload lagi.');
    if(/token keamanan tidak valid/i.test(text))throw new Error('Token keamanan sudah kedaluwarsa. Muat ulang Editor Visual lalu coba upload lagi.');
    throw new Error('Server menolak upload (HTTP '+resp.status+'). Cek batas ukuran upload dan izin folder uploads di hosting.');
   }
   if(!resp.ok||!data.ok)throw new Error(data.message||'Upload gambar gagal (HTTP '+resp.status+').');
   return data;
  });
 })
 .then(function(data){
  if(uploadMode==='background'){
   if(!selectedBlock||!currentMain.contains(selectedBlock))throw new Error('Pilih bagian halaman yang akan diberi foto latar terlebih dahulu.');
   return applyPhotoBackground(selectedBlock,data.url).then(function(){
    pageDirty=true;
    var remBtn=document.getElementById('removeBackgroundImageButton');
    remBtn.disabled=false;
    remBtn.style.display='block';
    setStatus('✓ Foto latar terpasang. Kontras teks disesuaikan otomatis. Klik Publikasikan untuk menayangkan.','success');
    input.value='';
   });
  }
  if(selectedImage&&currentMain.contains(selectedImage)){
   selectedImage.setAttribute('src',data.url);
   selectedImage.removeAttribute('srcset');
   if(!selectedImage.getAttribute('alt'))selectedImage.setAttribute('alt',file.name);
   var hero=selectedImage.closest('.digital-hero');
   if(hero)hero.style.setProperty('--hero-image','url("'+data.url.replace(/["\\)]/g,'')+'")');
  }else{
   addSection('image');
   var img=selectedBlock&&selectedBlock.querySelector('img');
   if(img){
    img.setAttribute('src',data.url);
    img.setAttribute('alt',file.name);
    img.setAttribute('loading','lazy');
    selectedImage=img;
    img.scrollIntoView({behavior:'smooth',block:'center'});
   }else{
    throw new Error('Upload berhasil, tetapi gambar tidak masuk ke kanvas. Coba pilih blok Gambar sekali lagi.');
   }
  }
  pageDirty=true;
  setStatus('✓ Gambar sudah dipasang di kanvas. Klik Simpan Draft untuk menyimpan atau Publikasikan untuk menayangkan.','success');
  input.value='';
 }).catch(function(err){setStatus(err.message||'Upload gagal.','error');input.value='';})
 .finally(function(){input.disabled=false;uploadMode='image';});
}
function getHeroData(){
 var hero=currentMain&&currentMain.querySelector('.digital-hero');
 if(!hero)return null;
 var eyebrow=hero.querySelector('.digital-eyebrow');
 var title=hero.querySelector('h2');
 var subtitle=hero.querySelector('.digital-hero-content p');
 var img=hero.querySelector('.digital-photo img');
 var buttons=hero.querySelectorAll('.digital-actions a');
 return {
  image:img?img.getAttribute('src')||'':'',
  eyebrow:eyebrow?eyebrow.textContent.trim():'',
  title:title?title.textContent.trim():'',
  subtitle:subtitle?subtitle.textContent.trim():'',
  button_text:buttons[0]?buttons[0].textContent.trim():'',
  button_url:buttons[0]?buttons[0].getAttribute('href')||'':'',
  button2_text:buttons[1]?buttons[1].textContent.trim():'',
  button2_url:buttons[1]?buttons[1].getAttribute('href')||'':''
 };
}
function getContentHtml(){
 var clone=currentMain.cloneNode(true);
 clone.querySelectorAll('.public-page-backhome, nav[aria-label="Navigasi halaman"]').forEach(function(el){el.remove();});
 clone.querySelectorAll('.cg-vb-selected').forEach(function(el){el.classList.remove('cg-vb-selected');});
 clone.querySelectorAll('[data-cgvb-index]').forEach(function(el){el.removeAttribute('data-cgvb-index');el.removeAttribute('draggable');el.style.removeProperty('cursor');el.removeAttribute('title');});
 clone.querySelectorAll('[contenteditable]').forEach(function(el){el.removeAttribute('contenteditable');});
 clone.querySelectorAll('script').forEach(function(el){el.remove();});
 clone.querySelectorAll('input,textarea,select,button,form').forEach(function(el){el.remove();});
 // Preserve dynamic/live components as placeholders so data is not frozen into a snapshot.
 clone.querySelectorAll('.news-placeholder,.agenda-placeholder').forEach(function(el){el.innerHTML='';});
 clone.querySelectorAll('[data-teachers-block]').forEach(function(el){el.innerHTML='';});
 clone.querySelectorAll('section[data-contact-block]').forEach(function(el){el.innerHTML='';});
 if(pageSlug==='home'){
  clone.querySelectorAll('.digital-hero,.school-live-stats,.school-live-stats-grid').forEach(function(el){el.remove();});
 }
 return clone.innerHTML;
}
function save(action){
 if(!currentMain||!loaded){setStatus('Pratinjau belum siap.','error');return Promise.reject(new Error('Pratinjau belum siap.'));}
 var fd=new FormData();
 fd.append('csrf_token',csrf);fd.append('action',action);fd.append('page_slug',pageSlug);fd.append('page_title',CFG.title);fd.append('content_html',getContentHtml());
 if(pageSlug==='home')fd.append('hero_json',JSON.stringify(getHeroData()||{}));
 setStatus(action==='publish'?'Mempublikasikan…':'Menyimpan draft…','');
 var buttons=[document.getElementById('saveDraftButton'),document.getElementById('publishButton')];buttons.forEach(function(b){b.disabled=true;});
 return fetch('/builder/',{method:'POST',credentials:'same-origin',body:fd,headers:{'Accept':'application/json'}})
 .then(function(resp){return resp.text().then(function(text){
   var data;
   try{data=JSON.parse(text);}catch(parseError){
    if(resp.redirected||/<html|<!doctype/i.test(text))throw new Error('Sesi login tidak terbaca. Muat ulang Editor Visual lalu login kembali.');
    throw new Error(text.trim()||'Operasi penyimpanan gagal.');
   }
   if(!resp.ok||!data.ok)throw new Error(data.message||'Operasi penyimpanan gagal.');
   return data;
 });})
 .then(function(data){
  pageDirty=false;
  setStatus(data.message||'Berhasil.','success');
  if(action==='save_draft'){document.getElementById('draftLabel').textContent='Draft disimpan '+(data.updated_at||'');}
  if(action==='publish'){
   document.getElementById('draftLabel').textContent='Sudah dipublikasikan';
   document.getElementById('viewPublic').href=data.url||currentUrl();
   frame.src=currentUrl()+'&cgvisual='+Date.now();
  }
  return data;
 }).catch(function(err){setStatus(err.message||'Operasi gagal.','error');throw err;})
 .finally(function(){buttons.forEach(function(b){b.disabled=false;});});
}
document.getElementById('saveDraftButton').addEventListener('click',function(){save('save_draft').catch(function(){});});
document.getElementById('publishButton').addEventListener('click',function(){if(window.confirm('Publikasikan perubahan ini ke website publik?'))save('publish').catch(function(){});});
function makeSlug(value){return String(value||'').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'').slice(0,120);}
var titleInput=document.getElementById('newPageTitleDialog');
var slugInput=document.getElementById('newPageSlugDialog');
var newPageDialog=document.getElementById('newPageDialog');
var newPageError=document.getElementById('newPageDialogError');
var slugTouched=false;
function openNewPageDialog(){
 newPageDialog.hidden=false;newPageError.textContent='';titleInput.focus();
}
function closeNewPageDialog(){newPageDialog.hidden=true;newPageError.textContent='';}
titleInput.addEventListener('input',function(){if(!slugTouched)slugInput.value=makeSlug(titleInput.value);});
slugInput.addEventListener('input',function(){slugTouched=true;slugInput.value=makeSlug(slugInput.value);});
function createPage(){
 var title=titleInput.value.trim();var slug=makeSlug(slugInput.value);
 if(!title||!slug){newPageError.textContent='Isi nama dan alamat halaman terlebih dahulu.';return;}
 if(pageDirty&&!window.confirm('Perubahan halaman saat ini belum disimpan. Tetap buat halaman baru?'))return;
 pageDirty=false;
 var fd=new FormData();fd.append('csrf_token',csrf);fd.append('action','create_page');fd.append('new_title',title);fd.append('new_slug',slug);
 var button=document.getElementById('createPageDialogButton');button.disabled=true;newPageError.textContent='Membuat halaman…';setStatus('Membuat halaman…','');
 fetch('/builder/',{method:'POST',credentials:'same-origin',body:fd,headers:{'Accept':'application/json'}})
 .then(function(resp){return resp.json().then(function(data){if(!resp.ok||!data.ok)throw new Error(data.message||'Halaman gagal dibuat.');return data;});})
 .then(function(data){window.location.href=data.url;})
 .catch(function(err){newPageError.textContent=err.message||'Halaman gagal dibuat.';setStatus(err.message||'Halaman gagal dibuat.','error');})
 .finally(function(){button.disabled=false;});
}
document.getElementById('createPageDialogButton').addEventListener('click',createPage);
document.getElementById('newPageButton').addEventListener('click',openNewPageDialog);
document.getElementById('closeNewPageButton').addEventListener('click',closeNewPageDialog);
document.getElementById('cancelNewPageButton').addEventListener('click',closeNewPageDialog);
newPageDialog.addEventListener('click',function(ev){if(ev.target===newPageDialog)closeNewPageDialog();});
document.addEventListener('keydown',function(ev){if(ev.key==='Escape'&&!newPageDialog.hidden)closeNewPageDialog();});
window.addEventListener('beforeunload',function(ev){
 if(pageDirty){
  ev.preventDefault();
  ev.returnValue='';
 }
});
document.addEventListener('keydown',function(ev){
 if((ev.ctrlKey||ev.metaKey)&&String(ev.key).toLowerCase()==='s'){
  var settingsModal=document.querySelector('.cg-settings-overlay');
  if(settingsModal&&settingsModal.style.display!=='none')return;
  ev.preventDefault();
  save('save_draft').catch(function(){});
 }
});
fillPageSelect();
if(frame.contentDocument&&frame.contentDocument.readyState==='complete'){try{decorateMain();}catch(e){}}
})();
</script>
<script src="/assets/js/visual-settings.js?v=3" defer></script>
</body>
</html>
