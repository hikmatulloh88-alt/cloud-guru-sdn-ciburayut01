(function () {
  'use strict';
  var cfg = window.CGVisualSettings || {};
  var trigger = document.getElementById('websiteSettingsButton');
  var csrf = (document.querySelector('meta[name="cg-visual-csrf"]') || {}).content || '';
  var values = {};
  var activeGroup = 'identitas';
  var settingsSearch = '';
  var dirty = false;
  var loading = false;
  var uploadTarget = 'hero_image';
  var globalFileInput = null;
  var modal, tabList, content, status, saveBtn, publishBtn;

  function getPageOptions() {
    var opts = [
      ['/?page=home', 'Beranda (Halaman Depan)'],
      ['/?page=profil', 'Profil Sekolah'],
      ['/?page=informasi', 'Informasi & Berita'],
      ['/?page=guru', 'Profil Guru'],
      ['/?page=galeri', 'Galeri Sekolah'],
      ['/?page=contact', 'Kontak Sekolah']
    ];
    var seen = {};
    opts.forEach(function (o) { seen[o[0]] = true; });
    var sel = document.getElementById('pageSelect');
    if (sel) {
      Array.from(sel.options).forEach(function (o) {
        var u = o.value === 'home' ? '/?page=home' : '/?page=' + o.value;
        if (!seen[u]) {
          opts.push([u, 'Halaman: ' + (o.textContent || o.value)]);
          seen[u] = true;
        }
      });
    }
    return opts;
  }

  var colorPresets = [
    { name: 'Cyber-Robotics Digital', theme: 'cyber', primary: '#00b4d8', header: '#071224', footer: '#040914', footerText: '#f8fafc' },
    { name: 'Biru Sekolah (Cerah)', theme: 'light', primary: '#155eef', header: '#ffffff', footer: '#102a43', footerText: '#ffffff' },
    { name: 'Hijau Segar', theme: 'light', primary: '#059669', header: '#ffffff', footer: '#064e3b', footerText: '#ffffff' },
    { name: 'Merah Putih', theme: 'light', primary: '#dc2626', header: '#ffffff', footer: '#450a0a', footerText: '#ffffff' }
  ];

  var categories = [
    {
      id: 'identitas',
      label: '🏫 Nama & Logo',
      title: 'Nama Sekolah & Logo',
      desc: 'Atur nama sekolah, slogan, logo di header atas, dan ikon kecil tab browser.',
      fields: [
        { key: 'site_name', label: 'Nama Sekolah', type: 'text', required: true },
        { key: 'tagline', label: 'Slogan / Tagline Singkat', type: 'text' },
        { key: 'logo_url', label: 'Logo Sekolah', type: 'image' },
        { key: 'favicon_url', label: 'Ikon Tab Browser (Favicon)', type: 'image' }
      ]
    },
    {
      id: 'beranda',
      label: '✨ Banner Depan',
      title: 'Banner Utama Beranda (Hero)',
      desc: 'Bagian paling atas saat orang membuka website sekolah Anda. Perubahan langsung tampil di Beranda.',
      fields: [
        { key: 'hero_eyebrow', label: 'Label Kecil di Atas Judul', type: 'text', placeholder: 'PORTAL INFORMASI SEKOLAH' },
        { key: 'hero_image', label: 'Foto Latar / Banner Utama', type: 'image' },
        { key: 'hero_title', label: 'Judul Besar Beranda', type: 'textarea' },
        { key: 'hero_subtitle', label: 'Keterangan Singkat di Bawah Judul', type: 'textarea' },
        { key: 'hero_button_text', label: 'Teks Tombol Utama', type: 'text' },
        { key: 'hero_button_url', label: 'Tujuan Tombol Utama', type: 'pageurl' },
        { key: 'hero_button2_text', label: 'Teks Tombol Kedua', type: 'text' },
        { key: 'hero_button2_url', label: 'Tujuan Tombol Kedua', type: 'pageurl' }
      ]
    },
    {
      id: 'navigasi',
      label: '🧭 Menu Atas',
      title: 'Menu Navigasi Atas Website',
      desc: 'Susun daftar menu di bagian paling atas website dengan mudah tanpa perlu mengetik kode.',
      fields: [
        { key: 'navbar_enabled', label: 'Tampilkan menu navigasi di atas website', type: 'checkbox' },
        { key: 'navbar_items_text', label: 'Daftar Menu Website', type: 'linkbuilder' },
        { key: 'navbar_cta_text', label: 'Teks Tombol Kanan Atas', type: 'text', placeholder: '☁️ Masuk Cloud Guru' },
        { key: 'navbar_cta_url', label: 'Tujuan Tombol Kanan Atas', type: 'url' },
        { key: 'navbar_style', label: 'Gaya Tampilan Menu', type: 'select', options: [['glass', 'Kaca Transparan (Modern)'], ['solid', 'Solid Bersih'], ['minimal', 'Minimalis'], ['transparent', 'Transparan Polos']] }
      ],
      advancedFields: [
        { key: 'header_height', label: 'Tinggi Header (px)', type: 'number' },
        { key: 'header_logo_width', label: 'Ukuran Logo (px)', type: 'number' },
        { key: 'header_align', label: 'Posisi Menu', type: 'select', options: [['between', 'Logo Kiri, Menu Kanan'], ['left', 'Rata Kiri'], ['center', 'Tengah'], ['right', 'Rata Kanan']] },
        { key: 'header_sticky', label: 'Header tetap menempel saat di-scroll', type: 'checkbox' },
        { key: 'header_transparent', label: 'Header transparan', type: 'checkbox' },
        { key: 'header_overlay', label: 'Header menumpuk di atas Banner', type: 'checkbox' }
      ]
    },
    {
      id: 'kontak',
      label: '📞 Kontak & Medsos',
      title: 'Alamat, Telepon & Media Sosial',
      desc: 'Informasi ini tampil di halaman Kontak Sekolah dan bagian bawah website.',
      fields: [
        { key: 'address', label: 'Alamat Lengkap Sekolah', type: 'textarea' },
        { key: 'phone', label: 'Nomor Telepon Sekolah', type: 'text' },
        { key: 'whatsapp', label: 'Nomor WhatsApp Admin/Sekolah', type: 'text' },
        { key: 'email', label: 'Email Resmi Sekolah', type: 'text' },
        { key: 'facebook_url', label: 'Link Facebook', type: 'url' },
        { key: 'instagram_url', label: 'Link Instagram', type: 'url' },
        { key: 'youtube_url', label: 'Link YouTube', type: 'url' },
        { key: 'maps_link', label: 'Link Google Maps Sekolah', type: 'url' },
        { key: 'maps_embed_url', label: 'Link Embed Peta Google Maps', type: 'url' }
      ]
    },
    {
      id: 'tema',
      label: '🎨 Warna & Footer',
      title: 'Warna Tema & Bagian Bawah (Footer)',
      desc: 'Pilih kombinasi warna instan dengan 1 klik atau sesuaikan teks dan tautan bagian bawah website.',
      special: 'colorpresets',
      fields: [
        { key: 'site_theme', label: 'Tema Tampilan Website Publik', type: 'select', options: [['cyber', '🤖 Cyber-Robotics Digital (Gelap Neon)'], ['light', '☀️ Mode Terang Sekolah']] },
        { key: 'primary_color', label: 'Warna Utama Tombol & Aksen', type: 'color' },
        { key: 'header_bg', label: 'Warna Latar Header Atas', type: 'color' },
        { key: 'footer_bg', label: 'Warna Latar Bawah (Footer)', type: 'color' },
        { key: 'footer_text_color', label: 'Warna Teks Bawah (Footer)', type: 'color' },
        { key: 'footer_text', label: 'Teks Hak Cipta di Paling Bawah', type: 'textarea' },
        { key: 'footer_quicklinks', label: 'Daftar Tautan Cepat Footer', type: 'linkbuilder' },
        { key: 'footer_layout', label: 'Jumlah Kolom Footer', type: 'select', options: [['2', '2 Kolom'], ['3', '3 Kolom'], ['4', '4 Kolom']] },
        { key: 'footer_show_logo', label: 'Tampilkan nama sekolah di footer', type: 'checkbox' },
        { key: 'footer_show_contact', label: 'Tampilkan alamat & kontak di footer', type: 'checkbox' },
        { key: 'footer_show_quicklinks', label: 'Tampilkan menu cepat di footer', type: 'checkbox' },
        { key: 'footer_show_social', label: 'Tampilkan media sosial di footer', type: 'checkbox' }
      ]
    },
    {
      id: 'seo',
      label: '🔎 SEO Google',
      title: 'Tampilan di Pencarian Google & WhatsApp',
      desc: 'Atur judul, deskripsi, dan gambar pratinjau yang muncul saat link website dibagikan.',
      fields: [
        { key: 'seo_title', label: 'Judul di Hasil Pencarian Google', type: 'text' },
        { key: 'seo_author', label: 'Nama Sekolah / Pemilik', type: 'text' },
        { key: 'seo_description', label: 'Deskripsi Singkat Sekolah', type: 'textarea' },
        { key: 'seo_keywords', label: 'Kata Kunci Pencarian (pisahkan koma)', type: 'textarea' },
        { key: 'seo_og_image', label: 'Gambar Saat Link Dibagikan', type: 'image' },
        { key: 'seo_canonical', label: 'Alamat Resmi Website (Canonical)', type: 'url' },
        { key: 'seo_robots', label: 'Izinkan Google Mengindeks Website', type: 'select', options: [['index,follow', 'Ya — Tampilkan di Google'], ['noindex,follow', 'Sembunyikan Halaman Ini dari Google']] }
      ]
    }
  ];

  function el(tag, attrs, child) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'class') node.className = attrs[k];
      else if (k === 'text') node.textContent = attrs[k];
      else node.setAttribute(k, attrs[k]);
    });
    if (child != null) node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
    return node;
  }

  function injectStyle() {
    var style = document.createElement('style');
    style.textContent =
      '.cg-settings-overlay{position:fixed;inset:0;z-index:20000;background:rgba(10,25,48,.58);display:flex;align-items:center;justify-content:center;padding:16px;backdrop-filter:blur(4px)}' +
      '.cg-settings-dialog{width:min(1040px,100%);height:min(760px,94vh);background:#f8fafc;border:1px solid #d8e1ef;border-radius:20px;box-shadow:0 25px 90px rgba(10,25,48,.32);display:flex;flex-direction:column;overflow:hidden;color:#0f172a;font:14px/1.5 "Plus Jakarta Sans",system-ui,-apple-system,sans-serif}' +
      '.cg-settings-header{display:flex;align-items:center;gap:12px;padding:16px 20px;background:#fff;border-bottom:1px solid #e2e8f0}' +
      '.cg-settings-header h2{margin:0;font-size:18px;font-weight:800}.cg-settings-header p{margin:2px 0 0;color:#64748b;font-size:12.5px}.cg-settings-header .cg-fill{flex:1}' +
      '.cg-settings-close{border:1px solid #dbe2ee;background:#fff;border-radius:10px;width:36px;height:36px;font-size:20px;line-height:1;cursor:pointer;color:#475569}' +
      '.cg-settings-body{display:grid;grid-template-columns:220px minmax(0,1fr);min-height:0;flex:1}' +
      '.cg-settings-tabs{padding:14px 10px;overflow:auto;background:#f1f5f9;border-right:1px solid #e2e8f0;display:flex;flex-direction:column;gap:6px}' +
      '.cg-settings-search{width:100%;box-sizing:border-box;margin:0 0 8px;padding:9px 11px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;font:13px inherit}' +
      '.cg-settings-tab{padding:11px 12px;text-align:left;border:1px solid transparent;border-radius:11px;background:transparent;color:#334155;font:700 13.5px inherit;cursor:pointer;transition:.15s ease}' +
      '.cg-settings-tab:hover{background:#e2e8f0;color:#0f172a}.cg-settings-tab.active{background:#155eef;color:#fff;box-shadow:0 6px 16px rgba(21,94,239,.2)}' +
      '.cg-settings-content{padding:24px;overflow:auto;background:#fff}.cg-settings-content h3{margin:0 0 5px;font-size:20px;font-weight:800}.cg-settings-description{margin:0 0 18px;color:#64748b;font-size:13.5px;max-width:720px}' +
      '.cg-settings-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}' +
      '.cg-settings-field{display:flex;flex-direction:column;gap:6px;min-width:0}.cg-settings-field.wide{grid-column:1/-1}.cg-settings-field>label{font-size:12.5px;font-weight:700;color:#1e293b}' +
      '.cg-settings-field input[type=text],.cg-settings-field input[type=url],.cg-settings-field input[type=number],.cg-settings-field textarea,.cg-settings-field select{width:100%;box-sizing:border-box;border:1px solid #cbd5e1;border-radius:10px;padding:10px 11px;font:13.5px inherit;color:#0f172a;background:#fff}' +
      '.cg-settings-field textarea{min-height:90px;resize:vertical;line-height:1.5}.cg-settings-field input[type=color]{width:76px;height:40px;padding:3px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;cursor:pointer}' +
      '.cg-settings-check{display:flex;gap:10px;align-items:center;padding:11px 12px;border:1px solid #e2e8f0;border-radius:11px;background:#f8fafc;cursor:pointer;font-size:13px;font-weight:600}.cg-settings-check input{width:17px;height:17px}' +
      '.cg-img-card{display:flex;align-items:center;gap:12px;padding:10px;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc}' +
      '.cg-img-thumb{width:58px;height:58px;border-radius:10px;object-fit:cover;background:#e2e8f0;border:1px solid #cbd5e1;flex:none;display:grid;place-items:center;font-size:20px;color:#64748b}' +
      '.cg-img-controls{flex:1;min-width:0;display:grid;gap:6px}.cg-img-btns{display:flex;gap:7px;flex-wrap:wrap}' +
      '.cg-img-btns button,.cg-mini-btn{border:1px solid #cbd5e1;background:#fff;border-radius:8px;padding:7px 11px;font:700 12px inherit;color:#1e293b;cursor:pointer}' +
      '.cg-img-btns button:hover,.cg-mini-btn:hover{border-color:#2563eb;background:#eff6ff;color:#1d4ed8}' +
      '.cg-linkbuilder{display:grid;gap:8px;padding:12px;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc}' +
      '.cg-lb-row{display:grid;grid-template-columns:1fr 1.2fr auto;gap:8px;align-items:center}' +
      '.cg-lb-urlcell{display:grid;gap:5px}' +
      '.cg-lb-actions{display:flex;gap:4px}' +
      '.cg-lb-actions button{padding:7px 9px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;cursor:pointer;font-size:12px;font-weight:700}' +
      '.cg-lb-actions button.del{color:#b91c1c;border-color:#fecaca;background:#fff5f5}' +
      '.cg-presets-row{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px}' +
      '.cg-preset-chip{display:inline-flex;align-items:center;gap:8px;padding:9px 13px;border:1px solid #cbd5e1;border-radius:11px;background:#fff;cursor:pointer;font:700 12.5px inherit;color:#1e293b}' +
      '.cg-preset-chip:hover{border-color:#155eef;background:#f0f7ff}' +
      '.cg-preset-dot{width:14px;height:14px;border-radius:50%;border:1px solid rgba(0,0,0,.15)}' +
      '.cg-adv-box{margin-top:16px;padding:12px;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc}' +
      '.cg-adv-box summary{cursor:pointer;font-weight:700;font-size:13px;color:#334155}' +
      '.cg-settings-footer{display:flex;gap:10px;align-items:center;padding:14px 18px;background:#fff;border-top:1px solid #e2e8f0}' +
      '.cg-settings-status{flex:1;font-size:12.5px;color:#64748b;font-weight:600}.cg-settings-status[data-kind=error]{color:#b91c1c}.cg-settings-status[data-kind=success]{color:#047857}' +
      '.cg-settings-btn{border:0;border-radius:10px;padding:10px 16px;background:#e2e8f0;color:#1e293b;font:700 13px inherit;cursor:pointer}' +
      '.cg-settings-btn.primary{background:#155eef;color:#fff}.cg-settings-btn.green{background:#15803d;color:#fff}.cg-settings-btn:disabled{opacity:.55;cursor:wait}' +
      '@media(max-width:740px){.cg-settings-dialog{height:96vh;border-radius:12px}.cg-settings-body{grid-template-columns:1fr;grid-template-rows:auto minmax(0,1fr)}.cg-settings-tabs{flex-direction:row;overflow-x:auto;border-right:0;border-bottom:1px solid #e2e8f0}.cg-settings-tab{white-space:nowrap}.cg-settings-fields{grid-template-columns:1fr}.cg-settings-field.wide{grid-column:auto}.cg-lb-row{grid-template-columns:1fr}.cg-settings-footer{flex-wrap:wrap}.cg-settings-status{flex-basis:100%;order:3}}';
    document.head.appendChild(style);
  }

  function setStatus(message, kind) {
    if (!status) return;
    status.textContent = message;
    status.dataset.kind = kind || '';
  }

  function closeModal() {
    if (dirty && !window.confirm('Ada pengaturan yang belum disimpan. Tutup tanpa menyimpan?')) return false;
    if (modal) modal.style.display = 'none';
    return true;
  }

  function createModal() {
    modal = el('div', { class: 'cg-settings-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Pengaturan Website' });
    modal.style.display = 'flex';
    var dialog = el('div', { class: 'cg-settings-dialog' });
    var header = el('div', { class: 'cg-settings-header' });
    var titles = el('div', {});
    titles.appendChild(el('h2', { text: '⚙️ Pengaturan Website Sekolah' }));
    titles.appendChild(el('p', { text: 'Pilih kategori di sebelah kiri, ubah isi, lalu klik Simpan & Tayangkan.' }));
    header.appendChild(titles);
    header.appendChild(el('div', { class: 'cg-fill' }));
    var close = el('button', { class: 'cg-settings-close', type: 'button', title: 'Tutup', text: '×' });
    close.addEventListener('click', closeModal);
    header.appendChild(close);

    var body = el('div', { class: 'cg-settings-body' });
    tabList = el('nav', { class: 'cg-settings-tabs', 'aria-label': 'Kategori pengaturan' });
    content = el('section', { class: 'cg-settings-content' });
    body.appendChild(tabList);
    body.appendChild(content);

    var footer = el('div', { class: 'cg-settings-footer' });
    status = el('div', { class: 'cg-settings-status', 'aria-live': 'polite', text: 'Memuat pengaturan…' });
    saveBtn = el('button', { class: 'cg-settings-btn', type: 'button', text: '💾 Simpan Draft Saja' });
    publishBtn = el('button', { class: 'cg-settings-btn green', type: 'button', text: '🚀 Simpan & Tayangkan ke Website' });
    saveBtn.addEventListener('click', function () { saveSettings('save_draft'); });
    publishBtn.addEventListener('click', function () { saveSettings('publish'); });
    footer.appendChild(status);
    footer.appendChild(saveBtn);
    footer.appendChild(publishBtn);

    dialog.appendChild(header);
    dialog.appendChild(body);
    dialog.appendChild(footer);
    modal.appendChild(dialog);

    globalFileInput = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,image/gif', style: 'display:none' });
    globalFileInput.addEventListener('change', function () {
      if (globalFileInput.files && globalFileInput.files[0]) uploadSettingImage(globalFileInput, uploadTarget, null);
    });
    modal.appendChild(globalFileInput);
    modal.addEventListener('click', function (ev) { if (ev.target === modal) closeModal(); });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && modal && modal.isConnected && modal.style.display !== 'none') closeModal();
    });
    document.body.appendChild(modal);
  }

  function renderTabs(restoreFocus, caretPosition) {
    tabList.textContent = '';
    var search = el('input', { class: 'cg-settings-search', type: 'search', placeholder: 'Cari pengaturan…' });
    search.value = settingsSearch;
    search.addEventListener('input', function () {
      settingsSearch = search.value;
      renderTabs(true, search.selectionStart);
    });
    tabList.appendChild(search);

    var q = settingsSearch.trim().toLocaleLowerCase();
    categories.filter(function (cat) {
      if (!q) return true;
      var hay = [cat.label, cat.title, cat.desc]
        .concat((cat.fields || []).map(function (f) { return f.label + ' ' + f.key; }))
        .join(' ').toLocaleLowerCase();
      return hay.indexOf(q) !== -1;
    }).forEach(function (cat) {
      var b = el('button', { class: 'cg-settings-tab' + (cat.id === activeGroup ? ' active' : ''), type: 'button', text: cat.label });
      b.addEventListener('click', function () {
        activeGroup = cat.id;
        renderTabs();
        renderGroup(cat.id);
      });
      tabList.appendChild(b);
    });

    if (restoreFocus) {
      var again = tabList.querySelector('.cg-settings-search');
      if (again) {
        again.focus();
        try { again.setSelectionRange(caretPosition, caretPosition); } catch (e) {}
      }
    }
  }

  function parseLinkLines(raw) {
    var rows = [];
    String(raw || '').split(/\r?\n/).forEach(function (line) {
      line = line.trim();
      if (!line) return;
      var idx = line.indexOf('|');
      if (idx === -1) return;
      var label = line.slice(0, idx).trim();
      var url = line.slice(idx + 1).trim();
      if (label || url) rows.push({ label: label, url: url });
    });
    return rows;
  }

  function buildLinkBuilder(key) {
    var box = el('div', { class: 'cg-linkbuilder' });
    var items = parseLinkLines(values[key]);
    var pageOpts = getPageOptions();

    function syncBack() {
      values[key] = items
        .filter(function (it) { return it.label.trim() && it.url.trim(); })
        .map(function (it) { return it.label.trim() + '|' + it.url.trim(); })
        .join('\n');
      dirty = true;
    }

    function redraw() {
      box.textContent = '';
      items.forEach(function (it, idx) {
        var row = el('div', { class: 'cg-lb-row' });
        var lblInput = el('input', { type: 'text', placeholder: 'Nama Menu (mis. Profil)' });
        lblInput.value = it.label;
        lblInput.addEventListener('input', function () { it.label = lblInput.value; syncBack(); });

        var urlCell = el('div', { class: 'cg-lb-urlcell' });
        var sel = el('select', {});
        var isPreset = pageOpts.some(function (op) { return op[0] === it.url; });
        pageOpts.forEach(function (op) {
          sel.appendChild(el('option', { value: op[0], text: op[1] }));
        });
        sel.appendChild(el('option', { value: '__custom__', text: '🔗 Link Kustom / Website Lain…' }));
        sel.value = isPreset ? it.url : '__custom__';

        var urlInput = el('input', { type: 'text', placeholder: '/?page=nama atau https://...' });
        urlInput.value = it.url;
        urlInput.style.display = isPreset ? 'none' : 'block';

        sel.addEventListener('change', function () {
          if (sel.value === '__custom__') {
            urlInput.style.display = 'block';
            urlInput.focus();
          } else {
            it.url = sel.value;
            urlInput.value = sel.value;
            urlInput.style.display = 'none';
            if (!it.label.trim()) {
              var picked = sel.options[sel.selectedIndex];
              if (picked) {
                it.label = picked.textContent.replace(/^Halaman:\s*/i, '').replace(/\s*\([^)]+\)/, '').trim();
                lblInput.value = it.label;
              }
            }
            syncBack();
          }
        });
        urlInput.addEventListener('input', function () { it.url = urlInput.value; syncBack(); });
        urlCell.appendChild(sel);
        urlCell.appendChild(urlInput);

        var actions = el('div', { class: 'cg-lb-actions' });
        var upBtn = el('button', { type: 'button', title: 'Geser ke atas', text: '↑' });
        upBtn.disabled = idx === 0;
        upBtn.addEventListener('click', function () {
          var tmp = items[idx - 1]; items[idx - 1] = items[idx]; items[idx] = tmp; syncBack(); redraw();
        });
        var dnBtn = el('button', { type: 'button', title: 'Geser ke bawah', text: '↓' });
        dnBtn.disabled = idx === items.length - 1;
        dnBtn.addEventListener('click', function () {
          var tmp = items[idx + 1]; items[idx + 1] = items[idx]; items[idx] = tmp; syncBack(); redraw();
        });
        var delBtn = el('button', { type: 'button', class: 'del', title: 'Hapus', text: '✕' });
        delBtn.addEventListener('click', function () {
          items.splice(idx, 1); syncBack(); redraw();
        });
        actions.appendChild(upBtn);
        actions.appendChild(dnBtn);
        actions.appendChild(delBtn);

        row.appendChild(lblInput);
        row.appendChild(urlCell);
        row.appendChild(actions);
        box.appendChild(row);
      });

      var addBtn = el('button', { type: 'button', class: 'cg-mini-btn', text: '＋ Tambah Item Menu', style: 'justify-self:start;margin-top:4px' });
      addBtn.addEventListener('click', function () {
        items.push({ label: 'Halaman Baru', url: '/?page=informasi' });
        syncBack();
        redraw();
      });
      box.appendChild(addBtn);
    }

    redraw();
    return box;
  }

  function buildPageUrlField(key) {
    var val = String(values[key] || '');
    var pageOpts = getPageOptions();
    var isPreset = pageOpts.some(function (op) { return op[0] === val; });
    var wrap = el('div', { class: 'cg-lb-urlcell' });
    var sel = el('select', {});
    pageOpts.forEach(function (op) {
      sel.appendChild(el('option', { value: op[0], text: op[1] }));
    });
    sel.appendChild(el('option', { value: '__custom__', text: '🔗 Alamat URL Kustom…' }));
    sel.value = isPreset ? val : '__custom__';

    var input = el('input', { type: 'text', id: 'cg-setting-' + key, 'data-key': key, placeholder: '/?page=informasi atau https://...' });
    input.value = val;
    input.style.display = isPreset ? 'none' : 'block';

    sel.addEventListener('change', function () {
      if (sel.value === '__custom__') {
        input.style.display = 'block';
        input.focus();
      } else {
        input.value = sel.value;
        values[key] = sel.value;
        dirty = true;
        input.style.display = 'none';
      }
    });
    wrap.appendChild(sel);
    wrap.appendChild(input);
    return wrap;
  }

  function fieldHtml(field) {
    var val = values[field.key] == null ? '' : String(values[field.key]);
    var isWide = ['textarea', 'linkbuilder', 'image'].indexOf(field.type) !== -1;
    var wrap = el('div', { class: 'cg-settings-field' + (isWide ? ' wide' : '') });

    if (field.type === 'checkbox') {
      var label = el('label', { class: 'cg-settings-check' });
      var check = el('input', { type: 'checkbox', 'data-key': field.key });
      check.checked = val === '1' || val.toLowerCase() === 'true';
      label.appendChild(check);
      label.appendChild(el('span', { text: field.label }));
      wrap.appendChild(label);
      return wrap;
    }

    wrap.appendChild(el('label', { for: 'cg-setting-' + field.key, text: field.label }));

    if (field.type === 'linkbuilder') {
      wrap.appendChild(buildLinkBuilder(field.key));
      return wrap;
    }

    if (field.type === 'pageurl') {
      wrap.appendChild(buildPageUrlField(field.key));
      return wrap;
    }

    if (field.type === 'image') {
      var card = el('div', { class: 'cg-img-card' });
      var thumb;
      if (val) {
        thumb = el('img', { class: 'cg-img-thumb', src: val, alt: field.label });
      } else {
        thumb = el('div', { class: 'cg-img-thumb', text: '🖼️' });
      }
      var controls = el('div', { class: 'cg-img-controls' });
      var input = el('input', { type: 'url', id: 'cg-setting-' + field.key, 'data-key': field.key, placeholder: 'URL gambar atau klik tombol Upload' });
      input.value = val;
      var btns = el('div', { class: 'cg-img-btns' });
      var upBtn = el('button', { type: 'button', text: '📤 Upload / Ganti Gambar' });
      upBtn.addEventListener('click', function () { startUpload(field.key); });
      var clrBtn = el('button', { type: 'button', text: '✕ Hapus Gambar' });
      clrBtn.addEventListener('click', function () {
        input.value = '';
        values[field.key] = '';
        dirty = true;
        renderGroup(activeGroup);
      });
      btns.appendChild(upBtn);
      if (val) btns.appendChild(clrBtn);
      controls.appendChild(input);
      controls.appendChild(btns);
      card.appendChild(thumb);
      card.appendChild(controls);
      wrap.appendChild(card);
      return wrap;
    }

    var ctrl;
    if (field.type === 'textarea') {
      ctrl = el('textarea', { id: 'cg-setting-' + field.key, 'data-key': field.key, placeholder: field.placeholder || '' });
      ctrl.value = val;
    } else if (field.type === 'select') {
      ctrl = el('select', { id: 'cg-setting-' + field.key, 'data-key': field.key });
      (field.options || []).forEach(function (opt) { ctrl.appendChild(el('option', { value: opt[0], text: opt[1] })); });
      ctrl.value = val;
    } else if (field.type === 'color') {
      ctrl = el('input', { type: 'color', id: 'cg-setting-' + field.key, 'data-key': field.key });
      ctrl.value = /^#[0-9a-f]{6}$/i.test(val) ? val : '#155eef';
    } else {
      ctrl = el('input', {
        type: field.type === 'number' ? 'number' : (field.type === 'url' ? 'url' : 'text'),
        id: 'cg-setting-' + field.key,
        'data-key': field.key,
        placeholder: field.placeholder || ''
      });
      ctrl.value = val;
      if (field.type === 'number') {
        ctrl.min = field.key === 'header_height' ? '48' : '24';
        ctrl.max = field.key === 'header_height' ? '150' : '140';
      }
    }
    wrap.appendChild(ctrl);
    return wrap;
  }

  function renderColorPresets() {
    var box = el('div', { style: 'margin-bottom:16px' });
    box.appendChild(el('div', { style: 'font-size:12.5px;font-weight:700;color:#1e293b;margin-bottom:8px', text: '⚡ Pilih Warna Tema Sekali Klik:' }));
    var row = el('div', { class: 'cg-presets-row' });
    colorPresets.forEach(function (preset) {
      var btn = el('button', { type: 'button', class: 'cg-preset-chip' });
      btn.appendChild(el('span', { class: 'cg-preset-dot', style: 'background:' + preset.primary }));
      btn.appendChild(document.createTextNode(preset.name));
      btn.addEventListener('click', function () {
        values.site_theme = preset.theme || 'light';
        values.primary_color = preset.primary;
        values.header_bg = preset.header;
        values.footer_bg = preset.footer;
        values.footer_text_color = preset.footerText;
        dirty = true;
        renderGroup('tema');
        setStatus('Tema "' + preset.name + '" dipilih. Klik Simpan & Tayangkan untuk menerapkan.', 'success');
      });
      row.appendChild(btn);
    });
    box.appendChild(row);
    return box;
  }

  function renderGroup(id) {
    var cat = categories.find(function (x) { return x.id === id; });
    if (!cat) return;
    content.textContent = '';
    content.appendChild(el('h3', { text: cat.title }));
    content.appendChild(el('p', { class: 'cg-settings-description', text: cat.desc || '' }));

    if (cat.special === 'colorpresets') {
      content.appendChild(renderColorPresets());
    }

    if (cat.fields) {
      var fields = el('div', { class: 'cg-settings-fields' });
      cat.fields.forEach(function (field) { fields.appendChild(fieldHtml(field)); });
      content.appendChild(fields);
    }

    if (cat.advancedFields) {
      var adv = el('details', { class: 'cg-adv-box' });
      adv.appendChild(el('summary', { text: '🔧 Pengaturan Ukuran & Posisi Header (Opsional)' }));
      var advGrid = el('div', { class: 'cg-settings-fields', style: 'margin-top:12px' });
      cat.advancedFields.forEach(function (field) { advGrid.appendChild(fieldHtml(field)); });
      adv.appendChild(advGrid);
      content.appendChild(adv);
    }

    content.querySelectorAll('[data-key]').forEach(function (input) {
      var sync = function () {
        values[input.dataset.key] = input.type === 'checkbox' ? (input.checked ? '1' : '0') : input.value;
        dirty = true;
      };
      input.addEventListener('input', sync);
      input.addEventListener('change', sync);
    });
  }

  function loadSettings(targetTab) {
    if (targetTab) activeGroup = targetTab;
    renderTabs();
    loading = true;
    setStatus('Memuat pengaturan website…', '');
    fetch('/builder/settings.php', { method: 'GET', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
      .then(function (r) {
        return r.text().then(function (text) {
          var d;
          try { d = JSON.parse(text); } catch (err) {
            if (r.redirected || /<html|<!doctype/i.test(text)) throw new Error('Sesi login tidak terbaca. Muat ulang Editor lalu login kembali.');
            throw new Error(text.trim() || 'Pengaturan gagal dimuat.');
          }
          if (!r.ok || !d.ok) throw new Error((d && d.message) || 'Pengaturan gagal dimuat.');
          return d;
        });
      })
      .then(function (d) {
        values = d.settings || {};
        dirty = false;
        renderGroup(activeGroup);
        setStatus('Siap diubah. Jangan lupa klik "Simpan & Tayangkan" setelah selesai.', 'success');
      })
      .catch(function (e) { setStatus(e.message || 'Pengaturan gagal dimuat.', 'error'); })
      .finally(function () { loading = false; });
  }

  function saveSettings(action) {
    if (loading) return;
    var form = new FormData();
    form.append('csrf_token', csrf);
    form.append('action', action);
    form.append('settings', JSON.stringify(values));
    loading = true;
    saveBtn.disabled = true;
    publishBtn.disabled = true;
    setStatus(action === 'publish' ? 'Menyimpan dan menayangkan…' : 'Menyimpan draft…', '');

    fetch('/builder/settings.php', { method: 'POST', credentials: 'same-origin', body: form, headers: { 'Accept': 'application/json' } })
      .then(function (r) {
        return r.text().then(function (text) {
          var d;
          try { d = JSON.parse(text); } catch (err) {
            if (r.redirected || /<html|<!doctype/i.test(text)) throw new Error('Sesi login tidak terbaca. Muat ulang Editor lalu login kembali.');
            throw new Error(text.trim() || 'Pengaturan gagal disimpan.');
          }
          if (!r.ok || !d.ok) throw new Error((d && d.message) || 'Gagal menyimpan pengaturan.');
          return d;
        });
      })
      .then(function (d) {
        dirty = false;
        setStatus('✓ ' + (d.message || 'Pengaturan berhasil disimpan.'), 'success');
        if (action === 'publish') {
          var frame = document.getElementById('siteFrame');
          if (frame) {
            var sel = document.getElementById('pageSelect');
            var slug = sel ? sel.value : 'home';
            frame.src = (slug === 'home' ? '/?page=home' : '/?page=' + encodeURIComponent(slug)) + '&cgvisual=' + Date.now();
          }
        }
      })
      .catch(function (e) { setStatus('⚠ ' + (e.message || 'Pengaturan gagal disimpan.'), 'error'); })
      .finally(function () { loading = false; saveBtn.disabled = false; publishBtn.disabled = false; });
  }

  function startUpload(key) {
    uploadTarget = key;
    if (globalFileInput) {
      globalFileInput.value = '';
      globalFileInput.click();
    }
  }

  function uploadSettingImage(fileInput, target, button) {
    var file = fileInput && fileInput.files && fileInput.files[0];
    if (!file) return;
    if (file.size > 8 * 1024 * 1024) { setStatus('Ukuran gambar maksimal 8 MB.', 'error'); return; }
    if (!/^image\/(jpeg|png|webp|gif)$/i.test(file.type)) { setStatus('Format harus JPG, PNG, WEBP, atau GIF.', 'error'); return; }
    if (button) button.disabled = true;
    setStatus('Mengunggah gambar…', '');
    var form = new FormData();
    form.append('csrf_token', csrf);
    form.append('image', file, file.name);
    fetch('/admin/tampilan/upload_page_image.php', { method: 'POST', credentials: 'same-origin', body: form, headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json().then(function (d) { if (!r.ok || !d.ok) throw new Error(d.message || 'Upload gagal'); return d; }); })
      .then(function (d) {
        values[target] = d.url;
        dirty = true;
        renderGroup(activeGroup);
        if (target === 'hero_image' && typeof window.CGVisualBuilderApplyHeroImage === 'function') {
          window.CGVisualBuilderApplyHeroImage(d.url);
        }
        setStatus('✓ Gambar berhasil diupload! Klik "Simpan & Tayangkan ke Website" untuk menyimpan.', 'success');
      })
      .catch(function (e) { setStatus('⚠ ' + (e.message || 'Upload gambar gagal.'), 'error'); })
      .finally(function () { if (button) button.disabled = false; });
  }

  window.CGVisualSettingsOpen = function (groupId) {
    if (!modal) createModal();
    modal.style.display = 'flex';
    loadSettings(groupId || 'identitas');
  };

  injectStyle();
  if (trigger) {
    trigger.addEventListener('click', function (ev) {
      ev.preventDefault();
      window.CGVisualSettingsOpen('identitas');
    });
  }
})();
