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

/** Konversi gambar raster dan rasterisasi SVG lewat ImageMagick (`magick`). */
final class ImageMagickConverter implements Converter
{
    private const ENGINE_KEY = 'magick';

    /** @var list<string> */
    private const RASTER = ['jpg', 'png', 'webp', 'gif', 'bmp', 'tiff', 'ico'];

    /** @var list<string> */
    private const SVG_TARGETS = ['png', 'jpg', 'webp', 'gif', 'bmp', 'tiff'];

    /** Id format -> nama coder ImageMagick (prefiks eksplisit, tanpa deteksi otomatis). */
    private const CODER = [
        'jpg'  => 'jpg',
        'png'  => 'png',
        'webp' => 'webp',
        'gif'  => 'gif',
        'bmp'  => 'bmp',
        'tiff' => 'tiff',
        'ico'  => 'ico',
        'svg'  => 'svg',
    ];

    /** Format sumber yang bisa multi-frame: ambil frame pertama. */
    private const MULTI_FRAME = ['gif', 'tiff', 'ico', 'webp'];

    /** Target tanpa kanal alpha: transparansi diratakan ke putih. */
    private const NO_ALPHA = ['jpg', 'bmp'];

    public function __construct(
        private readonly EngineEnvironment $env,
        private readonly ProcessRunner $runner,
    ) {
    }

    public function id(): string
    {
        return 'imagemagick';
    }

    public function edges(): array
    {
        $edges = [];
        foreach (self::RASTER as $from) {
            foreach (self::RASTER as $to) {
                if ($from === $to) {
                    continue;
                }
                $cost = ($from === 'gif' || $to === 'gif' || $to === 'ico') ? 15 : 10;
                $edges[] = new ConversionEdge($from, $to, $this->id(), $cost);
            }
        }
        foreach (self::SVG_TARGETS as $to) {
            $edges[] = new ConversionEdge('svg', $to, $this->id(), 15);
        }

        return $edges;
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
     * @return list<string>
     */
    public function buildCommand(ConversionStep $step, string $outputPath): array
    {
        $from = $step->from;
        $to   = $step->to;
        if (! isset(self::CODER[$from]) || ! $this->isSupported($from, $to)) {
            throw new RuntimeException("Konversi {$from} -> {$to} tidak didukung ImageMagick.");
        }

        $timeout = max(1, $this->env->timeout(self::ENGINE_KEY));

        $input = self::CODER[$from] . ':' . ProcessRunner::safeArg($step->inputPath);
        if (in_array($from, self::MULTI_FRAME, true)) {
            $input .= '[0]';
        }

        $cmd = [
            $this->env->path(self::ENGINE_KEY),
            '-limit', 'memory', '256MiB',
            '-limit', 'map', '512MiB',
            '-limit', 'disk', '1GiB',
            '-limit', 'time', (string) $timeout,
            $input,
        ];

        if (in_array($to, self::NO_ALPHA, true)) {
            array_push($cmd, '-background', 'white', '-alpha', 'remove', '-alpha', 'off');
        }
        if ($to === 'ico') {
            array_push($cmd, '-resize', '256x256>');
        }

        $cmd[] = self::CODER[$to] . ':' . ProcessRunner::safeArg($outputPath);

        return $cmd;
    }

    public function convert(ConversionStep $step, callable $onProgress): array
    {
        if (! $this->isSupported($step->from, $step->to)) {
            throw new RuntimeException("Konversi {$step->from} -> {$step->to} tidak didukung ImageMagick.");
        }

        $input = realpath($step->inputPath);
        if ($input === false || ! is_file($input)) {
            throw new RuntimeException('File input tidak ditemukan atau bukan file biasa.');
        }
        // Karakter ini ditafsirkan ImageMagick sebagai glob/indeks frame pada nama file.
        if (preg_match('/[*?\[\]{}]/', $input) === 1) {
            throw new RuntimeException('Nama file input mengandung karakter yang tidak diizinkan.');
        }

        $outDir = realpath($step->outputDir);
        if ($outDir === false || ! is_dir($outDir)) {
            throw new RuntimeException('Folder output tidak ditemukan.');
        }
        if (strpbrk($outDir, '%*?[]{}') !== false) {
            throw new RuntimeException('Folder output mengandung karakter yang tidak diizinkan.');
        }
        if (dirname($input) === $outDir) {
            throw new RuntimeException('Folder output tidak boleh sama dengan folder input.');
        }

        $onProgress(0);

        $output = $outDir . DIRECTORY_SEPARATOR . $this->safeBaseName($input) . '.' . $step->to;
        if (strcasecmp($output, $input) === 0) {
            throw new RuntimeException('Jalur output sama dengan input.');
        }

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

        $cmd    = $this->buildCommand($safeStep, $output);
        $envVar = [];
        $work   = realpath($step->workDir);
        if ($work !== false && is_dir($work)) {
            $envVar['MAGICK_TEMPORARY_PATH'] = $work;
        }

        $res = $this->runner->run($cmd, null, max(1, $this->env->timeout(self::ENGINE_KEY)) + 5, $step->isCanceled, 1048576, $envVar);

        if ($res->canceled) {
            $this->discard($output);
            throw new ConversionCanceled();
        }
        if ($res->timedOut) {
            $this->discard($output);
            throw new RuntimeException('ImageMagick melewati batas waktu.');
        }
        if ($res->exitCode !== 0) {
            $this->discard($output);
            $msg = trim(substr($res->stderr, 0, 500));
            throw new RuntimeException("ImageMagick gagal (exit code {$res->exitCode}): {$msg}");
        }
        if (! is_file($output) || filesize($output) === 0) {
            $this->discard($output);
            throw new RuntimeException('ImageMagick selesai tetapi file output tidak ada.');
        }

        $onProgress(100);

        return [$output];
    }

    private function isSupported(string $from, string $to): bool
    {
        if ($from === 'svg') {
            return in_array($to, self::SVG_TARGETS, true);
        }

        return $from !== $to && in_array($from, self::RASTER, true) && in_array($to, self::RASTER, true);
    }

    /** Nama dasar input tanpa ekstensi, dibatasi ke [A-Za-z0-9._-]; cadangan "output". */
    private function safeBaseName(string $path): string
    {
        $base = pathinfo($path, PATHINFO_FILENAME);
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? '';
        $base = ltrim(substr($base, 0, 100), '.-_');

        return $base === '' ? 'output' : $base;
    }

    private function discard(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
