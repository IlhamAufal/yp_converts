<?php
/**
 * yp_convert - halaman tunggal (SPA tanpa build step).
 * Dirender oleh Home::index. Tiga tampilan: Beranda, Ruang Kerja, Progres/Unduh.
 *
 * @var callable $icon  didefinisikan di bawah
 */
$iconSprite = base_url('assets/img/icons-format.svg');
$faviconVer = is_file(FCPATH . 'favicon.ico') ? ('?v=' . filemtime(FCPATH . 'favicon.ico')) : '';
$icon = static function (string $name, string $class = 'ic') use ($iconSprite): string {
    return '<svg class="' . esc($class, 'attr') . '" aria-hidden="true" focusable="false"><use href="'
        . esc($iconSprite, 'attr') . '#i-' . esc($name, 'attr') . '"></use></svg>';
};
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>YuSwitch! - Konversi File</title>
    <meta name="description" content="Konversi dokumen, gambar, dan arsip langsung di browser. Tanpa akun, file otomatis terhapus dari server.">
    <meta name="csrf-token" content="<?= csrf_hash() ?>">
    <meta name="csrf-header" content="<?= csrf_header() ?>">
    <meta name="theme-color" content="#E30613">
    <link rel="icon" href="<?= esc(base_url('favicon.ico') . $faviconVer, 'attr') ?>" type="image/x-icon">
    <link rel="stylesheet" href="<?= esc(base_url('assets/css/tokens.css'), 'attr') ?>">
    <link rel="stylesheet" href="<?= esc(base_url('assets/css/app.css'), 'attr') ?>">
    <script src="<?= esc(base_url('assets/js/api-client.js'), 'attr') ?>" defer></script>
    <script src="<?= esc(base_url('assets/js/workspace.js'), 'attr') ?>" defer></script>
</head>
<body data-icons="<?= esc($iconSprite, 'attr') ?>"
      data-pdfjs="<?= esc(base_url('assets/vendor/pdfjs/pdf.min.js'), 'attr') ?>"
      data-pdfjs-worker="<?= esc(base_url('assets/vendor/pdfjs/pdf.worker.min.js'), 'attr') ?>">
<a class="skip-link" href="#main">Lewati ke konten utama</a>

<header class="site-header" id="siteHeader">
    <div class="topbar">
        <a class="brand" href="#" id="brandLink" aria-label="YuSwitch, kembali ke beranda">
            <img src="<?= esc(base_url('assets/img/logo-yp.svg'), 'attr') ?>" width="36" height="36" alt="">
            <span class="brand-text">YuSwitch!</span>
        </a>

        <nav class="topnav" id="topNav" aria-label="Menu alat">
            <button type="button" class="topnav-btn" data-nav="all" aria-current="page">Semua Alat</button>
            <?php if ($tools['document']): ?>
            <button type="button" class="topnav-btn" data-nav="document">Konversi Dokumen</button>
            <?php endif ?>
            <?php if ($tools['image']): ?>
            <button type="button" class="topnav-btn" data-nav="image">Konversi Gambar</button>
            <?php endif ?>
            <?php if ($tools['merge_pdf']): ?>
            <button type="button" class="topnav-btn" data-nav="merge_pdf">Gabung PDF</button>
            <?php endif ?>
            <?php if ($tools['archive']): ?>
            <button type="button" class="topnav-btn" data-nav="archive">Buat Arsip ZIP</button>
            <?php endif ?>
        </nav>

        <div class="topbar-right">
            <div class="status-wrap">
                <button type="button" class="status-pill is-loading" id="enginePill" aria-describedby="engineTip" aria-label="Status engine: memeriksa">
                    <span class="status-dot" aria-hidden="true"></span>
                    <span id="enginePillText">Memeriksa…</span>
                </button>
                <div class="tooltip engine-tip" id="engineTip" role="tooltip">
                    <p class="tip-title" id="engineTipTitle">Memeriksa status engine…</p>
                    <ul id="engineTipList"></ul>
                </div>
            </div>
            <button type="button" class="icon-btn theme-toggle" id="themeToggle" aria-pressed="false" aria-label="Aktifkan mode gelap" title="Ganti tema terang/gelap">
                <?= $icon('moon', 'ic theme-ic-dark') ?>
                <?= $icon('sun', 'ic theme-ic-light') ?>
            </button>
            <button type="button" class="btn btn-ghost" id="historyBtn" aria-haspopup="dialog" aria-controls="historyDrawer">
                <?= $icon('history') ?><span>Riwayat</span>
            </button>
        </div>
    </div>
