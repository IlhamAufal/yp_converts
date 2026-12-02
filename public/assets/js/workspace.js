/*
 * workspace.js - state UI yp_convert: unggah, TargetSelector, polling progres, unduh, riwayat sesi, tema.
 * Vanilla JS (IIFE), tanpa build step. Semua data server dirender lewat textContent / createElement
 * (tidak pernah innerHTML) agar aman dari XSS.
 */
(function () {
  'use strict';

  var THEME_KEY = 'yp_theme';
  function detectTheme() {
    try {
      var saved = window.localStorage.getItem(THEME_KEY);
      if (saved === 'dark' || saved === 'light') { return saved; }
    } catch (e) { /* abaikan */ }
    return (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
  }
  function applyTheme(theme, persist) {
    var dark = theme === 'dark';
    document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
    var metaTheme = document.querySelector('meta[name="theme-color"]');
    if (metaTheme) { metaTheme.setAttribute('content', dark ? '#1E1E1E' : '#E30613'); }
    if (persist) {
      try { window.localStorage.setItem(THEME_KEY, dark ? 'dark' : 'light'); } catch (e) { /* abaikan */ }
    }
    var btn = document.getElementById('themeToggle');
    if (btn) {
      btn.setAttribute('aria-pressed', dark ? 'true' : 'false');
      btn.setAttribute('aria-label', dark ? 'Aktifkan mode terang' : 'Aktifkan mode gelap');
      var lbl = btn.querySelector('.theme-label');
      if (lbl) { lbl.textContent = dark ? 'Mode Terang' : 'Mode Gelap'; }
    }
  }
  applyTheme(detectTheme(), false);

  var api = window.YPApi;
  var MAX_PARALLEL_UPLOADS = 2;
  var POLL_MS = 1200;
  var TERMINAL = { done: 1, failed: 1, canceled: 1 };

  /* ------------------------------------------------------------------ util */
  function $(id) { return document.getElementById(id); }

  function h(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined && text !== null) { n.textContent = text; }
    return n;
  }

  var SVG_NS = 'http://www.w3.org/2000/svg';
  function icon(name, cls) {
    var svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('class', cls || 'ic');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    var use = document.createElementNS(SVG_NS, 'use');
    use.setAttribute('href', (document.body.getAttribute('data-icons') || '') + '#i-' + name);
    svg.appendChild(use);
    return svg;
  }

  function clear(node) { while (node.firstChild) { node.removeChild(node.firstChild); } }

  function closeAllTooltips() {
    Array.prototype.forEach.call(document.querySelectorAll('.status-wrap.is-open, .has-tip.is-open'), function (n) {
      n.classList.remove('is-open');
    });
  }

  function formatBytes(n) {
    n = Number(n) || 0;
    var units = ['B', 'KB', 'MB', 'GB'];
    var i = 0;
    while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
    return (i === 0 ? String(Math.round(n)) : n.toLocaleString('id-ID', { maximumFractionDigits: 1 })) + ' ' + units[i];
  }

  function extOf(name) {
    var m = /\.([A-Za-z0-9]+)$/.exec(String(name || ''));
    return m ? m[1].toLowerCase() : '';
  }

  function shortId(id) { id = String(id || ''); return id.length > 10 ? '…' + id.slice(-8) : id; }

  function parseDate(value) {
    if (!value) { return NaN; }
    if (typeof value === 'number' || /^\d{9,}$/.test(String(value))) { return Number(value) * 1000; }
    var s = String(value);
    if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(s)) { s = s.replace(' ', 'T'); }
    return Date.parse(s);
  }

  function minutesLeft(expiresAt) {
    var t = parseDate(expiresAt);
    if (isNaN(t)) { return null; }
    return Math.max(0, Math.ceil((t - Date.now()) / 60000));
  }

  function clamp(n, lo, hi) { n = Number(n); if (!isFinite(n)) { n = 0; } return Math.min(hi, Math.max(lo, n)); }

  var CAT_LABEL = {
    document: 'Dokumen', doc: 'Dokumen', text: 'Dokumen', image: 'Gambar', pdf: 'PDF', spreadsheet: 'Spreadsheet',
    presentation: 'Presentasi', archive: 'Arsip', audio: 'Audio', video: 'Video', media: 'Audio & Video', markup: 'Teks & Markup'
  };
  function catLabel(c) {
    c = String(c || '').toLowerCase();
    if (CAT_LABEL[c]) { return CAT_LABEL[c]; }
    return c ? c.charAt(0).toUpperCase() + c.slice(1) : 'Lainnya';
  }

  var FMT_CAT = {
    pdf: 'pdf',
    docx: 'doc', doc: 'doc', odt: 'doc', rtf: 'doc', md: 'doc', txt: 'doc', html: 'doc', htm: 'doc',
    xlsx: 'sheet', xls: 'sheet', ods: 'sheet', csv: 'sheet',
    pptx: 'slide', ppt: 'slide', odp: 'slide',
    jpg: 'image', jpeg: 'image', png: 'image', webp: 'image', gif: 'image', svg: 'image', ico: 'image', bmp: 'image', tiff: 'image', tif: 'image',
    zip: 'archive', '7z': 'archive', tar: 'archive', gz: 'archive', mp4: 'archive', mp3: 'archive', wav: 'archive', ogg: 'archive', webm: 'archive'
  };
  function catKey(format, category) {
    var f = String(format || '').toLowerCase();
    if (FMT_CAT[f]) { return FMT_CAT[f]; }
    var c = String(category || '').toLowerCase();
    if (c === 'image') { return 'image'; }
    if (c === 'spreadsheet') { return 'sheet'; }
    if (c === 'presentation') { return 'slide'; }
    if (c === 'archive' || c === 'audio' || c === 'video' || c === 'media') { return 'archive'; }
    if (c === 'pdf') { return 'pdf'; }
    return 'doc';
  }
  function catIcon(key) { return key; }

  var ACTION_LABEL = { convert: 'Konversi', merge_pdf: 'Gabung PDF', archive: 'Buat Arsip' };
  var STATE_LABEL = { draft: 'Draf', queued: 'Antre', running: 'Diproses', done: 'Selesai', failed: 'Gagal', canceled: 'Dibatalkan' };

  /* ------------------------------------------------------------------ state */
  var S;
  function freshState() {
    return {
      view: 'home', mode: 'convert', prefer: null, jobId: null,
      files: [], queue: [], active: 0, pausedUntil: 0, pumpTimer: null, seq: 0,
      targets: null, actions: null, targetsGen: 0, selected: null, targetsError: null,
      starting: false, job: null, lastState: null, failed: 0, lastProgress: 0
    };
  }
  S = freshState();
  var knownActions = {};   // bertahan antar reset: { merge_pdf: {available, reason}, ... }
  var poll = { gen: 0, timer: null, fails: 0, id: null };
  var ttlTimer = null;
  var pendingMode = 'convert';
  var pendingPrefer = null;
  var bannerLines = [];

  /* ------------------------------------------------------------------ elemen */
  var E = {};
  function bindElements() {
    ['banner', 'bannerTitle', 'bannerList', 'bannerClose', 'toasts',
      'viewHome', 'viewWorkspace', 'viewProgress', 'homeTitle', 'wsTitle', 'pgTitle',
      'dropzone', 'fileInput', 'toolGrid', 'toolTabs', 'toolNotice', 'topNav', 'brandLink',
      'wsBack', 'wsCount', 'wsNote', 'wsCanvas', 'fileGrid', 'fab', 'fabBadge', 'wsSide',
      'modeSwitch', 'modeReason', 'targetPanel', 'targetSelector', 'actionHelp', 'sideTitle', 'sideError', 'startBtn', 'startBtnText',
      'pgCard', 'pgIcon', 'pgSub', 'pgBar', 'pgFill', 'pgNum', 'pgNet', 'pgLive', 'pgFiles', 'dlAll', 'dlList', 'ttlNote', 'ttlText', 'cancelBtn', 'againBtn',
      'enginePill', 'enginePillText', 'engineTipTitle', 'engineTipList', 'themeToggle',
      'upStrip', 'upText', 'upPct', 'upBar', 'upFill',
      'confirmModal', 'confirmMedia', 'confirmTitle', 'confirmMsg', 'confirmYes', 'confirmNo',
      'pdfModal', 'pdfTitle', 'pdfBody', 'pdfStatus', 'pdfCanvas', 'pdfPrev', 'pdfNext', 'pdfPage', 'pdfClose',
      'historyBtn', 'historyDrawer', 'drawerClose', 'drawerBody', 'scrim', 'siteHeader', 'main'
    ].forEach(function (id) { E[id] = $(id); });
    E.main = $('main');
  }

  /* ------------------------------------------------------------------ toast & banner */
  function toast(message, type, ms) {
    var t = h('div', 'toast' + (type ? ' is-' + type : ''));
    t.appendChild(h('span', 'toast-msg', message));
    var close = h('button', 'icon-btn');
    close.type = 'button';
    close.setAttribute('aria-label', 'Tutup pemberitahuan');
    close.appendChild(icon('x'));
    t.appendChild(close);
    function remove() { if (t.parentNode) { t.parentNode.removeChild(t); } }
    close.addEventListener('click', remove);
    E.toasts.appendChild(t);
    setTimeout(remove, ms || (type === 'error' ? 8000 : 5500));
  }

  function showBanner(title, lines) {
    bannerLines = bannerLines.concat(lines || []);
    E.bannerTitle.textContent = title;
    clear(E.bannerList);
    bannerLines.slice(0, 20).forEach(function (l) { E.bannerList.appendChild(h('li', null, l)); });
    if (bannerLines.length > 20) { E.bannerList.appendChild(h('li', null, '…dan ' + (bannerLines.length - 20) + ' lainnya.')); }
    E.banner.hidden = false;
    syncBannerHeight();
  }

  function syncBannerHeight() {
    var h = E.banner.hidden ? 0 : E.banner.offsetHeight + 16;
    document.documentElement.style.setProperty('--banner-h', h + 'px');
  }

  function clearBanner() {
    bannerLines = [];
    E.banner.hidden = true;
    syncBannerHeight();
    clear(E.bannerList);
  }

  /* ------------------------------------------------------------------ tampilan */
  var VIEW_TITLE = { home: 'YuSwitch! - Konversi File', workspace: 'Ruang Kerja - YuSwitch!', progress: 'Progres - YuSwitch!' };

  /* Tampilan progres punya URL (#job=<id>) supaya refresh dan tombol Back browser berfungsi. Ruang kerja sengaja tanpa URL. */
  var JOB_HASH = /^#job=([0-9A-Za-z_-]{8,64})$/;

  function syncJobUrl(name) {
    var cur = JOB_HASH.exec(location.hash);
    if (name === 'progress' && S.job && S.job.id) {
      if (cur && cur[1] === S.job.id) { return; }
      history.pushState({ view: 'progress' }, '', '#job=' + encodeURIComponent(S.job.id));
    } else if (name !== 'progress' && cur) {
      history.replaceState(null, '', location.pathname + location.search);
    }
  }

  function showView(name, opts) {
    opts = opts || {};
    S.view = name;
    syncJobUrl(name);
    E.viewHome.hidden = name !== 'home';
    E.viewWorkspace.hidden = name !== 'workspace';
    E.viewProgress.hidden = name !== 'progress';
    document.title = VIEW_TITLE[name];
    if (name !== 'progress') { stopPolling(); stopTtl(); }
    if (name === 'home') { setNavCurrent(currentFilterKey); }
    else { setNavCurrent(null); }
    window.scrollTo(0, 0);
    if (!opts.noFocus) {
      var target = name === 'home' ? E.homeTitle : name === 'workspace' ? E.wsTitle : E.pgTitle;
      target.focus({ preventScroll: true });
    }
    if (name === 'workspace') { observeSheet(); }
  }

  function setNavCurrent(key) {
    Array.prototype.forEach.call(E.topNav.children, function (b) {
      if (key && b.getAttribute('data-nav') === key) { b.setAttribute('aria-current', 'page'); }
      else { b.removeAttribute('aria-current'); }
    });
  }

  /* Tinggi bottom sheet (mobile) diekspos sebagai variabel CSS untuk FAB & padding kanvas. */
  var sheetObserved = false;
  function observeSheet() {
    if (sheetObserved || !window.ResizeObserver) { return; }
    sheetObserved = true;
    new ResizeObserver(function () {
      document.documentElement.style.setProperty('--sheet-h', Math.ceil(E.wsSide.getBoundingClientRect().height) + 'px');
    }).observe(E.wsSide);
  }

  /* ------------------------------------------------------------------ filter beranda */
  var currentFilterKey = 'all';

  function applyFilter(key) {
    currentFilterKey = key;
    var group = null, tool = null;
    if (key === 'merge_pdf' || key === 'archive') { tool = key; }
    else if (key !== 'all') { group = key; }

    Array.prototype.forEach.call(E.toolGrid.children, function (li) {
      var show = true;
      if (tool) { show = li.getAttribute('data-tool') === tool; }
      else if (group) { show = li.getAttribute('data-group') === group; }
      li.hidden = !show;
    });

    var tabs = E.toolTabs.querySelectorAll('.tab');
    var activeGroup = tool ? null : (group || 'all');
    Array.prototype.forEach.call(tabs, function (t, i) {
      var on = t.getAttribute('data-group') === activeGroup;
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = (on || (!activeGroup && i === 0)) ? 0 : -1;
    });

    var info = tool ? knownActions[tool] : null;
    if (info && info.available === false) {
      E.toolNotice.textContent = 'Segera hadir: ' + (info.reason || 'alat ini belum tersedia di server.');
      E.toolNotice.hidden = false;
    } else {
      E.toolNotice.hidden = true;
      E.toolNotice.textContent = '';
    }
    setNavCurrent(S.view === 'home' ? key : null);
  }

  function refreshToolFlags() {
    Array.prototype.forEach.call(E.toolGrid.querySelectorAll('.tool-card[data-mode]'), function (card) {
      var info = knownActions[card.getAttribute('data-mode')];
      var flag = card.querySelector('.tool-flag');
      if (flag) { flag.hidden = !(info && info.available === false); }
      card.classList.toggle('is-soon', !!(info && info.available === false));
      if (info && info.available === false) { card.setAttribute('aria-disabled', 'true'); }
      else if (!card.hasAttribute('data-soon')) { card.removeAttribute('aria-disabled'); }
    });
  }

  /* ------------------------------------------------------------------ navigasi */
  function hasWorkspaceFiles() { return S.files.length > 0; }

  /* Dialog konfirmasi (pengganti window.confirm). onYes dipanggil hanya bila pengguna memilih Lanjutkan. */
  function confirmDialog(opts, onYes) {
    var d = E.confirmModal;
    if (typeof d.showModal !== 'function') { if (window.confirm(opts.message)) { onYes(); } return; }
    var warning = opts.kind !== 'info';
    d.classList.toggle('is-warning', warning);
    E.confirmMedia.hidden = !warning;
    E.confirmTitle.textContent = opts.title || 'Konfirmasi';
    E.confirmMsg.textContent = opts.message;
    E.confirmYes.textContent = opts.yes || 'Lanjutkan';
    E.confirmNo.textContent = opts.no || 'Batal';
    var yes = false;
    function onClose() { d.removeEventListener('close', onClose); if (yes) { onYes(); } }
    d.addEventListener('close', onClose);
    E.confirmYes.onclick = function () { yes = true; d.close(); };
    E.confirmNo.onclick = function () { d.close(); };
    d.showModal();
    E.confirmNo.focus();
  }

  /* Jalankan go() langsung, atau setelah konfirmasi bila ada file di ruang kerja. */
  function confirmLeave(go) {
    if (S.view !== 'workspace' || !hasWorkspaceFiles()) { go(); return; }
    confirmDialog({
      title: 'Kembali ke Beranda?',
      message: 'File di ruang kerja akan dibuang. Lanjutkan?',
      yes: 'Ya, Kembali'
    }, function () { discardDraft(); go(); });
  }

  /* File di ruang kerja dibuang dari server juga, supaya tidak muncul lagi saat draft dipulihkan. */
  function discardDraft() {
    if (S.jobId) { api.del('jobs/' + encodeURIComponent(S.jobId)).then(null, function () { /* cleanup server akan menghapusnya */ }); }
  }

  function resetAll() {
    S.files.forEach(function (f) {
      if (f.status === 'uploading' && f.abort) { f.abort(); }
      if (f.thumb) { URL.revokeObjectURL(f.thumb); }
    });
    clearTimeout(S.pumpTimer);
    stopPolling();
    stopTtl();
    S = freshState();
    updateUploadStrip();
    E.sideError.hidden = true;
    E.sideError.textContent = '';
    clear(E.fileGrid);
    clear(E.targetSelector);
    updateModeUi();
  }

  function goHome(key) {
    confirmLeave(function () {
      resetAll();
      showView('home');
      applyFilter(key || 'all');
    });
  }

  /* ------------------------------------------------------------------ unggah */
  function addFiles(fileList, opts) {
    opts = opts || {};
    var list = Array.prototype.slice.call(fileList || []);
    if (!list.length || S.view === 'progress') { return; }
    clearBanner();

    if (S.files.length === 0) {
      S.mode = opts.mode || 'convert';
      S.prefer = opts.prefer || null;
    }

    list.forEach(function (file) {
      var entry = {
        key: 'f' + (++S.seq), file: file, id: null, name: file.name, size: file.size,
        format: extOf(file.name), category: '', status: 'queued', progress: 0, thumb: null, node: null, retries: 0, abort: null, mime: file.type || ''
      };
      if (/^image\/(png|jpe?g|gif|webp|bmp)$/.test(entry.mime) && file.size < 25 * 1024 * 1024) {
        try { entry.thumb = URL.createObjectURL(file); } catch (e) { entry.thumb = null; }
      }
      S.files.push(entry);
      S.queue.push(entry);
    });

    if (S.view !== 'workspace') { showView('workspace'); }
    updateModeUi();
    renderFiles();
    renderTargetPlaceholder();
    updateStart();
    pump();
  }

  function pump() {
    var wait = S.pausedUntil - Date.now();
    if (wait > 0) {
      clearTimeout(S.pumpTimer);
      S.pumpTimer = setTimeout(pump, wait + 50);
      return;
    }
    while (S.active < MAX_PARALLEL_UPLOADS && S.queue.length) {
      // Unggahan pertama harus selesai dulu agar job_id diketahui dan dipakai bersama.
      if (!S.jobId && S.active > 0) { break; }
      startUpload(S.queue.shift());
    }
    if (S.active === 0 && S.queue.length === 0) { uploadsSettled(); }
  }

  function startUpload(entry) {
    var gen = S; // referensi state; jika reset, hasil diabaikan
    var fd = new FormData();
    fd.append('file', entry.file, entry.file.name);
    if (S.jobId) { fd.append('job_id', S.jobId); }
    entry.status = 'uploading';
    entry.progress = 0;
    S.active++;
    S.lastProgress = Date.now();
    updateCard(entry);

    var p = api.upload('upload', fd, function (loaded, total) {
      entry.progress = total ? loaded / total : 0;
      S.lastProgress = Date.now();
      updateCard(entry);
      updateUploadStrip();
    });
    entry.abort = p.abort;

    p.then(function (res) {
      if (gen !== S) { return; }
      var f = (res && res.file) || {};
      S.jobId = res.job_id || S.jobId;
      entry.id = f.id;
      entry.name = f.name || entry.name;
      entry.size = f.size !== undefined ? f.size : entry.size;
      entry.format = f.format || entry.format;
      entry.category = f.category || '';
      entry.status = 'done';
      entry.progress = 1;
      entry.abort = null;
      S.lastProgress = Date.now();
      updateCard(entry);
    }, function (err) {
      if (gen !== S) { return; }
      entry.abort = null;
      if (err.code === 'aborted') { return; }
      if (err.status === 429 && entry.retries < 2) {
        entry.retries++;
        entry.status = 'queued';
        var secs = clamp(err.retryAfter || 5, 1, 60);
        S.pausedUntil = Date.now() + secs * 1000;
        S.queue.unshift(entry);
        updateCard(entry);
        toast(err.message + ' Mencoba lagi dalam ' + secs + ' detik.', 'warn');
        return;
      }
      rejectEntry(entry, err);
    }).then(function () {
      if (gen !== S) { return; }
      S.active--;
      renderCounts();
      pump();
    });
  }

  /* ------------------------------------------------------------------ progres unggah keseluruhan */
  var stripTimer = null;
  var STALL_MS = 15000;

  function updateUploadStrip() {
    if (!E.upStrip) { return; }
    var pending = S.files.filter(function (f) { return f.status !== 'done'; });
    if (!pending.length && !S.failed) {
      E.upStrip.hidden = true;
      if (stripTimer) { clearInterval(stripTimer); stripTimer = null; }
      return;
    }
    if (pending.length && !stripTimer) { stripTimer = setInterval(updateUploadStrip, 3000); }
    if (!pending.length && stripTimer) { clearInterval(stripTimer); stripTimer = null; }

    var total = 0, loaded = 0, done = 0;
    S.files.forEach(function (f) {
      var size = Math.max(1, f.size || 0);
      total += size;
      if (f.status === 'done') { loaded += size; done++; } else { loaded += size * (f.progress || 0); }
    });
    var pct = total ? Math.min(100, Math.floor(loaded / total * 100)) : 0;
    var stalled = pending.some(function (f) { return f.status === 'uploading'; }) && Date.now() - S.lastProgress > STALL_MS;
    var text;
    if (!pending.length) {
      text = S.failed + ' file gagal diunggah. Lihat pesan galat di atas.';
    } else if (stalled) {
      text = 'Tidak ada kemajuan selama ' + Math.round(STALL_MS / 1000) + ' detik. Koneksi mungkin lambat atau server sibuk. Masih mencoba…';
    } else if (pct >= 100) {
      text = 'Menunggu server memproses file…';
    } else {
      text = 'Mengunggah ' + (done + 1 > S.files.length ? S.files.length : done + 1) + ' dari ' + S.files.length + ' file…';
      if (S.failed) { text += ' (' + S.failed + ' gagal)'; }
    }
    E.upStrip.hidden = false;
    E.upStrip.classList.toggle('is-stalled', stalled);
    E.upStrip.classList.toggle('is-error', !pending.length && S.failed > 0);
    E.upText.textContent = text;
    E.upPct.textContent = pct + '%';
    E.upFill.style.width = pct + '%';
    E.upBar.setAttribute('aria-valuenow', String(pct));
  }

  /* ------------------------------------------------------------------ pratinjau PDF (pdf.js, dimuat saat pertama dipakai) */
  var pdfLib = null;
  var pv = { doc: null, page: 1, token: 0, task: null };

  function loadPdfjs() {
    if (!pdfLib) {
      var src = document.body.getAttribute('data-pdfjs');
      var worker = document.body.getAttribute('data-pdfjs-worker');
      pdfLib = import(src).then(function (lib) {
        lib.GlobalWorkerOptions.workerSrc = worker;
        return lib;
      }, function (err) { pdfLib = null; throw err; });
    }
    return pdfLib;
  }

  function pdfMessage(text) {
    E.pdfStatus.textContent = text || '';
    E.pdfStatus.hidden = !text;
    E.pdfCanvas.hidden = !!text;
  }

  function openPdfPreview(entry) {
    if (!entry.file || typeof E.pdfModal.showModal !== 'function') { return; }
    var token = ++pv.token;
    E.pdfTitle.textContent = entry.name;
    pv.doc = null;
    pv.page = 1;
    E.pdfPage.textContent = '-';
    E.pdfPrev.disabled = true;
    E.pdfNext.disabled = true;
    pdfMessage('Memuat pratinjau…');
    if (!E.pdfModal.open) { E.pdfModal.showModal(); }

    Promise.all([loadPdfjs(), entry.file.arrayBuffer()]).then(function (r) {
      return r[0].getDocument({ data: new Uint8Array(r[1]) }).promise;
    }).then(function (doc) {
      if (token !== pv.token || !E.pdfModal.open) { doc.destroy(); return; }
      pv.doc = doc;
      renderPdfPage(1);
    }).catch(function (err) {
      if (token !== pv.token) { return; }
      pdfMessage(err && err.name === 'PasswordException'
        ? 'PDF ini diproteksi password sehingga tidak bisa dipratinjau.'
        : 'PDF tidak dapat ditampilkan. File mungkin rusak atau browser tidak mendukung.');
    });
  }

  function renderPdfPage(n) {
    var doc = pv.doc;
    if (!doc) { return; }
    n = clamp(n, 1, doc.numPages);
    pv.page = n;
    var token = pv.token;
    if (pv.task) { try { pv.task.cancel(); } catch (e) { /* abaikan */ } }
    E.pdfPage.textContent = n + ' / ' + doc.numPages;
    E.pdfPrev.disabled = n <= 1;
    E.pdfNext.disabled = n >= doc.numPages;

    doc.getPage(n).then(function (page) {
      if (token !== pv.token) { return; }
      var base = page.getViewport({ scale: 1 });
      var avail = Math.max(240, E.pdfBody.clientWidth - 24);
      var scale = Math.min(avail / base.width, 3);
      var dpr = window.devicePixelRatio || 1;
      var vp = page.getViewport({ scale: scale * dpr });
      var c = E.pdfCanvas;
      c.width = Math.floor(vp.width);
      c.height = Math.floor(vp.height);
      c.style.width = Math.floor(vp.width / dpr) + 'px';
      pdfMessage('');
      E.pdfBody.scrollTop = 0;
      pv.task = page.render({ canvasContext: c.getContext('2d'), viewport: vp });
      return pv.task.promise;
    }).catch(function (err) {
      if (err && err.name === 'RenderingCancelledException') { return; }
      if (token === pv.token) { pdfMessage('Halaman ini gagal ditampilkan.'); }
    });
  }

  function closePdfPreview() {
    pv.token++;
    if (pv.task) { try { pv.task.cancel(); } catch (e) { /* abaikan */ } pv.task = null; }
    if (pv.doc) { pv.doc.destroy(); pv.doc = null; }
    E.pdfCanvas.width = 0;
    E.pdfCanvas.height = 0;
  }

  function initPdfPreview() {
    E.pdfClose.addEventListener('click', function () { E.pdfModal.close(); });
    E.pdfModal.addEventListener('close', closePdfPreview);
    // Klik di luar kotak dialog (pada backdrop) menutup modal.
    E.pdfModal.addEventListener('click', function (ev) { if (ev.target === E.pdfModal) { E.pdfModal.close(); } });
    E.pdfPrev.addEventListener('click', function () { renderPdfPage(pv.page - 1); });
    E.pdfNext.addEventListener('click', function () { renderPdfPage(pv.page + 1); });
    E.pdfModal.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowLeft') { renderPdfPage(pv.page - 1); }
      else if (ev.key === 'ArrowRight') { renderPdfPage(pv.page + 1); }
    });
    var rt = null;
    window.addEventListener('resize', function () {
      if (!E.pdfModal.open || !pv.doc) { return; }
      clearTimeout(rt);
      rt = setTimeout(function () { renderPdfPage(pv.page); }, 200);
    });
  }
  function rejectEntry(entry, err) {
    S.failed++;
    removeEntryLocal(entry);
    showBanner('File ditolak', [entry.name + ': ' + err.message]);
    renderFiles();
  }

  function removeEntryLocal(entry) {
    var i = S.files.indexOf(entry);
    if (i !== -1) { S.files.splice(i, 1); }
    var q = S.queue.indexOf(entry);
    if (q !== -1) { S.queue.splice(q, 1); }
    if (entry.thumb) { URL.revokeObjectURL(entry.thumb); entry.thumb = null; }
    if (entry.node && entry.node.parentNode) { entry.node.parentNode.removeChild(entry.node); }
  }

  function doneFiles() { return S.files.filter(function (f) { return f.status === 'done'; }); }

  function uploadsSettled() {
    renderCounts();
    if (S.files.length === 0) {
      // Semua file ditolak: kembali ke beranda (banner tetap tampil).
      var keepBanner = bannerLines.slice();
      resetAll();
      showView('home', { noFocus: true });
      applyFilter(currentFilterKey);
      if (keepBanner.length) { E.banner.hidden = false; syncBannerHeight(); }
      return;
    }
    if (doneFiles().length) { loadTargets(); }
    updateStart();
  }

  function removeFile(entry) {
    if (entry.status === 'uploading' && entry.abort) { entry.abort(); S.active = Math.max(0, S.active - 1); }
    var finish = function () {
      removeEntryLocal(entry);
      renderFiles();
      if (S.files.length === 0) { resetAll(); showView('home'); applyFilter(currentFilterKey); return; }
      updateStart();
      pump();
    };
    if (entry.status === 'done' && entry.id && S.jobId) {
      var btn = entry.node && entry.node.querySelector('.fc-remove');
      if (btn) { btn.disabled = true; }
      api.del('jobs/' + encodeURIComponent(S.jobId) + '/files/' + encodeURIComponent(entry.id)).then(finish, function (err) {
        if (btn) { btn.disabled = false; }
        toast(err.message, 'error');
      });
    } else {
      finish();
    }
  }

  /* ------------------------------------------------------------------ FileCard */
  function buildCard(entry) {
    var li = h('li');
    var card = h('article', 'file-card');
    card.setAttribute('data-key', entry.key);

    var rm = h('button', 'fc-remove');
    rm.type = 'button';
    rm.appendChild(icon('x'));
    rm.addEventListener('click', function () { removeFile(entry); });
    card.appendChild(rm);

    var order = h('div', 'fc-order');
    var grip = h('span', 'fc-grip');
    grip.appendChild(icon('grip'));
    var num = h('span', 'fc-num');
    num.setAttribute('data-role', 'num');
    var left = h('button', 'fc-move'); left.type = 'button'; left.appendChild(icon('arrow-left'));
    var right = h('button', 'fc-move'); right.type = 'button'; right.appendChild(icon('arrow-right'));
    left.addEventListener('click', function () { moveFile(entry, -1); });
    right.addEventListener('click', function () { moveFile(entry, 1); });
    left.setAttribute('data-role', 'left');
    right.setAttribute('data-role', 'right');
    order.appendChild(grip); order.appendChild(num); order.appendChild(left); order.appendChild(right);
    card.appendChild(order);

    var thumb = h('div', 'fc-thumb');
    thumb.setAttribute('data-role', 'thumb');
    card.appendChild(thumb);

    var name = h('div', 'fc-name');
    name.setAttribute('data-role', 'name');
    card.appendChild(name);

    var meta = h('div', 'fc-meta');
    meta.appendChild(h('span')).setAttribute('data-role', 'size');
    var pvEl = h('button', 'fc-preview');
    pvEl.type = 'button';
    pvEl.setAttribute('data-role', 'preview');
    pvEl.appendChild(icon('eye'));
    pvEl.setAttribute('data-tip', 'Preview File');
    pvEl.hidden = true;
    pvEl.addEventListener('click', function () { openPdfPreview(entry); });
    meta.appendChild(pvEl);
    var st = h('span', 'fc-status');
    st.setAttribute('data-role', 'status');
    meta.appendChild(st);
    card.appendChild(meta);

    var bar = h('div', 'fc-bar');
    bar.appendChild(h('span'));
    bar.setAttribute('data-role', 'bar');
    card.appendChild(bar);

    // Reorder (mode Gabung PDF): seret & lepas.
    card.addEventListener('dragstart', function (ev) {
      if (S.mode !== 'merge_pdf') { ev.preventDefault(); return; }
      dragKey = entry.key;
      card.classList.add('is-dragging');
      ev.dataTransfer.effectAllowed = 'move';
      try { ev.dataTransfer.setData('text/plain', entry.key); } catch (e) { /* abaikan */ }
    });
    card.addEventListener('dragend', function () { dragKey = null; card.classList.remove('is-dragging'); clearDropMarks(); });
    card.addEventListener('dragover', function (ev) {
      if (!dragKey || dragKey === entry.key) { return; }
      ev.preventDefault();
      card.classList.add('is-drop-target');
    });
    card.addEventListener('dragleave', function () { card.classList.remove('is-drop-target'); });
    card.addEventListener('drop', function (ev) {
      if (!dragKey) { return; }
      ev.preventDefault();
      ev.stopPropagation();
      var from = S.files.filter(function (f) { return f.key === dragKey; })[0];
      var to = S.files.indexOf(entry);
      if (from) { relocate(from, to); }
      dragKey = null;
      clearDropMarks();
    });

    li.appendChild(card);
    entry.node = li;
    return li;
  }

  var dragKey = null;
  function clearDropMarks() {
    Array.prototype.forEach.call(E.fileGrid.querySelectorAll('.is-drop-target'), function (n) { n.classList.remove('is-drop-target'); });
  }

  function updateCard(entry) {
    if (!entry.node) { return; }
    var card = entry.node.firstChild;
    var key = catKey(entry.format, entry.category);
    card.className = 'file-card cat-' + key + (entry.status === 'uploading' ? ' is-uploading' : '');
    card.draggable = S.mode === 'merge_pdf';
    var q = function (r) { return card.querySelector('[data-role="' + r + '"]'); };

    card.querySelector('.fc-remove').setAttribute('aria-label', 'Hapus ' + entry.name);

    var thumb = q('thumb');
    if (!thumb.firstChild || thumb.getAttribute('data-k') !== (entry.thumb ? 'img' : key)) {
      clear(thumb);
      if (entry.thumb) {
        var img = document.createElement('img');
        img.alt = '';
        img.src = entry.thumb;
        thumb.appendChild(img);
      } else {
        thumb.appendChild(icon(catIcon(key)));
      }
      thumb.setAttribute('data-k', entry.thumb ? 'img' : key);
    }

    var nm = q('name');
    nm.textContent = entry.name;
    nm.title = entry.name;
    q('size').textContent = formatBytes(entry.size);
    var pvBtn = q('preview');
    pvBtn.hidden = !(entry.format === 'pdf' && entry.file);
    pvBtn.setAttribute('aria-label', 'Preview File ' + entry.name);

    var status = q('status');
    var bar = q('bar');
    if (entry.status === 'uploading') {
      var pct = Math.round(entry.progress * 100);
      status.textContent = pct >= 100 ? 'Memproses…' : pct + '%';
      bar.hidden = false;
      bar.firstChild.style.width = pct + '%';
    } else if (entry.status === 'queued') {
      status.textContent = 'Antre';
      bar.hidden = true;
    } else {
      status.textContent = '';
      bar.hidden = true;
    }
  }

  function renderFiles() {
    var grid = E.fileGrid;
    var active = document.activeElement;
    var keepFocus = active && grid.contains(active) ? { key: active.closest('.file-card').getAttribute('data-key'), cls: active.className, role: active.getAttribute('data-role') } : null;

    S.files.forEach(function (entry) {
      if (!entry.node) { buildCard(entry); }
      updateCard(entry);
      grid.appendChild(entry.node);
    });
    var tile = grid.querySelector('.add-tile-li');
    if (!tile) {
      tile = h('li', 'add-tile-li');
      var b = h('button', 'add-tile');
      b.type = 'button';
      var plus = h('span', 'plus');
      plus.appendChild(icon('plus'));
      b.appendChild(plus);
      b.appendChild(h('span', null, 'Tambah File'));
      b.addEventListener('click', openPicker);
      tile.appendChild(b);
    }
    grid.appendChild(tile);

    grid.classList.toggle('merge-on', S.mode === 'merge_pdf');
    refreshOrderControls();
    renderCounts();

    if (keepFocus) {
      var card = grid.querySelector('[data-key="' + keepFocus.key + '"]');
      var btn = card && (keepFocus.role ? card.querySelector('[data-role="' + keepFocus.role + '"]') : card.querySelector('.fc-remove'));
      if (btn && !btn.disabled) { btn.focus(); }
    }
  }

  function refreshOrderControls() {
    S.files.forEach(function (entry, i) {
      var card = entry.node && entry.node.firstChild;
      if (!card) { return; }
      card.draggable = S.mode === 'merge_pdf';
      card.querySelector('[data-role="num"]').textContent = String(i + 1);
      var l = card.querySelector('[data-role="left"]');
      var r = card.querySelector('[data-role="right"]');
      l.disabled = i === 0;
      r.disabled = i === S.files.length - 1;
      l.setAttribute('aria-label', 'Pindahkan ' + entry.name + ' lebih awal (sekarang urutan ' + (i + 1) + ')');
      r.setAttribute('aria-label', 'Pindahkan ' + entry.name + ' lebih akhir (sekarang urutan ' + (i + 1) + ')');
    });
  }

  function moveFile(entry, delta) {
    var i = S.files.indexOf(entry);
    relocate(entry, i + delta);
  }

  function relocate(entry, to) {
    var from = S.files.indexOf(entry);
    if (from === -1 || to < 0 || to >= S.files.length || from === to) { return; }
    S.files.splice(from, 1);
    S.files.splice(to, 0, entry);
    renderFiles();
  }

  function renderCounts() {
    updateUploadStrip();
    var n = doneFiles().length;
    var uploading = S.files.length - n;
    E.wsCount.textContent = n + ' File Diunggah' + (uploading > 0 ? ' • ' + uploading + ' menunggu' : '');
    E.fabBadge.textContent = String(S.files.length);
    E.fab.setAttribute('aria-label', 'Tambah file (saat ini ' + S.files.length + ' file)');
  }

  /* ------------------------------------------------------------------ pemilih file */
  function openPicker(accept) {
    E.fileInput.accept = typeof accept === 'string' ? accept : (S.mode === 'merge_pdf' ? '.pdf,application/pdf' : '');
    E.fileInput.click();
  }

  /* ------------------------------------------------------------------ mode & aksi */
  function actionInfo(mode) {
    if (mode === 'convert') { return { available: true }; }
    return knownActions[mode] || null;
  }

  function setMode(mode) {
    var info = actionInfo(mode);
    if (info && info.available === false) {
      E.modeReason.textContent = 'Segera hadir: ' + (info.reason || 'alat ini belum tersedia di server.');
      E.modeReason.hidden = false;
      return false;
    }
    E.modeReason.hidden = true;
    E.modeReason.textContent = '';
    S.mode = mode;
    updateModeUi();
    renderFiles();
    updateStart();
    return true;
  }

  function updateModeUi() {
    Array.prototype.forEach.call(E.modeSwitch.querySelectorAll('.mode-btn'), function (b) {
      var m = b.getAttribute('data-mode');
      b.setAttribute('aria-pressed', m === S.mode ? 'true' : 'false');
      var info = actionInfo(m);
      if (info && info.available === false) {
        b.setAttribute('aria-disabled', 'true');
        b.title = info.reason || 'Segera hadir';
      } else {
        b.removeAttribute('aria-disabled');
        b.removeAttribute('title');
      }
    });

    var convert = S.mode === 'convert';
    E.targetPanel.hidden = !convert;
    E.sideTitle.textContent = convert ? 'Pengaturan Konversi' : (S.mode === 'merge_pdf' ? 'Pengaturan Gabung PDF' : 'Pengaturan Arsip');
    E.startBtnText.textContent = convert ? 'Konversi Sekarang' : (S.mode === 'merge_pdf' ? 'Gabung PDF Sekarang' : 'Buat Arsip ZIP');

    if (S.mode === 'merge_pdf') {
      E.wsNote.textContent = 'Atur urutan: seret kartu, atau pakai tombol panah pada kartu. Nomor 1 menjadi halaman pertama.';
      E.wsNote.hidden = false;
      E.actionHelp.textContent = 'Minimal 2 file PDF. File digabung sesuai nomor urut pada kartu.';
      E.actionHelp.hidden = false;
    } else if (S.mode === 'archive') {
      E.wsNote.hidden = true;
      E.actionHelp.textContent = 'Semua file yang diunggah akan dikemas dalam satu arsip ZIP.';
      E.actionHelp.hidden = false;
    } else {
      E.wsNote.hidden = true;
      E.actionHelp.hidden = true;
    }
  }

  /* ------------------------------------------------------------------ TargetSelector */
  function renderTargetPlaceholder() {
    if (S.mode !== 'convert') { return; }
    if (S.targets) { return; }
    clear(E.targetSelector);
    E.targetSelector.appendChild(h('p', 'tg-empty', 'Format tujuan muncul setelah unggahan selesai.'));
  }

  function renderTargetSkeleton() {
    clear(E.targetSelector);
    E.targetSelector.setAttribute('aria-busy', 'true');
    var g = h('div', 'tg-skel-grid');
    for (var i = 0; i < 6; i++) { g.appendChild(h('div', 'tg-skel')); }
    E.targetSelector.appendChild(g);
  }

  function loadTargets() {
    if (!S.jobId || !doneFiles().length) { return; }
    var gen = ++S.targetsGen;
    var state = S;
    S.targetsError = null;
    renderTargetSkeleton();
    updateStart();
    api.get('targets?job_id=' + encodeURIComponent(S.jobId)).then(function (res) {
      if (state !== S || gen !== S.targetsGen) { return; }
      S.targets = res.targets || [];
      S.actions = res.actions || [];
      (res.actions || []).forEach(function (a) { knownActions[a.action] = { available: !!a.available, reason: a.reason || '' }; });
      refreshToolFlags();
      var info = actionInfo(S.mode);
      // Aksi yang engine-nya tidak terpasang tidak dikirim server: kembali ke mode konversi.
      if (!info) { info = { available: false, reason: 'alat ini tidak tersedia di server ini.' }; }
      var fellBack = false;
      if (info && info.available === false) {
        E.modeReason.textContent = 'Tidak tersedia: ' + (info.reason || 'alat ini tidak tersedia di server ini.');
        E.modeReason.hidden = false;
        S.mode = 'convert';
        fellBack = true;
      }
      updateModeUi();
      if (fellBack) { renderFiles(); }
      if (S.selected && !targetAvailable(S.selected)) { S.selected = null; }
      if (!S.selected && S.prefer && targetAvailable(S.prefer)) { S.selected = S.prefer; }
      renderTargets();
      updateStart();
    }, function (err) {
      if (state !== S || gen !== S.targetsGen) { return; }
      S.targetsError = err.message;
      renderTargets();
      updateStart();
    });
  }

  function targetAvailable(fmt) {
    return (S.targets || []).some(function (t) { return t.format === fmt && t.available; });
  }

  function stepCount(steps) {
    if (Array.isArray(steps)) { return steps.length; }
    var n = Number(steps);
    return isFinite(n) ? n : 0;
  }

  /* Urutan tampil format tujuan: yang cocok dengan alat yang dipilih (S.prefer) paling atas, lalu yang umum dipakai. */
  var POPULAR = ['pdf', 'docx', 'png', 'jpg', 'xlsx', 'pptx', 'webp', 'txt', 'zip'];
  function targetRank(t) {
    if (S.prefer && t.format === S.prefer) { return -1; }
    var i = POPULAR.indexOf(String(t.format));
    return i === -1 ? POPULAR.length : i;
  }

  function renderTargets() {
    var root = E.targetSelector;
    root.setAttribute('aria-busy', 'false');
    clear(root);

    if (S.targetsError) {
      root.appendChild(h('p', 'side-error', S.targetsError));
      var retry = h('button', 'btn btn-secondary', 'Coba lagi');
      retry.type = 'button';
      retry.addEventListener('click', loadTargets);
      root.appendChild(retry);
      return;
    }
    var targets = S.targets || [];
    if (!targets.length) {
      root.appendChild(h('p', 'tg-empty', 'Tidak ada format tujuan untuk file ini. Engine yang dibutuhkan mungkin belum terpasang, atau kombinasi file tidak cocok.'));
      return;
    }

    var groups = {};
    var order = [];
    targets.forEach(function (t) {
      var c = String(t.category || 'lainnya').toLowerCase();
      if (!groups[c]) { groups[c] = []; order.push(c); }
      groups[c].push(t);
    });
    function groupRank(c) { return Math.min.apply(null, groups[c].filter(function (t) { return t.available; }).map(targetRank).concat([99])); }
    order.sort(function (a, b) { return groupRank(a) - groupRank(b); });

    var uid = 0;
    order.forEach(function (c) {
      var fs = h('fieldset', 'tg-group');
      fs.appendChild(h('legend', null, catLabel(c)));
      var grid = h('div', 'tg-grid');
      groups[c].sort(function (a, b) {
        return ((b.available ? 1 : 0) - (a.available ? 1 : 0)) || (targetRank(a) - targetRank(b));
      });
      groups[c].forEach(function (t) {
        var fmt = String(t.format || '');
        var steps = stepCount(t.steps);
        if (t.available) {
          var lab = h('label', 'tg-opt');
          var input = document.createElement('input');
          input.type = 'radio';
          input.name = 'target_format';
          input.value = fmt;
          input.checked = S.selected === fmt;
          input.setAttribute('aria-label', (t.name || fmt.toUpperCase()) + (steps > 1 ? ', ' + steps + ' langkah konversi' : ''));
          input.addEventListener('change', function () { S.selected = fmt; E.sideError.hidden = true; updateStart(); });
          var box = h('span', 'tg-box');
          var txt = h('span', null, fmt);
          box.appendChild(txt);
          if (S.prefer && fmt === S.prefer) { box.appendChild(h('span', 'tg-steps', 'Disarankan')); box.style.flexDirection = 'column'; box.style.gap = '0'; }
          if (steps > 1) { box.appendChild(h('span', 'tg-steps', steps + ' langkah')); box.style.flexDirection = 'column'; box.style.gap = '0'; }
          lab.appendChild(input);
          lab.appendChild(box);
          grid.appendChild(lab);
        } else {
          var wrap = h('div', 'tg-opt is-disabled has-tip');
          var dbox = h('span', 'tg-box', fmt);
          dbox.setAttribute('aria-disabled', 'true');
          var tipId = 'tgtip-' + (++uid) + '-' + fmt.replace(/[^a-z0-9]/gi, '');
          var info = h('button', 'tg-info');
          info.type = 'button';
          info.setAttribute('aria-label', fmt.toUpperCase() + ' tidak tersedia: ' + (t.reason || 'alasan tidak diketahui'));
          info.setAttribute('aria-describedby', tipId);
          info.appendChild(icon('info'));
          info.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var opening = !wrap.classList.contains('is-open');
            closeAllTooltips();
            if (opening) { wrap.classList.add('is-open'); }
          });
          var tip = h('div', 'tooltip', t.reason || 'Tidak tersedia.');
          tip.id = tipId;
          tip.setAttribute('role', 'tooltip');
          wrap.appendChild(dbox);
          wrap.appendChild(info);
          wrap.appendChild(tip);
          grid.appendChild(wrap);
        }
      });
      fs.appendChild(grid);
      root.appendChild(fs);
    });
  }

  /* ------------------------------------------------------------------ tombol mulai */
  function updateStart() {
    var n = doneFiles().length;
    var busy = S.files.length - n > 0 || S.starting;
    var ok = false;
    if (n > 0 && !busy) {
      if (S.mode === 'convert') { ok = !!S.selected && targetAvailable(S.selected); }
      else if (S.mode === 'merge_pdf') { ok = n >= 2; }
      else { ok = true; }
    }
    E.startBtn.disabled = !ok;
  }

  function startJob() {
    if (E.startBtn.disabled || S.starting) { return; }
    var payload = { job_id: S.jobId, action: S.mode, target_format: null, options: {} };
    if (S.mode === 'convert') { payload.target_format = S.selected; }
    else if (S.mode === 'merge_pdf') {
      payload.target_format = 'pdf';
      payload.options = { order: doneFiles().map(function (f) { return f.id; }) };
    } else { payload.target_format = 'zip'; }

    S.starting = true;
    E.sideError.hidden = true;
    updateStart();
    var state = S;
    api.post('jobs', payload).then(function (res) {
      if (state !== S) { return; }
      S.starting = false;
      var job = res.job;
      S.job = job;
      S.lastState = null;
      showView('progress');
      renderJob(job);
      startPolling(job.id);
    }, function (err) {
      if (state !== S) { return; }
      S.starting = false;
      var msg = err.message;
      if (err.status === 429 && err.retryAfter) { msg += ' Coba lagi dalam ' + err.retryAfter + ' detik.'; }
      E.sideError.textContent = msg;
      E.sideError.hidden = false;
      updateStart();
      if (err.status === 429 && err.retryAfter) {
        E.startBtn.disabled = true;
        setTimeout(updateStart, clamp(err.retryAfter, 1, 120) * 1000);
      }
    });
  }

  /* ------------------------------------------------------------------ polling */
  function stopPolling() {
    clearTimeout(poll.timer);
    poll.gen++;
    poll.timer = null;
    poll.id = null;
    poll.fails = 0;
  }

  function startPolling(id) {
    stopPolling();
    poll.id = id;
    var gen = poll.gen;
    poll.fails = 0;

    function schedule(ms) { poll.timer = setTimeout(tick, ms); }

    function tick() {
      api.get('jobs/' + encodeURIComponent(id)).then(function (job) {
        if (gen !== poll.gen) { return; }
        poll.fails = 0;
        E.pgNet.hidden = true;
        S.job = job;
        renderJob(job);
        if (!TERMINAL[job.state]) { schedule(POLL_MS); }
      }, function (err) {
        if (gen !== poll.gen) { return; }
        if (err.status === 404) { jobExpired(); return; }
        if (err.status === 429) {
          var secs = clamp(err.retryAfter || 5, 1, 120);
          E.pgNet.textContent = 'Terlalu banyak permintaan. Memantau lagi dalam ' + secs + ' detik…';
          E.pgNet.hidden = false;
          schedule(secs * 1000);
          return;
        }
        if (err.status >= 400 && err.status < 500) {
          toast(err.message, 'error');
          stopPolling();
          goHomeSilently();
          return;
        }
        poll.fails++;
        var wait = Math.min(POLL_MS * Math.pow(2, poll.fails), 15000);
        E.pgNet.textContent = 'Koneksi terputus. Mencoba lagi dalam ' + Math.ceil(wait / 1000) + ' detik…';
        E.pgNet.hidden = false;
        schedule(wait);
      });
    }
    schedule(POLL_MS);
  }

  function goHomeSilently() {
    resetAll();
    showView('home');
    applyFilter('all');
  }

  function jobExpired() {
    stopPolling();
    goHomeSilently();
    toast('Job sudah dihapus karena kedaluwarsa.', 'warn', 9000);
  }

  /* ------------------------------------------------------------------ tampilan progres */
  var PG_TITLE = { draft: 'Menyiapkan…', queued: 'Menunggu antrean…', running: 'Sedang memproses…', done: 'File Anda Sudah Siap!', failed: 'Konversi gagal', canceled: 'Job dibatalkan' };
  var pgRows = {}; // fileId -> {li, name, sub, pct, ico}
  var pgJobId = null;
  var dlSignature = '';

  function stepText(step) {
    if (!step) { return ''; }
    return 'Langkah ' + step.index + '/' + step.total + ': ' + String(step.from || '').toUpperCase() + ' → ' + String(step.to || '').toUpperCase();
  }

  function renderJob(job) {
    var state = TERMINAL[job.state] || job.state === 'running' ? job.state : 'queued';
    var changed = S.lastState !== state;
    E.pgCard.setAttribute('data-state', state);
    E.pgTitle.textContent = PG_TITLE[job.state] || PG_TITLE.queued;

    var label = (ACTION_LABEL[job.action] || 'Konversi') + (job.target_format ? ' → ' + String(job.target_format).toUpperCase() : '');
    E.pgSub.textContent = label + ' • ' + shortId(job.id);
    E.pgSub.classList.add('mono');

    var pct = state === 'done' ? 100 : Math.round(clamp(job.progress, 0, 100));
    E.pgFill.style.width = pct + '%';
    E.pgNum.textContent = pct + '%';
    E.pgBar.setAttribute('aria-valuenow', String(pct));

    // Ikon status besar
    clear(E.pgIcon);
    if (state === 'done') { E.pgIcon.appendChild(icon('check')); }
    else if (state === 'failed') { E.pgIcon.appendChild(icon('alert')); }
    else if (state === 'canceled') { E.pgIcon.appendChild(icon('x')); }

    renderPgFiles(job);

    E.cancelBtn.hidden = !(state === 'queued' || state === 'running');
    E.cancelBtn.disabled = false;
    E.againBtn.hidden = !TERMINAL[state];
    E.againBtn.textContent = state === 'done' ? 'Konversi File Lainnya' : 'Kembali ke Beranda';

    renderDownloads(job, state);
    if (state === 'done') { startTtl(job); } else { stopTtl(); E.ttlNote.hidden = true; }

    if (changed) {
      S.lastState = state;
      var msg = PG_TITLE[job.state] || '';
      if (state === 'failed' && job.error) { msg += ' ' + job.error; }
      E.pgLive.textContent = msg;
      if (TERMINAL[state]) { E.pgTitle.focus({ preventScroll: true }); }
    }
  }

  function renderPgFiles(job) {
    var files = job.files || [];
    if (pgJobId !== job.id) { pgJobId = job.id; pgRows = {}; clear(E.pgFiles); }
    files.forEach(function (f) {
      var row = pgRows[f.id];
      if (!row) {
        var li = h('li', 'pg-file');
        var ico = h('span', 'pgf-ico');
        var body = h('div');
        var name = h('div', 'pgf-name');
        var sub = h('div', 'pgf-sub');
        body.appendChild(name); body.appendChild(sub);
        var p = h('span', 'pgf-pct');
        li.appendChild(ico); li.appendChild(body); li.appendChild(p);
        E.pgFiles.appendChild(li);
        row = pgRows[f.id] = { li: li, ico: ico, name: name, sub: sub, pct: p };
      }
      var st = f.state || 'queued';
      row.li.setAttribute('data-state', st);
      row.name.textContent = f.name;
      clear(row.ico);
      if (st === 'done') { row.ico.appendChild(icon('check')); }
      else if (st === 'failed') { row.ico.appendChild(icon('x')); }

      var subText = '', isErr = false;
      if (st === 'running') { subText = stepText(f.step) || 'Memproses…'; }
      else if (st === 'queued') { subText = 'Menunggu antrean'; }
      else if (st === 'done') { subText = (f.output_name || 'Selesai') + (f.output_size ? ' • ' + formatBytes(f.output_size) : ''); }
      else if (st === 'failed') { subText = f.error || 'Gagal diproses.'; isErr = true; }
      else if (st === 'canceled') { subText = 'Dibatalkan'; }
      row.sub.textContent = subText;
      row.sub.classList.toggle('is-error', isErr);
      row.pct.textContent = st === 'running' ? Math.round(clamp(f.progress, 0, 100)) + '%' : '';
    });
    if (job.state === 'failed' && job.error && !files.some(function (f) { return f.state === 'failed'; })) {
      E.pgSub.textContent = job.error;
      E.pgSub.classList.remove('mono');
    }
  }

  function renderDownloads(job, state) {
    if (state !== 'done') {
      E.dlAll.hidden = true; E.dlList.hidden = true; dlSignature = '';
      return;
    }
    var outs = (job.files || []).filter(function (f) { return f.state === 'done' && f.output_name; });
    var sig = job.id + '|' + outs.map(function (f) { return f.id; }).join(',');
    if (sig === dlSignature) { return; }
    dlSignature = sig;
    clear(E.dlAll); clear(E.dlList);
    if (!outs.length) { E.dlAll.hidden = true; E.dlList.hidden = true; return; }

    var base = 'jobs/' + encodeURIComponent(job.id) + '/download';
    E.dlAll.href = api.url(base);
    E.dlAll.appendChild(icon('download'));
    if (outs.length === 1) {
      var ext = (extOf(outs[0].output_name) || job.target_format || '').toUpperCase();
      E.dlAll.appendChild(h('span', null, 'Unduh File Hasil' + (ext ? ' (' + ext + ')' : '')));
      E.dlList.hidden = true;
    } else {
      E.dlAll.appendChild(h('span', null, 'Unduh Semua dalam ZIP (' + outs.length + ' File)'));
      outs.forEach(function (f) {
        var li = h('li');
        var a = h('a');
        a.href = api.url(base + '?file=' + encodeURIComponent(f.id));
        a.appendChild(h('span', 'dl-name', f.output_name));
        a.appendChild(h('span', 'dl-size', f.output_size ? formatBytes(f.output_size) : ''));
        li.appendChild(a);
        E.dlList.appendChild(li);
      });
      E.dlList.hidden = false;
    }
    E.dlAll.hidden = false;
  }

  function startTtl(job) {
    stopTtl();
    function paint() {
      var m = minutesLeft(job.expires_at);
      var text;
      if (m === null) { text = 'Demi keamanan data, file ini akan otomatis dihapus dari server setelah masa simpan berakhir.'; }
      else if (m <= 0) { text = 'Demi keamanan data, file ini akan segera dihapus dari server. Unduh sekarang.'; }
      else { text = 'Demi keamanan data, file ini akan otomatis dihapus dari server dalam ' + m + ' menit.'; }
      E.ttlText.textContent = text;
    }
    paint();
    E.ttlNote.hidden = false;
    ttlTimer = setInterval(paint, 30000);
  }

  function stopTtl() { clearInterval(ttlTimer); ttlTimer = null; }

  function cancelJob() {
    if (!S.job) { return; }
    var id = S.job.id;
    E.cancelBtn.disabled = true;
    api.del('jobs/' + encodeURIComponent(id)).then(function () {
      toast('Job dibatalkan.');
      // Ambil ringkasan terbaru agar status per file ikut diperbarui.
      return api.get('jobs/' + encodeURIComponent(id)).then(function (job) {
        stopPolling();
        S.job = job;
        renderJob(job);
        if (!TERMINAL[job.state]) { startPolling(id); }
      });
    }).catch(function (err) {
      E.cancelBtn.disabled = false;
      if (err.status === 404) { jobExpired(); return; }
      toast(err.message, 'error');
    });
  }

  function openJob(id) {
    closeDrawer();
    api.get('jobs/' + encodeURIComponent(id)).then(function (job) {
      resetAll();
      S.job = job;
      S.jobId = job.id;
      pgJobId = null;
      showView('progress');
      renderJob(job);
      if (!TERMINAL[job.state]) { startPolling(job.id); }
    }, function (err) {
      if (JOB_HASH.test(location.hash) && S.view !== 'progress') { history.replaceState(null, '', location.pathname + location.search); }
      if (err.status === 404) { toast('Job sudah dihapus karena kedaluwarsa.', 'warn'); }
      else { toast(err.message, 'error'); }
    });
  }

  /* Pulihkan draft (file yang sudah terunggah) setelah refresh atau tab ditutup, agar tidak tersembunyi di server. */
  function restoreDraft() {
    var state = S;
    api.get('session/draft').then(function (res) {
      var d = res && res.draft;
      if (state !== S || !d || !d.files || !d.files.length || S.view !== 'home' || S.files.length) { return; }
      S.jobId = d.id;
      S.mode = 'convert';
      d.files.forEach(function (f) {
        S.files.push({
          key: 'f' + (++S.seq), file: null, id: f.id, name: f.name, size: f.size, format: f.format, category: f.category || '',
          status: 'done', progress: 1, thumb: null, node: null, retries: 0, abort: null, mime: ''
        });
      });
      showView('workspace');
      updateModeUi();
      renderFiles();
      renderTargetPlaceholder();
      uploadsSettled();
      toast('File dari sesi sebelumnya dipulihkan.', null, 4000);
    }, function () { /* abaikan: beranda tetap bisa dipakai */ });
  }

  /* Back/Forward browser: keluar dari progres kembali ke beranda; #job=<id> membuka job tersebut. */
  function onPopState() {
    var m = JOB_HASH.exec(location.hash);
    if (m) {
      if (S.view !== 'progress' || !S.job || S.job.id !== m[1]) { openJob(m[1]); }
    } else if (S.view === 'progress') {
      goHomeSilently();
    }
  }

  /* ------------------------------------------------------------------ status engine */
  function loadStatus() {
    api.get('status').then(function (res) {
      var engines = res.engines || [];
      var okCount = engines.filter(function (e) { return e.available; }).length;
      var allOk = engines.length > 0 && okCount === engines.length;
      var pill = E.enginePill;
      pill.className = 'status-pill ' + (allOk ? 'is-ready' : (okCount > 0 ? 'is-warn' : 'is-bad'));
      var text = allOk ? 'Engine Siap' : (okCount > 0 ? okCount + ' dari ' + engines.length + ' Engine' : 'Engine Belum Siap');
      E.enginePillText.textContent = text;
      pill.setAttribute('aria-label', 'Status engine: ' + text + '. Fokus untuk melihat rincian.');
      E.engineTipTitle.textContent = allOk
        ? 'Semua engine tersedia.'
        : (okCount > 0 ? 'Sebagian engine belum terpasang. Fitur yang butuh engine itu disembunyikan.' : 'Belum ada engine yang terpasang.');
      clear(E.engineTipList);
      engines.forEach(function (e) {
        var line = (e.converter || e.key) + ': ';
        if (e.available) { line += 'tersedia' + (e.version ? ' (' + e.version + ')' : ''); }
        else { line += 'tidak tersedia' + (e.reason ? ' (' + e.reason + ')' : ''); }
        E.engineTipList.appendChild(h('li', null, line));
      });
    }, function (err) {
      E.enginePill.className = 'status-pill is-bad';
      E.enginePillText.textContent = 'Status tidak tersedia';
      E.enginePill.setAttribute('aria-label', 'Status engine tidak tersedia');
      E.engineTipTitle.textContent = err.message;
      clear(E.engineTipList);
    });
  }

  /* ------------------------------------------------------------------ riwayat sesi */
  var drawerOpener = null;

  function openDrawer() {
    drawerOpener = document.activeElement;
    E.scrim.hidden = false;
    E.historyDrawer.hidden = false;
    E.historyDrawer.setAttribute('aria-hidden', 'false');
    [E.main, E.siteHeader, E.banner].forEach(function (n) { n.inert = true; });
    requestAnimationFrame(function () { E.historyDrawer.classList.add('is-open'); });
    E.drawerClose.focus();
    loadHistory();
  }

  function closeDrawer() {
    if (E.historyDrawer.hidden) { return; }
    E.historyDrawer.classList.remove('is-open');
    [E.main, E.siteHeader, E.banner].forEach(function (n) { n.inert = false; });
    E.historyDrawer.setAttribute('aria-hidden', 'true');
    E.scrim.hidden = true;
    setTimeout(function () { if (!E.historyDrawer.classList.contains('is-open')) { E.historyDrawer.hidden = true; } }, 240);
    if (drawerOpener && drawerOpener.focus) { drawerOpener.focus(); }
  }

  function loadHistory() {
    clear(E.drawerBody);
    E.drawerBody.appendChild(h('p', 'drawer-empty', 'Memuat…'));
    api.get('session/jobs').then(function (res) {
      clear(E.drawerBody);
      var jobs = res.jobs || [];
      if (!jobs.length) {
        E.drawerBody.appendChild(h('p', 'drawer-empty', 'Belum ada job pada sesi ini.'));
        return;
      }
      jobs.forEach(function (j) { E.drawerBody.appendChild(historyItem(j)); });
    }, function (err) {
      clear(E.drawerBody);
      E.drawerBody.appendChild(h('p', 'drawer-empty', err.message));
    });
  }

  function historyItem(j) {
    var box = h('article', 'h-item');
    var top = h('div', 'h-top');
    top.appendChild(h('span', 'h-id', shortId(j.id)));
    var badge = h('span', 'state-badge', STATE_LABEL[j.state] || j.state);
    badge.setAttribute('data-state', j.state);
    top.appendChild(badge);
    box.appendChild(top);

    box.appendChild(h('div', 'h-title', (ACTION_LABEL[j.action] || 'Konversi') + (j.target_format ? ' → ' + String(j.target_format).toUpperCase() : '')));

    var meta = (j.files_count || 0) + ' file';
    if (j.state === 'running' || j.state === 'queued') { meta += ' • ' + Math.round(clamp(j.progress, 0, 100)) + '%'; }
    var m = minutesLeft(j.expires_at);
    if (m !== null) { meta += ' • sisa ' + m + ' menit'; }
    box.appendChild(h('div', 'h-meta', meta));

    var actions = h('div', 'h-actions');
    if (j.state === 'done') {
      var dl = h('a', 'btn btn-primary');
      dl.href = api.url('jobs/' + encodeURIComponent(j.id) + '/download');
      dl.appendChild(icon('download'));
      dl.appendChild(h('span', null, 'Unduh'));
      actions.appendChild(dl);
    }
    if (j.state !== 'draft') {
      var view = h('button', 'btn btn-secondary', (j.state === 'running' || j.state === 'queued') ? 'Pantau' : 'Lihat');
      view.type = 'button';
      view.addEventListener('click', function () { openJob(j.id); });
      actions.appendChild(view);
    } else {
      box.appendChild(h('div', 'h-meta', 'Belum dikonversi.'));
    }
    if (actions.firstChild) { box.appendChild(actions); }
    return box;
  }

  /* ------------------------------------------------------------------ event & init */
  function hasFiles(ev) {
    var t = ev.dataTransfer && ev.dataTransfer.types;
    return !!t && Array.prototype.indexOf.call(t, 'Files') !== -1;
  }

  function wireDropTarget(node, getOpts) {
    var depth = 0;
    node.addEventListener('dragenter', function (ev) { if (hasFiles(ev)) { depth++; node.classList.add('is-over'); } });
    node.addEventListener('dragover', function (ev) { if (hasFiles(ev)) { ev.preventDefault(); ev.dataTransfer.dropEffect = 'copy'; } });
    node.addEventListener('dragleave', function (ev) { if (hasFiles(ev)) { depth = Math.max(0, depth - 1); if (!depth) { node.classList.remove('is-over'); } } });
    node.addEventListener('drop', function (ev) {
      if (!hasFiles(ev)) { return; }
      ev.preventDefault();
      depth = 0;
      node.classList.remove('is-over');
      addFiles(ev.dataTransfer.files, getOpts());
    });
  }

  function init() {
    bindElements();

    // Cegah browser membuka file yang dijatuhkan di luar area drop.
    ['dragover', 'drop'].forEach(function (t) {
      window.addEventListener(t, function (ev) { if (hasFiles(ev)) { ev.preventDefault(); } });
    });
    window.addEventListener('beforeunload', function (ev) {
      if (S.active > 0) { ev.preventDefault(); ev.returnValue = ''; }
    });

    E.bannerClose.addEventListener('click', clearBanner);

    if (E.themeToggle) {
      applyTheme(detectTheme(), false);
      E.themeToggle.addEventListener('click', function () {
        var next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        applyTheme(next, true);
      });
    }

    if (E.enginePill) {
      E.enginePill.addEventListener('click', function (ev) {
        ev.stopPropagation();
        var wrap = E.enginePill.parentNode;
        var opening = !wrap.classList.contains('is-open');
        closeAllTooltips();
        if (opening) { wrap.classList.add('is-open'); }
      });
    }

    // Dropzone (tombol native menangani Enter & Space secara bawaan)
    E.dropzone.addEventListener('click', function () { pendingMode = 'convert'; pendingPrefer = null; openPicker(''); });
    wireDropTarget(E.dropzone, function () { return { mode: 'convert' }; });
    wireDropTarget(E.wsCanvas, function () { return { mode: S.mode }; });

    E.fileInput.addEventListener('change', function () {
      var files = E.fileInput.files;
      addFiles(files, { mode: pendingMode, prefer: pendingPrefer });
      E.fileInput.value = '';
      pendingMode = 'convert'; pendingPrefer = null;
    });

    // Kartu alat
    E.toolGrid.addEventListener('click', function (ev) {
      var card = ev.target.closest('.tool-card');
      if (!card) { return; }
      if (card.hasAttribute('data-soon')) {
        E.toolNotice.textContent = 'Segera hadir: fitur audio & video direncanakan pada versi berikutnya.';
        E.toolNotice.hidden = false;
        return;
      }
      var mode = card.getAttribute('data-mode') || 'convert';
      var info = actionInfo(mode);
      if (info && info.available === false) {
        E.toolNotice.textContent = 'Segera hadir: ' + (info.reason || 'alat ini belum tersedia di server.');
        E.toolNotice.hidden = false;
        return;
      }
      E.toolNotice.hidden = true;
      pendingMode = mode;
      pendingPrefer = card.getAttribute('data-prefer');
      openPicker(card.getAttribute('data-accept') || '');
    });

    // Tab filter
    E.toolTabs.addEventListener('click', function (ev) {
      var t = ev.target.closest('.tab');
      if (t) { applyFilter(t.getAttribute('data-group')); }
    });
    E.toolTabs.addEventListener('keydown', function (ev) {
      if (ev.key !== 'ArrowRight' && ev.key !== 'ArrowLeft') { return; }
      var tabs = Array.prototype.slice.call(E.toolTabs.querySelectorAll('.tab'));
      var i = tabs.indexOf(document.activeElement);
      if (i === -1) { return; }
      i = (i + (ev.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
      tabs[i].focus();
      applyFilter(tabs[i].getAttribute('data-group'));
      ev.preventDefault();
    });

    // Menu atas
    E.topNav.addEventListener('click', function (ev) {
      var b = ev.target.closest('.topnav-btn');
      if (!b) { return; }
      var key = b.getAttribute('data-nav');
      if (S.view === 'home') { applyFilter(key); return; }
      confirmLeave(function () {
        resetAll();
        showView('home');
        applyFilter(key);
      });
    });
    E.brandLink.addEventListener('click', function (ev) {
      ev.preventDefault();
      if (S.view === 'home') { applyFilter('all'); return; }
      goHome('all');
    });
    E.wsBack.addEventListener('click', function () { goHome(currentFilterKey); });

    // Ruang kerja
    E.fab.addEventListener('click', function () { openPicker(); });
    E.modeSwitch.addEventListener('click', function (ev) {
      var b = ev.target.closest('.mode-btn');
      if (b) { setMode(b.getAttribute('data-mode')); }
    });
    E.startBtn.addEventListener('click', startJob);

    // Progres
    E.cancelBtn.addEventListener('click', cancelJob);
    E.againBtn.addEventListener('click', function () { goHomeSilently(); });

    // Laci
    E.historyBtn.addEventListener('click', openDrawer);
    E.drawerClose.addEventListener('click', closeDrawer);
    E.scrim.addEventListener('click', closeDrawer);
    document.addEventListener('click', closeAllTooltips);
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') {
        closeAllTooltips();
        if (!E.historyDrawer.hidden) { closeDrawer(); }
      }
    });

    initPdfPreview();
    updateModeUi();
    applyFilter('all');
    window.addEventListener('popstate', onPopState);
    var initialJob = JOB_HASH.exec(location.hash);
    if (initialJob) { openJob(initialJob[1]); } else { restoreDraft(); }
    loadStatus();
    setInterval(loadStatus, 60000);
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); }
  else { init(); }
})();
