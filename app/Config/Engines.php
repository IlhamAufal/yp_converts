<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Konfigurasi binary engine eksternal (dibaca EngineEnvironment).
 * Urutan pencarian: folder `engines/` di dalam project (portabel, ikut bila project dipindah),
 * lalu lokasi instalasi sistem. Override dari .env, mis. `engines.magick.path = /opt/im/bin/magick`.
 */
class Engines extends BaseConfig
{
    /** @var array<string, array{path: string, versionArgs: list<string>, minVersion: ?string, timeout: int}> */
    public array $engines = [];

    /** @var list<string> Id converter; indeks kecil = prioritas tinggi. */
    public array $priority = ['imagemagick', 'gd', 'libreoffice', 'pdf2docx', 'ghostscript', 'pandoc', 'sevenzip', 'ffmpeg'];

    public function __construct()
    {
        $win   = PHP_OS_FAMILY === 'Windows';
        $local = ROOTPATH . 'engines' . DIRECTORY_SEPARATOR; // salinan portabel di dalam project
        $exe   = $win ? '.exe' : '';

        $this->engines = [
            'magick' => [
                'path' => $this->firstPath(
                    [$local . 'imagemagick' . DIRECTORY_SEPARATOR . 'magick' . $exe, ...($win ? ['C:\Program Files\ImageMagick-7*\magick.exe'] : [])],
                    $win ? 'C:\Program Files\ImageMagick-7\magick.exe' : '/usr/bin/magick',
                ),
                'versionArgs' => ['-version'],
                'minVersion'  => '7.0',
                'timeout'     => 120,
            ],
            'soffice' => [
                // Windows: soffice.exe. Cek versi dilewati (versionArgs null) karena soffice.exe --version
                // memunculkan dialog yang menggantung, dan soffice.com membuka jendela konsol "Press Enter".
                'path' => $this->firstPath(
                    [$local . 'libreoffice' . DIRECTORY_SEPARATOR . 'program' . DIRECTORY_SEPARATOR . 'soffice' . $exe],
                    $win ? 'C:\Program Files\LibreOffice\program\soffice.exe' : '/usr/bin/soffice',
                ),
                'versionArgs' => $win ? null : ['--version'],
                'minVersion'  => $win ? null : '7.0',
                'timeout'     => 180,
            ],
            'gs' => [
                'path' => $this->firstPath(
                    [$local . 'ghostscript' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . ($win ? 'gswin64c.exe' : 'gs'), ...($win ? ['C:\Program Files\gs\gs*\bin\gswin64c.exe'] : [])],
                    $win ? 'C:\Program Files\gs\bin\gswin64c.exe' : '/usr/bin/gs',
                ),
                'versionArgs' => ['--version'],
                'minVersion'  => '9.50',
                'timeout'     => 120,
            ],
            'pandoc' => [
                // winget memasang Pandoc per user di %LOCALAPPDATA%\Pandoc; installer lama di Program Files.
                'path' => $this->firstPath(
                    [$local . 'pandoc' . DIRECTORY_SEPARATOR . 'pandoc' . $exe, ...($win ? [(getenv('LOCALAPPDATA') ?: 'C:\Users\Default\AppData\Local') . '\Pandoc\pandoc.exe'] : [])],
                    $win ? 'C:\Program Files\Pandoc\pandoc.exe' : '/usr/bin/pandoc',
                ),
                'versionArgs' => ['--version'],
                'minVersion'  => '2.15', // --sandbox
                'timeout'     => 120,
            ],
            '7z' => [
                'path' => $this->firstPath(
                    [$local . '7zip' . DIRECTORY_SEPARATOR . '7z' . $exe],
                    $win ? 'C:\Program Files\7-Zip\7z.exe' : '/usr/bin/7z',
                ),
                'versionArgs' => [],
                'minVersion'  => null,
                'timeout'     => 120,
            ],
            'ffmpeg' => [
                'path' => $this->firstPath(
                    [$local . 'ffmpeg' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'ffmpeg' . $exe],
                    $win ? 'C:\ffmpeg\bin\ffmpeg.exe' : '/usr/bin/ffmpeg',
                ),
                'versionArgs' => ['-version'],
                'minVersion'  => '4.0',
                'timeout'     => 600,
            ],
            // Interpreter Python untuk pdf2docx (PDF -> DOCX lengkap: tabel, gambar, teks).
            // Ketersediaan converter juga mengecek paket `pdf2docx` bisa di-import.
            'pdf2docx' => [
                'path' => $this->firstPath(
                    array_filter([
                        getenv('PDF2DOCX_PYTHON') ?: null,
                        $local . 'python' . DIRECTORY_SEPARATOR . ($win ? 'Scripts\python.exe' : 'bin/python'),
                        $local . 'python' . DIRECTORY_SEPARATOR . 'python' . $exe,
                        $win ? (getenv('LOCALAPPDATA') ?: 'C:\Users\Default\AppData\Local') . '\Programs\Python\Python*\python.exe' : null,
                        $win ? 'C:\Python*\python.exe' : null,
                        $win ? 'C:\Program Files\Python*\python.exe' : null,
                        $win ? (getenv('USERPROFILE') ?: 'C:\Users\Default') . '\anaconda3\python.exe' : null,
                        $win ? (getenv('USERPROFILE') ?: 'C:\Users\Default') . '\miniconda3\python.exe' : null,
                        $win ? 'C:\ProgramData\Anaconda3\python.exe' : null,
                        $win ? 'C:\ProgramData\miniconda3\python.exe' : null,
                        $win ? 'C:\Windows\py.exe' : null,
                    ]),
                    $win ? 'C:\Python3\python.exe' : '/usr/bin/python3',
                ),
                'versionArgs' => ['--version'],
                'minVersion'  => '3.8',
                'timeout'     => 600,
            ],
        ];

        parent::__construct();

        // Pintasan .env: `engines.magick.path = ...` (BaseConfig sendiri hanya mengenali `engines.engines.magick.path`).
        foreach ($this->engines as $key => $cfg) {
            foreach (['path' => 'string', 'minVersion' => 'string', 'timeout' => 'int'] as $field => $type) {
                $name  = "engines.{$key}.{$field}";
                $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
                if (! is_string($value) || $value === '') {
                    continue;
                }
                $value = trim($value, '\'"');
                $this->engines[$key][$field] = $type === 'int' ? (int) $value : $value;
            }
        }

        $this->usePortableSupportFiles($local);
    }

