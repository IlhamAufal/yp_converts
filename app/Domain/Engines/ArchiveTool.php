<?php

declare(strict_types=1);

namespace App\Domain\Engines;

use App\Domain\Core\ConversionCanceled;
use App\Domain\Core\EngineStatus;
use App\Domain\Core\OutputPathResolver;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessRunner;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Membuat arsip dari banyak file. `zip` lewat ext-zip (PHP murni, tanpa engine eksternal);
 * `7z` lewat binary 7z (engine key "7z").
 */
class ArchiveTool
{
    public const FORMATS = ['zip', '7z'];

    private const ENGINE_KEY = '7z';

    private readonly OutputPathResolver $names;

    public function __construct(
        private readonly EngineEnvironment $env,
        private readonly ProcessRunner $runner,
    ) {
        $this->names = new OutputPathResolver();
    }

    public function status(string $format = 'zip'): EngineStatus
    {
        return match (strtolower($format)) {
            'zip'   => extension_loaded('zip') ? EngineStatus::available() : EngineStatus::unavailable('Ekstensi PHP zip tidak terpasang.'),
            '7z'    => $this->env->status(self::ENGINE_KEY),
            default => EngineStatus::unavailable('Format arsip tidak didukung.'),
        };
    }

    /**
     * Nama entri arsip yang aman dan unik (tak peka huruf besar-kecil): hanya nama file (tanpa folder),
     * tanpa "..", tidak diawali "/", "-" atau "@", duplikat diberi akhiran " (2)", " (3)", dst.
     *
     * @param list<array{path: string, name: string}> $inputs
     *
     * @return list<array{path: string, entry: string}>
     */
    public function entryNames(array $inputs): array
    {
        $used = [];
        $out  = [];
        foreach ($inputs as $in) {
            $name = $this->names->safeDisplayName((string) ($in['name'] ?? ''));
            $name = ltrim($name, '@/\\');
            $name = $name === '' ? 'file' : $name;

            $dot  = strrpos($name, '.');
            $stem = $dot === false || $dot === 0 ? $name : substr($name, 0, $dot);
            $ext  = $dot === false || $dot === 0 ? '' : substr($name, $dot);

            $n = 1;
            do {
                $suffix    = $n === 1 ? '' : " ({$n})";
                $room      = max(1, 255 - strlen($suffix) - strlen($ext));
                $candidate = mb_strcut($stem, 0, $room, 'UTF-8') . $suffix . $ext;
                $n++;
            } while (isset($used[mb_strtolower($candidate)]));
            $used[mb_strtolower($candidate)] = true;

            $out[] = ['path' => (string) $in['path'], 'entry' => $candidate];
        }

        return $out;
    }

    /**
     * Susun command 7z (array, tanpa shell). Dijalankan dengan cwd = folder staging yang berisi
     * file-file bernama $entryNames, sehingga nama di arsip = nama entri aman.
     *
     * @param list<string> $entryNames
     *
     * @return list<string>
     */
    public function buildCommand(string $outputPath, array $entryNames): array
    {
        if ($entryNames === []) {
            throw new InvalidArgumentException('Tidak ada file untuk diarsipkan.');
        }

        return [
            $this->env->path(self::ENGINE_KEY),
            'a',
            '-t7z',
            '-y',
            '-bso0',
            '-bsp0',
            '-mx=5',
            ProcessRunner::safeArg($outputPath),
            '--',
            ...array_values($entryNames),
        ];
    }

    /**
     * @param list<array{path: string, name: string}> $inputs   path = file sumber nyata; name = nama tampilan asli.
     * @param string                                  $format   "zip" | "7z"
     * @param (\Closure(): bool)|null                 $isCanceled
     * @param callable(int): void                     $onProgress
     * @param string|null                             $workDir  Folder kerja untuk staging 7z (default: temp sistem).
     *
     * @throws ConversionCanceled bila dibatalkan lewat $isCanceled
     */
    public function create(array $inputs, string $outputPath, string $format, ?\Closure $isCanceled, callable $onProgress, ?string $workDir = null): void
    {
        $format = strtolower($format);
        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException('Format arsip tidak didukung.');
        }
        if ($inputs === []) {
            throw new InvalidArgumentException('Tidak ada file untuk diarsipkan.');
        }

        $clean = [];
        foreach ($inputs as $in) {
            $real = is_array($in) && isset($in['path']) && is_string($in['path']) ? realpath($in['path']) : false;
            if ($real === false || ! is_file($real)) {
                throw new RuntimeException('File yang akan diarsipkan tidak ditemukan atau bukan file biasa.');
            }
            $clean[] = ['path' => $real, 'name' => (string) ($in['name'] ?? '')];
        }

