<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Konfigurasi binary engine eksternal (dibaca EngineEnvironment).
 * Override dari .env, mis. `engines.magick.path = /opt/im/bin/magick`.
 */
class Engines extends BaseConfig
{
    /** @var array<string, array{path: string, versionArgs: list<string>, minVersion: ?string, timeout: int}> */
    public array $engines = [];

    /** @var list<string> Id converter; indeks kecil = prioritas tinggi. */
    public array $priority = ['imagemagick', 'libreoffice', 'ghostscript', 'pandoc', 'sevenzip', 'ffmpeg'];

    public function __construct()
    {
        $win = PHP_OS_FAMILY === 'Windows';

        $this->engines = [
            'magick' => [
                'path'        => $win ? $this->firstGlob('C:\Program Files\ImageMagick-7*\magick.exe', 'C:\Program Files\ImageMagick-7\magick.exe') : '/usr/bin/magick',
                'versionArgs' => ['-version'],
                'minVersion'  => '7.0',
                'timeout'     => 120,
            ],
            'soffice' => [
                'path'        => $win ? 'C:\Program Files\LibreOffice\program\soffice.exe' : '/usr/bin/soffice',
                'versionArgs' => ['--version'],
                'minVersion'  => '7.0',
                'timeout'     => 180,
            ],
            'gs' => [
                'path'        => $win ? $this->firstGlob('C:\Program Files\gs\gs*\bin\gswin64c.exe', 'C:\Program Files\gs\bin\gswin64c.exe') : '/usr/bin/gs',
                'versionArgs' => ['--version'],
                'minVersion'  => '9.50',
                'timeout'     => 120,
            ],
            'pandoc' => [
                'path'        => $win ? 'C:\Program Files\Pandoc\pandoc.exe' : '/usr/bin/pandoc',
                'versionArgs' => ['--version'],
                'minVersion'  => '2.0',
                'timeout'     => 120,
            ],
            '7z' => [
                'path'        => $win ? 'C:\Program Files\7-Zip\7z.exe' : '/usr/bin/7z',
                'versionArgs' => [],
                'minVersion'  => null,
                'timeout'     => 120,
            ],
            'ffmpeg' => [
                'path'        => $win ? 'C:\ffmpeg\bin\ffmpeg.exe' : '/usr/bin/ffmpeg',
                'versionArgs' => ['-version'],
                'minVersion'  => '4.0',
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
    }

    /** Hasil glob pertama (terbaru menurut urutan nama), atau $fallback bila tidak ada. */
    private function firstGlob(string $pattern, string $fallback): string
    {
        $found = glob($pattern) ?: [];
        rsort($found);

        return $found[0] ?? $fallback;
    }
}
