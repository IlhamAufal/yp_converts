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
 * Konversi PDF lewat Ghostscript: rasterisasi ke PNG/JPG, ekstrak teks ke TXT, atau ekstrak teks
 * terstruktur ke DOCX (device docxwrite). Rasterisasi menghasilkan satu file per halaman
 * (maks. MAX_PAGES) yang dikembalikan berurutan; TXT/DOCX selalu satu file.
 * Pengemasan banyak halaman menjadi ZIP dilakukan JobRunner.
 */
final class GhostscriptConverter implements Converter
{
    public const MAX_PAGES = 100;

    private const ENGINE_KEY = 'gs';
    private const DPI        = 150;

    /** Id format -> device Ghostscript (+ argumen tambahan). */
    private const DEVICES = [
        'png'  => ['-sDEVICE=png16m'],
        'jpg'  => ['-sDEVICE=jpeg', '-dJPEGQ=90'],
        'txt'  => ['-sDEVICE=txtwrite'],
        'docx' => ['-sDEVICE=docxwrite'],
    ];

    /** Device yang selalu menghasilkan tepat satu file (bukan pola halaman "%03d"). */
    private const SINGLE_FILE = ['txt', 'docx'];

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
        // Bukan directOnly: docx -> pdf -> png atau pdf -> docx -> rtf tetap bisa direncanakan.
        return [
            new ConversionEdge('pdf', 'png', $this->id(), 15),
            new ConversionEdge('pdf', 'jpg', $this->id(), 15),
            new ConversionEdge('pdf', 'txt', $this->id(), 15),
            new ConversionEdge('pdf', 'docx', $this->id(), 20),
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
     * @param string $output Jalur output; device berpola halaman (png/jpg) harus memuat tepat satu "%03d"
     *                       dan tidak ada "%" lain, device file tunggal (txt/docx) tidak boleh memuat "%".
     *
     * @return list<string>
     */
    public function buildCommand(ConversionStep $step, string $output): array
    {
        if ($step->from !== 'pdf' || ! isset(self::DEVICES[$step->to])) {
            throw new RuntimeException("Konversi {$step->from} -> {$step->to} tidak didukung Ghostscript.");
        }
        $single = in_array($step->to, self::SINGLE_FILE, true);
        if ($single) {
            if ($output === '' || str_contains($output, '%')) {
                throw new RuntimeException('Jalur output Ghostscript tidak valid.');
            }
        } elseif (substr_count($output, '%') !== 1 || ! str_contains($output, '%03d')) {
            throw new RuntimeException('Pola output Ghostscript tidak valid.');
        }
        if ($output[0] === '|' || str_contains($step->inputPath, '%')) {
            throw new RuntimeException('Jalur file mengandung karakter yang tidak diizinkan.');
        }

        $cmd = [
            $this->env->path(self::ENGINE_KEY),
            '-dSAFER',
            '-dBATCH',
            '-dNOPAUSE',
            '-dQUIET',
            '-dNOPLATFONTS',
            ...self::DEVICES[$step->to],
        ];
        if (! $single) {
            // Hanya untuk rasterisasi; ekstraksi teks memproses seluruh halaman tanpa batas MAX_PAGES.
            $cmd[] = '-r' . self::DPI;
            $cmd[] = '-dTextAlphaBits=4';
            $cmd[] = '-dGraphicsAlphaBits=4';
            $cmd[] = '-dFirstPage=1';
            $cmd[] = '-dLastPage=' . self::MAX_PAGES;
        }
        $cmd[] = '-sOutputFile=' . $output;
        $cmd[] = '--';
        $cmd[] = ProcessRunner::safeArg($step->inputPath);

        return $cmd;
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

        $base   = $this->safeBaseName($input);
        $single = in_array($step->to, self::SINGLE_FILE, true);
        $output = $single
            ? $outDir . DIRECTORY_SEPARATOR . $base . '.' . $step->to
            : $outDir . DIRECTORY_SEPARATOR . $base . '-%03d.' . $step->to;

        if ($single) {
            @unlink($output);
        } else {
            $this->discardPages($outDir, $base, $step->to);
        }
        $cleanup = function () use ($single, $outDir, $base, $step, $output): void {
            if ($single) {
                @unlink($output);
            } else {
                $this->discardPages($outDir, $base, $step->to);
            }
        };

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
        $cmd = $this->buildCommand($safeStep, $output);

        $res = $this->runner->run($cmd, null, max(1, $this->env->timeout(self::ENGINE_KEY)) + 5, $step->isCanceled);

        if ($res->canceled) {
            $cleanup();
            throw new ConversionCanceled();
        }
        if ($res->timedOut) {
            $cleanup();
            throw new RuntimeException('Ghostscript melewati batas waktu.');
        }
        if ($res->exitCode !== 0) {
            $cleanup();
            $msg = trim(substr($res->stderr . ' ' . $res->stdout, 0, 500));
            if ($step->to === 'docx' && stripos($msg, 'docxwrite') !== false) {
                // docxwrite baru ada di Ghostscript 9.54; txtwrite sudah ada sejak 9.50.
                $msg .= ' — Ghostscript ini tidak memiliki device docxwrite (butuh 9.54 atau lebih baru).';
            }
            throw new RuntimeException("Ghostscript gagal (exit code {$res->exitCode}): {$msg}");
        }

        if ($single) {
            if (! is_file($output) || filesize($output) === 0) {
                @unlink($output);
                throw new RuntimeException('Ghostscript selesai tetapi file hasil tidak ada.');
            }
            $onProgress(100);

            return [$output];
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