        $outDir = realpath(dirname($outputPath));
        if ($outDir === false || ! is_dir($outDir)) {
            throw new RuntimeException('Folder output tidak ditemukan.');
        }
        $output = $outDir . DIRECTORY_SEPARATOR . basename($outputPath);
        if (file_exists($output)) {
            throw new RuntimeException('File arsip sudah ada.');
        }

        $entries = $this->entryNames($clean);

        $onProgress(0);
        if ($format === 'zip') {
            $this->createZip($entries, $output, $isCanceled, $onProgress);
        } else {
            $this->create7z($entries, $output, $isCanceled, $workDir);
        }
        $onProgress(100);
    }

    /** @param list<array{path: string, entry: string}> $entries */
    private function createZip(array $entries, string $output, ?\Closure $isCanceled, callable $onProgress): void
    {
        if (! extension_loaded('zip')) {
            throw new RuntimeException('Ekstensi PHP zip tidak terpasang.');
        }

        $za = new ZipArchive();
        if ($za->open($output, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Gagal membuat ZIP.');
        }

        $canceled = false;
        try {
            foreach ($entries as $e) {
                if ($isCanceled !== null && $isCanceled()) {
                    $canceled = true;
                    break;
                }
                if (! $za->addFile($e['path'], $e['entry'], 0, 0, ZipArchive::FL_ENC_UTF_8)) {
                    throw new RuntimeException('Gagal menambah file ke ZIP.');
                }
            }

            if ($canceled) {
                $za->unchangeAll();
                $za->close();
                throw new ConversionCanceled();
            }

            // Penulisan sebenarnya terjadi di close(); callback ini memberi progres dan titik batal.
            if (method_exists($za, 'registerProgressCallback')) {
                $last = -1;
                $za->registerProgressCallback(0.05, static function (float $r) use ($onProgress, &$last): void {
                    $pct = (int) round($r * 100);
                    if ($pct !== $last) {
                        $last = $pct;
                        $onProgress($pct);
                    }
                });
            }
            if ($isCanceled !== null && method_exists($za, 'registerCancelCallback')) {
                $za->registerCancelCallback(static function () use ($isCanceled, &$canceled): int {
                    if ($isCanceled()) {
                        $canceled = true;

                        return -1;
                    }

                    return 0;
                });
            }

            $closed = @$za->close();
        } catch (Throwable $e) {
            self::discard($output);
            throw $e;
        }

        if ($canceled || ($isCanceled !== null && $isCanceled())) {
            self::discard($output);
            throw new ConversionCanceled();
        }
        if (! $closed || ! is_file($output)) {
            self::discard($output);
            throw new RuntimeException('Gagal menyelesaikan ZIP.');
        }
    }

    /** @param list<array{path: string, entry: string}> $entries */
    private function create7z(array $entries, string $output, ?\Closure $isCanceled, ?string $workDir): void
    {
        $base = $workDir !== null && is_dir($workDir) ? $workDir : sys_get_temp_dir();
        $stage = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'a7z_' . bin2hex(random_bytes(8));
        if (! @mkdir($stage, 0700, true) && ! is_dir($stage)) {
            throw new RuntimeException('Gagal membuat folder staging arsip.');
        }

        try {
            // Staging: nama entri aman, tanpa menggandakan data bila hardlink tersedia.
            foreach ($entries as $e) {
                $dest = $stage . DIRECTORY_SEPARATOR . $e['entry'];
                if (! @link($e['path'], $dest) && ! @copy($e['path'], $dest)) {
                    throw new RuntimeException('Gagal menyiapkan file untuk diarsipkan.');
                }
            }

            $cmd = $this->buildCommand($output, array_column($entries, 'entry'));
            $res = $this->runner->run($cmd, $stage, max(1, $this->env->timeout(self::ENGINE_KEY)) + 5, $isCanceled);

            if ($res->canceled) {
                self::discard($output);
                throw new ConversionCanceled();
            }
            if ($res->timedOut) {
                self::discard($output);
                throw new RuntimeException('7z melewati batas waktu.');
            }
            if ($res->exitCode !== 0) {
                self::discard($output);
                $msg = trim(substr($res->stderr . ' ' . $res->stdout, 0, 500));
                throw new RuntimeException("7z gagal (exit code {$res->exitCode}): {$msg}");
            }
            if (! is_file($output) || filesize($output) === 0) {
                self::discard($output);
                throw new RuntimeException('7z selesai tetapi file arsip tidak ada.');
            }
        } finally {
            foreach ($entries as $e) {
                @unlink($stage . DIRECTORY_SEPARATOR . $e['entry']);
            }
            @rmdir($stage);
        }
    }

    private static function discard(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
