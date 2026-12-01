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
        // Raster -> SVG: raster dibungkus sebagai data URI di dalam <svg> (bukan vektorisasi).
        foreach (self::RASTER as $from) {
            $edges[] = new ConversionEdge($from, 'svg', $this->id(), 12);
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
        if (! isset(self::CODER[$from]) || ! $this->isSupported($from, $step->to)) {
            throw new RuntimeException("Konversi {$from} -> {$step->to} tidak didukung ImageMagick.");
        }
        // Target SVG dari raster: ImageMagick menulis PNG perantara, lalu dibungkus ke SVG.
        $to = ($step->to === 'svg') ? 'png' : $step->to;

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

        $work = realpath($step->workDir);
        $tmp  = null;
        if ($step->to === 'svg') {
            if ($work === false || ! is_dir($work)) {
                throw new RuntimeException('Folder kerja tidak ditemukan.');
            }
            $tmp = $work . DIRECTORY_SEPARATOR . 'svgwrap_' . bin2hex(random_bytes(6)) . '.png';
        }

        $cmd    = $this->buildCommand($safeStep, $tmp ?? $output);
        $envVar = [];
        if ($work !== false && is_dir($work)) {
            $envVar['MAGICK_TEMPORARY_PATH'] = $work;
        }

        $res = $this->runner->run($cmd, null, max(1, $this->env->timeout(self::ENGINE_KEY)) + 5, $step->isCanceled, 1048576, $envVar);

        $made = $tmp ?? $output;
        if ($res->canceled) {
            $this->discard($made);
            throw new ConversionCanceled();
        }
        if ($res->timedOut) {
            $this->discard($made);
            throw new RuntimeException('ImageMagick melewati batas waktu.');
        }
        if ($res->exitCode !== 0) {
            $this->discard($made);
            $msg = trim(substr($res->stderr, 0, 500));
            throw new RuntimeException("ImageMagick gagal (exit code {$res->exitCode}): {$msg}");
        }
        if (! is_file($made) || filesize($made) === 0) {
            $this->discard($made);
            throw new RuntimeException('ImageMagick selesai tetapi file output tidak ada.');
        }
        if ($tmp !== null) {
            try {
                $this->wrapPngAsSvg($tmp, $output);
            } finally {
                $this->discard($tmp);
            }
        }

        $onProgress(100);

        return [$output];
    }

    /** Tulis SVG berisi PNG sebagai data URI base64 (raster dibungkus, bukan divektorkan). */
    private function wrapPngAsSvg(string $png, string $svgPath): void
    {
        $size = @getimagesize($png);
        $data = file_get_contents($png);
        if ($size === false || $data === false) {
            throw new RuntimeException('Gagal membaca gambar perantara untuk SVG.');
        }
        $w   = (int) $size[0];
        $h   = (int) $size[1];
        $svg = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" '
            . "width=\"{$w}\" height=\"{$h}\" viewBox=\"0 0 {$w} {$h}\">"
            . "<image width=\"{$w}\" height=\"{$h}\" href=\"data:image/png;base64," . base64_encode($data) . '"/>'
            . '</svg>';
        if (file_put_contents($svgPath, $svg) === false) {
            throw new RuntimeException('Gagal menulis file SVG.');
        }
    }

    private function isSupported(string $from, string $to): bool
    {
        if ($from === 'svg') {
            return in_array($to, self::SVG_TARGETS, true);
        }
        if ($to === 'svg') {
            return in_array($from, self::RASTER, true);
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
