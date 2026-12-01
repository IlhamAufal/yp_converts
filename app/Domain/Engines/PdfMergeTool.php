<?php

declare(strict_types=1);

namespace App\Domain\Engines;

use App\Domain\Core\ConversionCanceled;
use App\Domain\Core\EngineStatus;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessRunner;
use InvalidArgumentException;
use RuntimeException;

/** Menggabungkan beberapa PDF menjadi satu lewat Ghostscript (pdfwrite). Bukan Converter satu-ke-satu. */
class PdfMergeTool
{
    private const ENGINE_KEY = 'gs';

    public function __construct(
        private readonly EngineEnvironment $env,
        private readonly ProcessRunner $runner,
    ) {
    }

    public function status(): EngineStatus
    {
        return $this->env->status(self::ENGINE_KEY);
    }

    /**
     * Susun command (array, tanpa shell). Input harus jalur absolut; urutan array = urutan halaman.
     * Input diberikan sebagai argumen posisi (bukan "--": itu hanya menerima satu file di Ghostscript);
     * jalur absolut tidak pernah berawalan "-" atau "@".
     *
     * @param list<string> $inputs
     *
     * @return list<string>
     */
    public function buildCommand(array $inputs, string $outputPath): array
    {
        if ($inputs === []) {
            throw new InvalidArgumentException('Tidak ada PDF untuk digabung.');
        }
        if ($outputPath === '' || str_contains($outputPath, '%') || $outputPath[0] === '|' || ! self::isAbsolute($outputPath)) {
            throw new InvalidArgumentException('Jalur output tidak valid.');
        }
        foreach ($inputs as $in) {
            if (! is_string($in) || str_contains($in, '%') || ! self::isAbsolute($in)) {
                throw new InvalidArgumentException('Jalur input tidak valid.');
            }
        }

        return [
            $this->env->path(self::ENGINE_KEY),
            '-dSAFER',
            '-dBATCH',
            '-dNOPAUSE',
            '-dQUIET',
            '-dNOPLATFONTS',
            '-sDEVICE=pdfwrite',
            '-sOutputFile=' . $outputPath,
            ...array_values($inputs),
        ];
    }

    /**
     * @param list<string>             $inputPdfPaths Urutan sama dengan urutan halaman hasil.
     * @param (\Closure(): bool)|null  $isCanceled
     * @param callable(int): void      $onProgress
     */
    public function merge(array $inputPdfPaths, string $outputPath, ?\Closure $isCanceled, callable $onProgress): void
    {
        if ($inputPdfPaths === []) {
            throw new InvalidArgumentException('Tidak ada PDF untuk digabung.');
        }

        $inputs = [];
        foreach ($inputPdfPaths as $p) {
            $real = is_string($p) ? realpath($p) : false;
            if ($real === false || ! is_file($real)) {
                throw new RuntimeException('File PDF input tidak ditemukan atau bukan file biasa.');
            }
            $inputs[] = $real;
        }

        $outDir = realpath(dirname($outputPath));
        if ($outDir === false || ! is_dir($outDir)) {
            throw new RuntimeException('Folder output tidak ditemukan.');
        }
        $output = $outDir . DIRECTORY_SEPARATOR . basename($outputPath);
        if (file_exists($output)) {
            throw new RuntimeException('File output sudah ada.');
        }

        $cmd = $this->buildCommand($inputs, $output);
        $onProgress(0);

        $res = $this->runner->run($cmd, null, max(1, $this->env->timeout(self::ENGINE_KEY)) + 5, $isCanceled);

        if ($res->canceled) {
            self::discard($output);
            throw new ConversionCanceled();
        }
        if ($res->timedOut) {
            self::discard($output);
            throw new RuntimeException('Ghostscript melewati batas waktu saat menggabung PDF.');
        }
        if ($res->exitCode !== 0) {
            self::discard($output);
            $msg = trim(substr($res->stderr . ' ' . $res->stdout, 0, 500));
            throw new RuntimeException("Ghostscript gagal menggabung PDF (exit code {$res->exitCode}): {$msg}");
        }
        if (! is_file($output) || filesize($output) === 0) {
            self::discard($output);
            throw new RuntimeException('Ghostscript selesai tetapi file hasil gabungan tidak ada.');
        }

        $onProgress(100);
    }

    private static function isAbsolute(string $path): bool
    {
        return $path[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
    }

    private static function discard(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