    /**
     * Salinan portabel ImageMagick dan Ghostscript tetap membaca path dari registry Windows
     * (lokasi instalasi asli) bila tidak diarahkan. Variabel lingkungan ini mengalahkan registry
     * dan diwarisi proses engine. Nilai yang sudah diset pengguna tidak ditimpa.
     */
    private function usePortableSupportFiles(string $local): void
    {
        $set = static function (string $name, string $value): void {
            if (getenv($name) === false) {
                putenv("{$name}={$value}");
            }
        };

        $im = $local . 'imagemagick';
        if (str_starts_with($this->engines['magick']['path'], $local)) {
            $set('MAGICK_HOME', $im);
            $set('MAGICK_CONFIGURE_PATH', $im);
            $set('MAGICK_CODER_MODULE_PATH', $im . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'coders');
            $set('MAGICK_CODER_FILTER_PATH', $im . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'filters');
        }

        $gs = $local . 'ghostscript';
        if (str_starts_with($this->engines['gs']['path'], $local)) {
            $set('GS_LIB', $gs . DIRECTORY_SEPARATOR . 'lib' . PATH_SEPARATOR . $gs . DIRECTORY_SEPARATOR . 'fonts');
        }
    }

    /** Hasil glob pertama (terbaru menurut urutan nama), atau $fallback bila tidak ada. */
    /**
     * Path pertama yang ada dari daftar kandidat. Kandidat berpola wildcard dicari dengan glob
     * (versi terbaru menang); kandidat biasa dicek langsung, sehingga path project yang memuat
     * karakter seperti "[" tidak salah dibaca sebagai pola.
     *
     * @param list<string> $candidates
     */
    private function firstPath(array $candidates, string $fallback): string
    {
        foreach ($candidates as $candidate) {
            if (strpbrk($candidate, '*?') === false) {
                if (is_file($candidate)) {
                    return $candidate;
                }

                continue;
            }
            $found = glob($candidate) ?: [];
            rsort($found);
            if ($found !== []) {
                return $found[0];
            }
        }

        return $fallback;
    }
}
