# YuSwitch!

Nama kode proyek dan database: `yp_convert`. Nama yang tampil di antarmuka: YuSwitch!.

Website konversi file untuk pemakaian internal, dibangun di atas CodeIgniter 4 (PHP 8.2+). Pengguna mengunggah satu
atau beberapa file, memilih format tujuan (atau aksi seperti gabung PDF), lalu mengunduh hasilnya. Semua proses
berjalan di server sendiri, sehingga dokumen internal tidak dikirim ke layanan konversi publik.

Konsep dan alur konversinya diambil dari proyek Filee (C#/Avalonia, lisensi MIT) dan ditulis ulang dalam PHP.

## Tujuan dan batasan

**Tujuan**

- Privasi dan kontrol penuh: pemrosesan di server internal, file dihapus otomatis setelah masa simpan (TTL, default 1 jam).
- Konversi multi-langkah: rute terbaik dicari otomatis di graf format, misalnya `MD → PDF → PNG`.
- Keamanan eksekusi: validasi magic bytes, proses engine terisolasi, kapabilitas engine dibatasi.
- Modular: logika konversi terpisah dari framework sehingga mudah diuji.

**Di luar cakupan v1**

- Bukan penyimpanan cloud permanen. File dihapus saat TTL habis.
- Tidak ada penyuntingan isi dokumen di browser.
- Tidak ada login atau SSO. Akses dipisahkan per sesi browser lewat `owner_token` anonim.
- Kandidat tahap berikutnya: OCR, terjemahan, upscale AI, CAD, model 3D, font, e-book di luar Pandoc, login per
  user, watch folder, unggah lewat URL.

## Cara kerja singkat

- **CodeIgniter 4 hybrid.** CI4 menangani HTTP, filter, migrasi, dan CLI `spark`. Logika konversi ada di
  `app/Domain` sebagai PHP murni dan tidak boleh bergantung pada kelas CI4.
- **Engine hanya lewat CLI.** Konversi dijalankan oleh binary eksternal lewat `proc_open` dengan array argumen
  (tanpa shell), timeout, dan jalur binary dari konfigurasi.
- **Konversi tidak berjalan di request web.** Request hanya menerima upload dan membuat job. Worker CLI
  (`php spark convert:worker`) yang mengeksekusi.
- **Rute multi-langkah.** `RoutePlanner` (Dijkstra, maksimal 3 langkah) mencari rute terpendek. Biaya standar
  sisi graf adalah 10, konversi lossy atau lambat 15 sampai 30. Bila biaya seri, urutan prioritas engine di
  `app/Config/Engines.php` menjadi penentu.
- **Penyimpanan di luar web root.** Upload, folder kerja, dan output ada di `writable/storage/`.
- **File dihapus otomatis** setelah TTL (default 1 jam, `ConverterApp::$ttlSeconds`) lewat `php spark convert:cleanup`.

### Alur penggunaan

1. Browser membuka halaman utama dan mendapat cookie `owner_token`.
2. Setiap file yang di-drop dikirim ke `POST /api/upload`, dideteksi tipe aslinya, dan masuk ke job berstatus `draft`.
3. `GET /api/targets?job_id=<id>` mengembalikan format tujuan yang valid untuk semua file dalam job. Format yang
   rutenya ada tetapi engine-nya belum terpasang dikembalikan dengan `available: false` dan alasannya.
4. `POST /api/jobs` mengunci rute per file dan mengubah job menjadi `queued`.
5. Worker mengambil job, menjalankan tiap langkah, lalu menulis hasil ke folder output.
6. UI melakukan polling `GET /api/jobs/<id>` (tiap 1 sampai 2 detik) sampai status `done`, `failed`, atau `canceled`.
7. Hasil diunduh lewat `GET /api/jobs/<id>/download`: satu file langsung, banyak file sebagai ZIP.

Status job: `draft`, `queued`, `running`, `done`, `failed`, `canceled`. Job yang `queued` atau `running` bisa
dibatalkan lewat `DELETE /api/jobs/<id>`.

## Status

| Fase | Isi | Status |
|---|---|---|
| 1 | Inti domain: `FormatRegistry`, `RoutePlanner`, `ProcessRunner`, `OutputPathResolver`, `ImageMagickConverter`, `LibreOfficeConverter`, perintah `convert:engines` dan `convert:run` | Sudah ada di kode |
| 2 | Skema MySQL (`jobs`, `job_files`, `job_steps`), `JobQueue`, `JobRunner`, `convert:worker`, `convert:cleanup` | Sudah ada di kode |
| 3 | REST API (`Upload`, `Targets`, `Jobs`, `Status`), `OwnerTokenFilter`, `ApiCsrfFilter`, `ApiThrottleFilter`, `SecurityHeadersFilter`, UI drag-and-drop (`home.php`, `workspace.js`, `api-client.js`) | Sudah ada di kode, termasuk `tests/Feature` |
| 4 | Gabung PDF, PDF ke gambar dan DOCX, arsip (ZIP/7Z), pratinjau PDF di browser | Sudah ada di kode |
| 5 | Audio/video (FFmpeg), hardening produksi, panduan deployment, `THIRD-PARTY-NOTICES.md` | Belum dimulai. Kartu Audio & Video di beranda berstatus "Segera hadir" |

Kriteria selesai tiap fase:

- **Fase 1:** konversi tunggal dan multi-langkah (`DOCX → PDF → PNG`) berjalan lewat CLI dan semua unit test lulus.
- **Fase 2:** beberapa worker berjalan bersamaan tanpa bentrok data, dan tidak ada file yatim saat job dibatalkan.
- **Fase 3:** seluruh alur pengguna berjalan di browser dan lulus uji dasar: upload ekstensi palsu, path traversal,
  akses lintas token.
- **Fase 4:** merge PDF, PDF ke gambar, dan arsip berjalan lewat browser.
- **Fase 5:** audio/video berjalan dengan hardening tiap engine, dan panduan deployment tersedia.

## Cakupan format (target v1)

| Kategori | Format | Engine |
|---|---|---|
| Gambar | JPG, PNG, WEBP, GIF, BMP, TIFF, ICO, SVG | ImageMagick. SVG ke raster dirasterisasi. Raster ke SVG hanya membungkus gambar sebagai data URI di dalam `<svg>` (bukan vektorisasi) |
| Dokumen Office | DOCX, DOC, XLSX, XLS, PPTX, PPT, ODT, ODS, ODP, RTF | LibreOffice headless |
| Teks dan markup | PDF, TXT, MD, HTML | Pandoc, Ghostscript, LibreOffice |
| Arsip | ZIP, 7Z, TAR, GZ | 7-Zip / `ZipArchive` |
| Audio dan video (v1.1) | MP4, WEBM, MP3, WAV, OGG | FFmpeg |

Aksi khusus (fase 4): gabung beberapa PDF dengan urutan yang bisa diatur, PDF ke gambar,
PDF ke DOCX atau TXT, dan kompres file ke arsip ZIP/7Z. PDF ke DOCX diproses `pdf2docx` (paket Python)
sehingga teks, tabel, gambar, dan tata letak halaman ikut terbawa dan hasilnya bisa diedit; tanpa Python,
jalur cadangan `docxwrite` Ghostscript menyalin teksnya saja, dan `txtwrite` tetap menyediakan PDF ke TXT.
Dari DOCX hasil ekstraksi, rute multi-langkah melanjutkan ke DOC/ODT/RTF lewat LibreOffice.
`docxwrite` baru ada di Ghostscript 9.54; `txtwrite` sudah ada sejak 9.50, sehingga PDF ke TXT tetap jalan
di versi lama.

Format yang tidak terdaftar di `app/Config/Formats.php` disembunyikan dari UI. Format yang rutenya ada tetapi
engine-nya belum terpasang tetap tampil dalam keadaan nonaktif beserta alasannya.

## Kebutuhan sistem

- PHP 8.2 atau lebih baru, dengan ekstensi `intl`, `mbstring`, `fileinfo`, `pdo_mysql`.
- MySQL 8.0.16 atau lebih baru (InnoDB, utf8mb4). Antrean memakai `FOR UPDATE SKIP LOCKED`.
- Composer.
- Binary engine sesuai kebutuhan. Yang belum terpasang hanya menonaktifkan format terkait:
  ImageMagick 7, LibreOffice 7, Ghostscript 9.50, Pandoc 2, 7-Zip, FFmpeg 4.
- Opsional: Python 3.8+ dengan paket `pdf2docx` untuk PDF ke DOCX yang mempertahankan tabel dan gambar
  (`pip install pdf2docx`). Tanpa Python, target DOCX tetap ada lewat jalur teks Ghostscript.

Jalur binary, versi minimum, dan timeout per engine diatur di `app/Config/Engines.php`. Nilainya bisa ditimpa dari
`.env`, misalnya `engines.magick.path = /opt/im/bin/magick`.

## Instalasi

```bash
composer install
cp env .env        # lalu sesuaikan, lihat bagian Konfigurasi
php spark migrate
php spark convert:engines
```

Arahkan web server ke folder `public/`, bukan ke root proyek. Pengguna web server dan worker harus bisa menulis ke
`writable/`.

## Konfigurasi

Atur di `.env`:

```ini
CI_ENVIRONMENT = development
app.baseURL = 'http://localhost/yp_convert'

database.default.hostname = localhost
database.default.database = yp_convert
database.default.username = <user>
database.default.password = <password>
database.default.DBDriver = MySQLi
database.default.port = 3306

# Opsional: jalur binary engine
# engines.soffice.path = /usr/bin/soffice
```

Berkas konfigurasi aplikasi di `app/Config/`:

| Berkas | Isi |
|---|---|
| `ConverterApp.php` | Ukuran maksimal per file (default 10 MB) dan per job, jumlah file maksimal per job, TTL, batas throttle, jalur dasar penyimpanan. Label `Maks. N MB/file` di beranda dibaca dari sini. |
| `Engines.php` | Jalur binary, versi minimum, timeout, dan urutan prioritas engine. |
| `Formats.php` | Format yang boleh tampil di UI. |
| `Tools.php` | Daftar kartu alat di beranda (nama, deskripsi, ikon, mode, format yang disarankan). Menambah alat hanya perlu satu entri di sini, plus kunci ketersediaannya di `Home::availableTools()`. |

`.env` berisi kredensial dan tidak boleh dikomit.

## Menjalankan di server

Jalankan satu atau lebih worker sebagai proses terus-menerus (systemd, supervisor, atau container), dan jadwalkan
pembersihan lewat cron:

```bash
php spark convert:worker
*/10 * * * * php /path/ke/yp_convert/spark convert:cleanup
```

Beberapa worker aman dijalankan bersamaan. Antrean diklaim secara atomik dan paralelisme per engine dihormati
(misalnya LibreOffice hanya satu proses pada satu waktu). Worker menonaktifkan pencatatan query CI4 dan keluar
bersih bila memorinya melewati `--max-memory`, sehingga supervisor perlu memulai ulang prosesnya.

## Perintah CLI

| Perintah | Fungsi |
|---|---|
| `php spark convert:engines [--json]` | Menampilkan status tiap engine: tersedia atau tidak, versi, alasan. |
| `php spark convert:run <file> --to <format> [--out <dir>] [--route-only]` | Mengonversi satu file lewat CLI. `--route-only` hanya menampilkan rute. |
| `php spark convert:worker [--once] [--max-jobs N] [--sleep S] [--stale S] [--max-memory MB]` | Menjalankan worker antrean. Boleh dijalankan paralel. |
| `php spark convert:cleanup [--dry-run]` | Menghapus job kedaluwarsa (termasuk draft yang ditinggalkan) dan folder yatim. Jalankan lewat cron tiap 10 sampai 15 menit. |

## Antarmuka pengguna

Desain mengikuti identitas visual yupi.co.id (merah Yupi `#E30613`, aksen kuning `#FFD100`, sudut membulat) dengan
alur kerja ala iLovePDF. Detailnya ada di `docs/panduan_desain_ui_ux_yp_convert.md`.

1. **Beranda:** dropzone besar dan grid kartu alat (dari `app/Config/Tools.php`), dengan filter kategori.
2. **Ruang kerja:** kartu file di kiri (nama dan ukuran, tombol hapus, tombol Preview File untuk PDF), sidebar opsi di
   kanan (format tujuan, tombol **Konversi Sekarang**). Bar progres unggah menunjukkan kemajuan keseluruhan, dan
   memberi peringatan bila tidak ada kemajuan selama 15 detik. Pratinjau PDF memakai pdf.js
   (`public/assets/vendor/pdfjs/`, dimuat saat pertama dipakai). Format tujuan yang cocok dengan alat yang dipilih
   diurutkan paling atas dan diberi label "Disarankan".
3. **Progres dan unduhan:** progress bar, status per file dan langkah rute aktif, tombol batal, lalu tombol unduh
   dan pengingat masa simpan file. Tampilan ini punya URL `#job=<id>`: refresh tetap di job yang sama dan tombol
   Back browser kembali ke beranda. Ruang kerja sengaja tanpa URL.
Aset frontend ada di `public/assets/` tanpa build step. Setiap request `POST` dan `DELETE` membawa token CSRF
lewat header, dan upload dibatasi maksimal 2 unggahan paralel dari browser.

## Pengujian

```bash
composer test
# atau
vendor/bin/phpunit
```

- `tests/Domain` menguji inti konversi tanpa memuat CI4: `FormatRegistry`, `RoutePlanner`, `OutputPathResolver`,
  `FileSniffer`, `ProcessRunner`, `StorageManager`, `Schema`, `JobQueue`, `JobRunner`, dan converter.
- Tes converter dilewati bila binary-nya tidak terpasang. Tes antrean membutuhkan koneksi MySQL.
- `tests/Feature` menguji alur API penuh lewat server HTTP sungguhan (`JobFlowTest`, `LimitsTest`, `ThrottleTest`,
  `UploadSecurityTest`): file berbahaya berekstensi palsu, nama file berbahaya, batas ukuran dan jumlah, throttle,
  dan akses lintas `owner_token`.

## Struktur proyek

```text
app/
  Commands/        Perintah spark convert:*
  Config/          ConverterApp, Engines, Formats, Tools, Routes, Filters, Services
  Controllers/     Home (halaman utama); Api/ (Upload, Targets, Jobs, Status)
  Database/        Migrasi tabel jobs, job_files, job_steps
  Domain/          PHP murni, tanpa dependensi CI4
    Core/            FormatRegistry, RoutePlanner, JobQueue, JobRunner, Converter, OutputPathResolver
    Engines/         ImageMagick, GD, LibreOffice, Ghostscript, Pandoc, pdf2docx, PdfMergeTool, ArchiveTool
    Infrastructure/  ProcessRunner, EngineEnvironment, StorageManager, FileSniffer, Schema, MysqlConnection
  Filters/         OwnerTokenFilter, ApiCsrfFilter, ApiThrottleFilter, SecurityHeadersFilter
  Libraries/       OwnerContext, ApiResponse, ApiException, JobPresenter, PublicText
  Views/           home
public/            Satu-satunya folder yang diekspos web server
  assets/          css (tokens, app), js (api-client, workspace), img (logo, sprite ikon), vendor/pdfjs
writable/          Di luar web root: storage/upload, storage/work, storage/out
tests/             Domain (unit) dan Feature (API lewat server HTTP)
docs/              PRD, arsitektur, panduan UI/UX, audit arsitektur view
```

## Data dan konkurensi

Antrean memakai tiga tabel MySQL: `jobs`, `job_files`, `job_steps`. Skema didefinisikan sekali di
`Domain/Infrastructure/Schema.php` dan diterapkan lewat migrasi CI4. Domain mengakses database lewat PDO, bukan
kelas CI4. Waktu disimpan sebagai epoch detik UTC dan ID berupa ULID.

- Setiap operasi tulis antrean berjalan dalam transaksi dan diulang otomatis (maksimal 3 kali) saat terkena
  deadlock atau lock wait timeout.
- Klaim job memakai `SELECT ... FOR UPDATE SKIP LOCKED`, sehingga beberapa worker tidak mengambil job yang sama.
- Batas paralelisme per engine dijaga dengan advisory lock `GET_LOCK` per converter.
- Saat dibatalkan atau melewati timeout, seluruh process group engine dihentikan agar tidak ada proses `soffice.bin`
  atau `ffmpeg` yang tertinggal.

## Keamanan

- Tipe file dideteksi dari magic bytes (`FileSniffer`), bukan dari ekstensi atau `Content-Type`. File skrip dan
  executable ditolak saat upload walau ekstensinya diganti.
- Nama file pengguna tidak dipakai di disk. Jalur dibangun dari ULID dan divalidasi dengan `realpath()`.
- File sumber di `upload/` tidak pernah diubah oleh converter.
- Argumen nama file ke engine selalu diawali `./` atau dipisah dengan `--`.
- Hardening per engine: `policy.xml` ImageMagick yang menonaktifkan coder berbahaya (MSL, MVG, URL, HTTP, FTP),
  `-dSAFER -dBATCH -dNOPAUSE` di Ghostscript, profil LibreOffice terpisah per job dengan makro dinonaktifkan.
- Pada produksi, jalankan worker dengan user OS terbatas atau di container tanpa akses jaringan keluar.
- Akses dipisahkan per `owner_token` acak di cookie (`HttpOnly`, `SameSite=Lax`, `Secure` saat HTTPS).
  Pengguna hanya bisa melihat dan mengunduh job miliknya.
- CSRF pada semua endpoint `POST` dan `DELETE` (`ApiCsrfFilter`), rate limiting (`ApiThrottleFilter`), header
  `X-Content-Type-Options: nosniff` dan `X-Frame-Options: DENY`, serta `Content-Disposition: attachment` pada unduhan.

## Dokumentasi

- `PLAN.md`: ringkasan rencana, konsep Filee yang dipindahkan, yang tidak dibawa, dan keputusan desain.
- `docs/product_requirements_document_prd.md`: kebutuhan fungsional (FR-01 sampai FR-11) dan non-fungsional,
  cakupan format, alur pengguna, fase rilis.
- `docs/arsitektur_sistem_yp_convert.md`: struktur kode, model data, alur konversi, kontrak `Converter`, keamanan.
- `docs/panduan_desain_ui_ux_yp_convert.md`: desain UI/UX, token warna, komponen, responsivitas.
- `docs/rencana_audit_arsitektur_view.md`: audit arsitektur view dan rencana perbaikan ringan.

## Lisensi dan atribusi

Proyek internal (`proprietary`). Bila kode Filee disalin dan bukan hanya konsepnya, sertakan teks lisensi MIT dan
hak cipta aslinya ("Myeonggu Kim (KnifeLemon) and Filee contributors"). Nama dan logo Filee tidak dipakai. Binary
pihak ketiga yang dipasang di server punya lisensi sendiri (misalnya Ghostscript AGPL, LibreOffice MPL, FFmpeg
LGPL/GPL tergantung build). Catatannya dikumpulkan di `THIRD-PARTY-NOTICES.md` bila proyek dibagikan keluar
(dijadwalkan di fase 4).