</header>

<div class="banner" id="banner" role="alert" aria-live="assertive" hidden>
    <?= $icon('alert', 'ic banner-ic') ?>
    <div class="banner-body">
        <p class="banner-title" id="bannerTitle"></p>
        <ul class="banner-list" id="bannerList"></ul>
    </div>
    <button type="button" class="icon-btn" id="bannerClose" aria-label="Tutup peringatan"><?= $icon('x') ?></button>
</div>

<main id="main">

    <!-- ============ TAMPILAN 1: BERANDA ============ -->
    <section class="view view-home" id="viewHome" data-view="home" aria-labelledby="homeTitle">
        <div class="hero">
            <div class="hero-copy">
                <h1 id="homeTitle" tabindex="-1">Konversi file cepat, langsung di browser.</h1>
                <p class="lead">Seret file ke panel unggah atau pilih alat di bawah sesuai kebutuhan.</p>
                <ul class="hero-specs" aria-label="Ketentuan pemrosesan">
                    <li>Maks. <?= esc((string) (int) round(config('ConverterApp')->maxFileBytes / 1048576)) ?> MB/file</li>
                    <li>Otomatis terhapus dalam <span id="homeTtl">1 jam</span></li>
                    <li>Tanpa akun</li>
                </ul>
            </div>

            <button type="button" class="dropzone" id="dropzone" aria-describedby="dropHint">
                <span class="dz-icon"><?= $icon('upload', 'ic ic-lg') ?></span>
                <span class="dz-cta">Pilih File dari Komputer</span>
                <span class="dz-or">atau seret dan lepaskan beberapa file sekaligus di sini</span>
                <span class="dz-hint" id="dropHint">Mendukung dokumen, gambar, PDF, dan arsip</span>
            </button>
            <input type="file" id="fileInput" multiple hidden>
        </div>

        <div class="tools-section">
            <div class="tools-head">
                <h2 class="tools-heading">Pilih Alat Spesifik</h2>
                <div class="tabs" role="tablist" aria-label="Filter kategori alat" id="toolTabs">
                    <button type="button" role="tab" class="tab" data-group="all" aria-selected="true">Semua</button>
                    <?php if ($tools['document']): ?>
                    <button type="button" role="tab" class="tab" data-group="document" aria-selected="false" tabindex="-1">Dokumen &amp; PDF</button>
                    <?php endif ?>
                    <?php if ($tools['image']): ?>
                    <button type="button" role="tab" class="tab" data-group="image" aria-selected="false" tabindex="-1">Gambar</button>
                    <?php endif ?>
                    <?php if ($tools['archive']): ?>
                    <button type="button" role="tab" class="tab" data-group="archive" aria-selected="false" tabindex="-1">Arsip</button>
                    <?php endif ?>
                </div>
            </div>

            <p class="tool-notice" id="toolNotice" role="status" aria-live="polite" hidden></p>

            <ul class="tool-grid" id="toolGrid">
                <?php if ($tools['office_pdf']): ?>
                <li class="tool-item-primary" data-group="document" data-tool="office_pdf">
                    <button type="button" class="tool-card is-primary cat-pdf" data-tool="office_pdf" data-mode="convert" data-prefer="pdf"
                            data-accept=".doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp,.rtf,.txt,.html">
                        <span class="tool-ico"><?= $icon('pdf', 'ic ic-xl') ?></span>
                        <span class="tool-body">
                            <span class="tool-name">Office ke PDF</span>
                            <span class="tool-desc">Ubah dokumen Word, Excel, dan PowerPoint menjadi PDF siap cetak.</span>
                            <span class="tool-formats">DOCX · XLSX · PPTX · ODT · RTF</span>
                        </span>
                    </button>
                </li>
                <?php endif ?>
                <?php if ($tools['image']): ?>
                <li class="tool-item-primary" data-group="image" data-tool="image">
                    <button type="button" class="tool-card is-primary cat-image" data-tool="image" data-mode="convert"
                            data-accept="image/*,.svg,.ico,.bmp,.tif,.tiff,.webp">
                        <span class="tool-ico"><?= $icon('image', 'ic ic-xl') ?></span>
                        <span class="tool-body">
                            <span class="tool-name">Konversi Gambar</span>
                            <span class="tool-desc">Ubah JPG, PNG, WEBP, SVG, dan ICO antar format dengan cepat.</span>
                            <span class="tool-formats">JPG · PNG · WEBP · SVG · ICO</span>
                        </span>
                    </button>
                </li>
                <?php endif ?>
                <?php if ($tools['pdf_image']): ?>
                <li class="tool-item-secondary" data-group="document" data-tool="pdf_image">
                    <button type="button" class="tool-card is-secondary cat-doc" data-tool="pdf_image" data-mode="convert" data-prefer="png"
                            data-accept=".pdf,application/pdf">
                        <span class="tool-ico"><?= $icon('pdf-img', 'ic ic-md') ?></span>
                        <span class="tool-body">
                            <span class="tool-name">PDF ke Gambar</span>
                            <span class="tool-desc">Ekstrak halaman PDF ke PNG/JPG.</span>
                        </span>
                    </button>
                </li>
                <?php endif ?>
                <?php if ($tools['pdf_docx']): ?>
                <li class="tool-item-secondary" data-group="document" data-tool="pdf_docx">
                    <button type="button" class="tool-card is-secondary cat-doc" data-tool="pdf_docx" data-mode="convert" data-prefer="docx"
                            data-accept=".pdf,application/pdf">
                        <span class="tool-ico"><?= $icon('doc', 'ic ic-md') ?></span>
                        <span class="tool-body">
                            <span class="tool-name">PDF ke DOCX</span>
                            <span class="tool-desc">Ubah PDF jadi dokumen Word — teks, tabel, dan gambar ikut terbawa.</span>
                        </span>
                    </button>
                </li>
                <?php endif ?>
                <?php if ($tools['merge_pdf']): ?>
                <li class="tool-item-secondary" data-group="document" data-tool="merge_pdf">
                    <button type="button" class="tool-card is-secondary cat-pdf" data-tool="merge_pdf" data-mode="merge_pdf"
                            data-accept=".pdf,application/pdf">
                        <span class="tool-ico"><?= $icon('merge', 'ic ic-md') ?></span>
                        <span class="tool-body">
                            <span class="tool-name">Gabung PDF</span>
                            <span class="tool-desc">Satukan beberapa PDF sesuai urutan.</span>
                        </span>
                        <span class="tool-flag" hidden>Segera hadir</span>
                    </button>
                </li>
                <?php endif ?>
                <?php if ($tools['markdown_pdf']): ?>
                <li class="tool-item-secondary" data-group="document" data-tool="markdown_pdf">
                    <button type="button" class="tool-card is-secondary cat-doc" data-tool="markdown_pdf" data-mode="convert" data-prefer="pdf"
                            data-accept=".md,.markdown,.txt,text/markdown,text/plain">
                        <span class="tool-ico"><?= $icon('doc', 'ic ic-md') ?></span>
                        <span class="tool-body">
                            <span class="tool-name">Markdown ke PDF</span>
                            <span class="tool-desc">Render dokumen MD rapi siap cetak.</span>
                        </span>
                    </button>
                </li>
                <?php endif ?>
                <?php if ($tools['archive']): ?>
                <li class="tool-item-secondary" data-group="archive" data-tool="archive">
                    <button type="button" class="tool-card is-secondary cat-archive" data-tool="archive" data-mode="archive">
                        <span class="tool-ico"><?= $icon('archive', 'ic ic-md') ?></span>
                        <span class="tool-body">
                            <span class="tool-name">Buat Arsip ZIP</span>
                            <span class="tool-desc">Satukan banyak file ke format ZIP.</span>
                        </span>
                        <span class="tool-flag" hidden>Segera hadir</span>
                    </button>
                </li>
                <?php endif ?>
                <?php if ($tools['media']): ?>
                <li class="tool-item-secondary" data-group="archive" data-tool="media">
                    <button type="button" class="tool-card is-secondary cat-archive is-soon" data-tool="media" data-soon="1" aria-disabled="true">
                        <span class="tool-ico"><?= $icon('media', 'ic ic-md') ?></span>
                        <span class="tool-body">
                            <span class="tool-name">Audio &amp; Video</span>
                            <span class="tool-desc">Ubah MP4, MP3, WAV (v1.1).</span>
                        </span>
                        <span class="tool-flag">Segera hadir</span>
                    </button>
                </li>
                <?php endif ?>
            </ul>
        </div>
    </section>

    <!-- ============ TAMPILAN 2: RUANG KERJA ============ -->
    <section class="view view-workspace" id="viewWorkspace" data-view="workspace" aria-labelledby="wsTitle" hidden>
        <div class="ws-bar">
            <button type="button" class="btn btn-ghost" id="wsBack"><?= $icon('arrow-left') ?><span>Kembali ke Beranda</span></button>
            <h1 class="ws-title" id="wsTitle" tabindex="-1">Ruang Kerja</h1>
            <span class="chip" id="wsCount" aria-live="polite">0 File Diunggah</span>
        </div>

        <div class="ws-split">
            <div class="ws-canvas" id="wsCanvas">
                <div class="up-strip" id="upStrip" hidden>
                    <div class="up-head">
                        <span class="up-text" id="upText" role="status" aria-live="polite"></span>
                        <span class="up-pct" id="upPct">0%</span>
                    </div>
                    <div class="progress up-bar" id="upBar" role="progressbar" aria-label="Progres unggah keseluruhan" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                        <div class="progress-fill" id="upFill"></div>
                    </div>
                </div>
                <p class="ws-note" id="wsNote" hidden></p>
                <ul class="file-grid" id="fileGrid" aria-label="Daftar file"></ul>
            </div>

            <aside class="ws-side" id="wsSide" aria-labelledby="sideTitle">
                <div class="side-scroll">
                    <h2 id="sideTitle">Pengaturan Konversi</h2>

                    <div class="mode-switch" id="modeSwitch" role="group" aria-label="Pilih alat">
                        <button type="button" class="mode-btn" data-mode="convert" aria-pressed="true">Konversi</button>
                        <button type="button" class="mode-btn" data-mode="merge_pdf" aria-pressed="false">Gabung PDF</button>
                        <button type="button" class="mode-btn" data-mode="archive" aria-pressed="false">Arsip ZIP</button>
                    </div>
                    <p class="mode-reason" id="modeReason" role="status" aria-live="polite" hidden></p>

                    <div id="targetPanel">
                        <p class="side-label" id="targetLabel">Pilih Format Tujuan:</p>
                        <div id="targetSelector" aria-labelledby="targetLabel" aria-busy="false"></div>
                    </div>
                    <p class="side-help" id="actionHelp" hidden></p>
                </div>

                <div class="side-actions">
                    <p class="side-error" id="sideError" role="alert" hidden></p>
                    <button type="button" class="btn btn-primary btn-xl btn-block" id="startBtn" disabled>
                        <span id="startBtnText">Konversi Sekarang</span>
                    </button>
                </div>
            </aside>
        </div>

        <button type="button" class="fab" id="fab" aria-label="Tambah file">
            <?= $icon('plus', 'ic ic-fab') ?>
            <span class="fab-badge" id="fabBadge" aria-hidden="true">0</span>
        </button>
    </section>

    <!-- ============ TAMPILAN 3: PROGRES / UNDUH ============ -->
    <section class="view view-progress" id="viewProgress" data-view="progress" aria-labelledby="pgTitle" hidden>
        <div class="pg-card" id="pgCard" data-state="queued">
            <div class="pg-icon" id="pgIcon" aria-hidden="true"></div>
            <h1 id="pgTitle" tabindex="-1">Menunggu antrean…</h1>
            <p class="pg-sub" id="pgSub"></p>

            <div class="progress-wrap" id="pgBarWrap">
                <div class="progress" id="pgBar" role="progressbar" aria-label="Progres keseluruhan" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                    <div class="progress-fill" id="pgFill"></div>
                </div>
                <span class="progress-num" id="pgNum">0%</span>
            </div>

            <p class="net-warn" id="pgNet" role="status" aria-live="polite" hidden></p>
            <p class="live-region" id="pgLive" role="status" aria-live="polite"></p>

            <ul class="pg-files" id="pgFiles" aria-label="Status per file"></ul>

            <div class="pg-actions" id="pgActions">
                <a class="btn btn-primary btn-xl" id="dlAll" href="#" hidden></a>
                <ul class="dl-list" id="dlList" hidden></ul>
                <p class="ttl-note" id="ttlNote" hidden><?= $icon('info') ?><span id="ttlText"></span></p>
                <button type="button" class="btn btn-secondary" id="cancelBtn" hidden>Batalkan</button>
                <button type="button" class="btn btn-secondary" id="againBtn" hidden>Konversi File Lainnya</button>
            </div>
        </div>
    </section>
