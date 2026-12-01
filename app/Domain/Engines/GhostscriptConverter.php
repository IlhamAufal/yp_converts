<?php

declare(strict_types=1);

namespace App\Domain\Engines;

use App\Domain\Core\ConversionCanceled;
use App\Domain\Core\ConversionEdge;
use App\Domain\Core\ConversionStep;
use App\Domain\Core\Converter;
use App\Domain\Core\EngineStatus;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessRunner;
use RuntimeException;

/**
 * Rasterisasi PDF ke PNG/JPG lewat Ghostscript. Satu PDF menghasilkan satu file per halaman
 * (maks. MAX_PAGES), dikembalikan berurutan. Pengemasan banyak halaman menjadi ZIP dilakukan JobRunner.
 */
final class GhostscriptConverter implements Converter
{
    public const MAX_PAGES = 100;

    private const ENGINE_KEY = 'gs';
    private const DPI        = 150;

    /** Id format -> device Ghostscript (+ argumen tambahan). */
    private const DEVICES = [
        'png' => ['-sDEVICE=png16m'],
        'jpg' => ['-sDEVICE=jpeg', '-dJPEGQ=90'],
    ];

    public function __construct(
        private readonly EngineEnvironment $env,
        private readonly ProcessRunner $runner,
    ) {
    }

    public function id(): string
    {
        return 'ghostscript';
    }

    public function edges(): array
    {
        // Bukan directOnly: docx -> pdf -> png tetap bisa direncanakan.
        return [
            new ConversionEdge('pdf', 'png', $this->id(), 15),
            new ConversionEdge('pdf', 'jpg', $this->id(), 15),
        ];
    }

    public function status(): EngineStatus
    {
        return $this->env->status(self::ENGINE_KEY);
    }

    public function maxParallelism(): int
    {
        return 0;
    }

    /**
     * Susun command (array, tanpa shell). Tidak menyentuh filesystem.
     *
     * @param string $outputPattern Jalur output berpola halaman; harus memuat tepat satu "%03d" dan tidak ada "%" lain.
     *
     * @return list<string>
     */
    public function buildCommand(ConversionStep $step, string $outputPattern): array
    {
        if ($step->from !== 'pdf' || ! isset(self::DEVICES[$step->to])) {
            throw new RuntimeException("Konversi {$step->from} -> {$step->to} tidak didukung Ghostscript.");
        }
        if (substr_count($outputPattern, '%') !== 1 || ! str_contains($outputPattern, '%03d')) {
            throw new RuntimeException('Pola output Ghostscript tidak valid.');
        }
        if ($outputPattern[0] === '|' || str_contains($step->inputPath, '%')) {
            throw new RuntimeException('Jalur file mengandung karakter yang tidak diizinkan.');
        }

        return [
            $this->env->path(self::ENGINE_KEY),
            '-dSAFER',
            '-dBATCH',
            '-dNOPAUSE',
            '-dQUIET',
            '-dNOPLATFONTS',
            ...self::DEVICES[$step->to],
            '-r' . self::DPI,
            '-dTextAlphaBits=4',
            '-dGraphicsAlphaBits=4',
            '-dFirstPage=1',
            '-dLastPage=' . self::MAX_PAGES,
            '-sOutputFile=' . $outputPattern,
            '--',
            ProcessRunner::safeArg($step->inputPath),
        ];
    }

    public function convert(ConversionStep $step, callable $onProgress): array
    {
        if ($step->from !== 'pdf' || ! isset(self::DEVICES[$step->to])) {
            throw new RuntimeException("Konversi {$step->from} -> {$step->to} tidak didukung Ghostscript.");
        }

        $input = realpath($step->inputPath);
        if ($input === false || ! is_file($input)) {
            throw new RuntimeException('File input tidak ditemukan atau bukan file biasa.');
        }
        if (strpbrk($input, '%') !== false) {
            throw new RuntimeException('Nama file input mengandung karakter yang tidak diizinkan.');
        }

        $outDir = realpath($step->outputDir);
        if ($outDir === false || ! is_dir($outDir)) {
            throw new RuntimeException('Folder output tidak ditemukan.');
        }
        if (strpbrk($outDir, '%|') !== false) {
            throw new RuntimeException('Folder output mengandung karakter yang tidak diizinkan.');
        }

        $onProgress(0);

        $base = $this->safeBaseName($input);
        $this->discardPages($outDir, $base, $step->to);

        $safeStep = new ConversionStep(
            $step->converterId,
            $step->from,
            $step->to,
            $input,
            $outDir,
            $step->workDir,
            $step->options,
            $step->isCanceled,
        );
        $pattern = $outDir . DIRECTORY_SEPARATOR . $base . '-%03d.' . $step->to;
        $cmd     = $this->buildCommand($safeStep, $pattern);

        $res = $this->runner->run($cmd, null, max(1, $this->env->timeout(self::ENGINE_KEY)) + 5, $step->isCanceled);

        if ($res->canceled) {
            $this->discardPages($outDir, $base, $step->to);
            throw new ConversionCanceled();
        }
        if ($res->timedOut) {
            $this->discardPages($outDir, $base, $step->to);
            throw new RuntimeException('Ghostscript melewati batas waktu.');
        }
        if ($res->exitCode !== 0) {
            $this->discardPages($outDir, $base, $step->to);
            $msg = trim(substr($res->stderr . ' ' . $res->stdout, 0, 500));
            throw new RuntimeException("Ghostscript gagal (exit code {$res->exitCode}): {$msg}");
        }

        $pages = $this->pages($outDir, $base, $step->to);
        if ($pages === []) {
            throw new RuntimeException('Ghostscript selesai tetapi tidak ada halaman yang dihasilkan.');
        }

        $onProgress(100);

        return $pages;
    }

    /**
     * Halaman hasil, terurut numerik.
     *
     * @return list<string>
     */
    private function pages(string $outDir, string $base, string $ext): array
    {
        $found = [];
        $re    = '/^' . preg_quote($base, '/') . '-(\d{3,})\.' . preg_quote($ext, '/') . '$/';
        foreach (scandir($outDir) ?: [] as $item) {
            if (preg_match($re, $item, $m) === 1) {
                $path = $outDir . DIRECTORY_SEPARATOR . $item;
                if (is_file($path) && filesize($path) > 0) {
                    $found[(int) $m[1]] = $path;
                }
            }
        }
        ksort($found);

        return array_values($found);
    }

    private function discardPages(string $outDir, string $base, string $ext): void
    {
        $re = '/^' . preg_quote($base, '/') . '-\d{3,}\.' . preg_quote($ext, '/') . '$/';
        foreach (scandir($outDir) ?: [] as $item) {
            if (preg_match($re, $item) === 1 && is_file($outDir . DIRECTORY_SEPARATOR . $item)) {
                @unlink($outDir . DIRECTORY_SEPARATOR . $item);
            }
        }
    }

    /** Nama dasar input tanpa ekstensi, dibatasi ke [A-Za-z0-9._-]; cadangan "page". */
    private function safeBaseName(string $path): string
    {
        $base = pathinfo($path, PATHINFO_FILENAME);
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? '';
        $base = ltrim(substr($base, 0, 100), '.-_');

        return $base === '' ? 'page' : $base;
    }
}