</main>

<!-- Laci Riwayat Sesi -->
<div class="scrim" id="scrim" hidden></div>
<aside class="drawer" id="historyDrawer" role="dialog" aria-modal="true" aria-labelledby="drawerTitle" aria-hidden="true" hidden>
    <div class="drawer-head">
        <h2 id="drawerTitle">Riwayat Sesi</h2>
        <button type="button" class="icon-btn" id="drawerClose" aria-label="Tutup riwayat sesi"><?= $icon('x') ?></button>
    </div>
    <p class="drawer-sub">Job pada sesi browser ini. Dihapus otomatis saat kedaluwarsa.</p>
    <div class="drawer-body" id="drawerBody" aria-live="polite"></div>
</aside>

<!-- Dialog konfirmasi -->
<dialog class="confirm-modal" id="confirmModal" aria-labelledby="confirmTitle" aria-describedby="confirmMsg">
    <h2 class="confirm-title" id="confirmTitle">Konfirmasi</h2>
    <p class="confirm-msg" id="confirmMsg"></p>
    <div class="confirm-actions">
        <button type="button" class="btn btn-secondary" id="confirmNo">Batal</button>
        <button type="button" class="btn btn-primary" id="confirmYes">Lanjutkan</button>
    </div>
</dialog>

<!-- Pratinjau PDF -->
<dialog class="pdf-modal" id="pdfModal" aria-labelledby="pdfTitle">
    <div class="pdf-head">
        <h2 class="pdf-title" id="pdfTitle">Pratinjau PDF</h2>
        <button type="button" class="icon-btn" id="pdfClose" aria-label="Tutup pratinjau" data-tip="Tutup"><?= $icon('x') ?></button>
    </div>
    <div class="pdf-body" id="pdfBody">
        <p class="pdf-status" id="pdfStatus" role="status" aria-live="polite"></p>
        <canvas id="pdfCanvas" hidden></canvas>
    </div>
    <div class="pdf-foot">
        <button type="button" class="btn btn-secondary" id="pdfPrev"><?= $icon('arrow-left') ?><span>Sebelumnya</span></button>
        <span class="pdf-page" id="pdfPage" aria-live="polite">-</span>
        <button type="button" class="btn btn-secondary" id="pdfNext"><span>Berikutnya</span><?= $icon('arrow-right') ?></button>
    </div>
</dialog>

<div class="toasts" id="toasts" role="status" aria-live="polite" aria-atomic="false"></div>

<noscript><p class="noscript">YuSwitch memerlukan JavaScript untuk berjalan. Aktifkan JavaScript di browser Anda.</p></noscript>
</body>
</html>
