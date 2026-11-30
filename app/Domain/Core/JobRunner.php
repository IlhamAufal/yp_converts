<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Infrastructure\StorageManager;
use RuntimeException;
use Throwable;

/** Menjalankan satu job yang sudah di-claim: tiap file, tiap langkah, berurutan. */
final class JobRunner
{
    private const UNSUPPORTED = 'Aksi belum didukung.';

    /** @var array<string, Converter> */
    private array $converters = [];

    /** @var callable(float): void */
    private $sleep;

    /** @var callable(string): void */
    private $log;

    /**
     * @param iterable<Converter> $converters
     * @param callable|null       $sleep       Menerima detik (float). Default: usleep.
     * @param callable|null       $log         Menerima satu baris teks. Default: diam.
     */
    public function __construct(
        private readonly JobQueue $queue,
        iterable $converters,
        private readonly StorageManager $storage,
        private readonly OutputPathResolver $resolver,
        ?callable $sleep = null,
        ?callable $log = null,
        private readonly int $maxWaitSeconds = 300,
        private readonly float $pollSeconds = 0.5,
    ) {
        foreach ($converters as $converter) {
            $this->converters[$converter->id()] = $converter;
        }
        $this->sleep = $sleep ?? static function (float $s): void {
            usleep((int) ($s * 1_000_000));
        };
        $this->log = $log ?? static function (string $m): void {
        };
    }

    /**
     * @param array<string, mixed> $job Hasil JobQueue::claimNext().
     *
     * @return string State akhir job ('canceled' bila dibatalkan).
     */
    public function run(array $job): string
    {
        $jobId    = (string) $job['id'];
        $canceled = false;
        $produced = []; // hasil di out/ yang dibuat run ini (untuk dibersihkan bila canceled)

        try {
            $action = (string) ($job['action'] ?? 'convert');
            $files  = is_array($job['files'] ?? null) ? $job['files'] : [];
            $taken  = [];

            foreach ($files as $file) {
                if ($this->queue->isCanceled($jobId)) {
                    $canceled = true;
                    break;
                }

                $fileId = (string) $file['id'];
                if ($action !== 'convert') {
                    $this->queue->failFile($fileId, self::UNSUPPORTED);
                    continue;
                }

                try {
                    $outcome = $this->runFile($job, $file, $taken, $produced);
                } catch (Throwable $e) {
                    $this->say("Job {$jobId} file {$fileId}: " . $e->getMessage());
                    $this->queue->failFile($fileId, 'Konversi gagal.');
                    continue;
                }

                if ($outcome === 'canceled') {
                    $canceled = true;
                    break;
                }
            }
        } finally {
            if ($canceled) {
                $this->discardOutputs($jobId, $produced);
            }
            $this->removeWork($jobId);
        }

        if ($canceled) {
            return 'canceled';
        }

        return $this->queue->finishJob($jobId);
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $file
     * @param array<string, bool>  $taken
     * @param list<string>         $produced
     *
     * @return string 'done' | 'failed' | 'canceled'
     */
    private function runFile(array $job, array $file, array &$taken, array &$produced): string
    {
        $jobId  = (string) $job['id'];
        $fileId = (string) $file['id'];
        $steps  = is_array($file['steps'] ?? null) ? array_values($file['steps']) : [];
        usort($steps, static fn (array $a, array $b): int => (int) $a['step_order'] <=> (int) $b['step_order']);

        if ($steps === []) {
            $this->queue->failFile($fileId, 'Tidak ada rute konversi untuk file ini.');

            return 'failed';
        }

        $input = $this->storage->uploadDir($jobId) . DIRECTORY_SEPARATOR . $this->baseName((string) $file['stored_name']);
        if (! is_file($input)) {
            $this->queue->failFile($fileId, 'File sumber tidak ditemukan.');

            return 'failed';
        }

        $options = [];
        if (is_string($job['options_json'] ?? null) && $job['options_json'] !== '') {
            $decoded = json_decode($job['options_json'], true);
            if (is_array($decoded)) {
                $options = $decoded;
            }
        }

        $workRoot = $this->storage->workDir($jobId);
        $total    = count($steps);
        $current  = $input;

        foreach ($steps as $i => $stepRow) {
            if ($this->queue->isCanceled($jobId)) {
                return 'canceled';
            }

            $stepId    = (string) $stepRow['id'];
            $converter = $this->converters[(string) $stepRow['converter_id']] ?? null;
            if ($converter === null) {
                $this->queue->failFile($fileId, 'Konverter untuk langkah ini tidak tersedia.');

                return 'failed';
            }

            $wait = $this->waitForSlot($jobId, $stepId, $converter->maxParallelism());
            if ($wait === 'canceled') {
                return 'canceled';
            }
            if ($wait === 'timeout') {
                $this->queue->failFile($fileId, 'Waktu tunggu giliran konversi habis. Silakan coba lagi nanti.');

                return 'failed';
            }

            $stepDir = $workRoot . DIRECTORY_SEPARATOR . 'f' . $fileId . DIRECTORY_SEPARATOR . 'step' . ($i + 1);
            $started = hrtime(true);
            $ok      = false;
            $result  = null;
            $error   = null;

            try {
                if (! is_dir($stepDir) && ! @mkdir($stepDir, 0700, true) && ! is_dir($stepDir)) {
                    throw new RuntimeException('Gagal membuat folder langkah.');
                }

                $step     = new ConversionStep(
                    (string) $stepRow['converter_id'],
                    (string) $stepRow['from_format'],
                    (string) $stepRow['to_format'],
                    $current,
                    $stepDir,
                    $workRoot,
                    $options,
                );
                $lastPct  = -1;
                $progress = function (int $pct) use ($fileId, $i, $total, &$lastPct): void {
                    $pct     = max(0, min(100, $pct));
                    $overall = intdiv($i * 100 + $pct, $total);
                    if ($overall !== $lastPct) {
                        $lastPct = $overall;
                        $this->queue->setFileProgress($fileId, $overall);
                    }
                };

                $files = $converter->convert($step, $progress);
                if ($files === [] || ! is_file((string) $files[0])) {
                    throw new RuntimeException('Langkah tidak menghasilkan file.');
                }
                $result = (string) $files[0];
                $ok     = true;
            } catch (Throwable $e) {
                $error = $e;
            }

            $this->queue->finishStep($stepId, $ok, (int) round((hrtime(true) - $started) / 1_000_000));

            if (! $ok) {
                $this->say("Job {$jobId} file {$fileId} langkah " . ($i + 1) . ': ' . ($error?->getMessage() ?? ''));
                $this->queue->failFile($fileId, sprintf(
                    'Konversi gagal pada langkah %d (%s ke %s).',
                    $i + 1,
                    (string) $stepRow['from_format'],
                    (string) $stepRow['to_format'],
                ));

                return 'failed';
            }

            if ($this->queue->isCanceled($jobId)) {
                return 'canceled';
            }

            $current = (string) $result;
        }

        // Salin hasil akhir ke out/.
        $outDir = $this->storage->outDir($jobId);
        $last   = $steps[$total - 1];
        $ext    = strtolower(pathinfo($current, PATHINFO_EXTENSION));
        if ($ext === '') {
            $ext = (string) $last['to_format'];
        }
        $name   = $this->resolver->resolve($outDir, (string) $file['original_name'], $ext, $taken);
        $target = $outDir . DIRECTORY_SEPARATOR . $name;
        if (! @copy($current, $target)) {
            $this->queue->failFile($fileId, 'Gagal menyimpan hasil konversi.');

            return 'failed';
        }
        $produced[] = $target;

        if ($this->queue->isCanceled($jobId)) {
            return 'canceled';
        }

        $this->queue->completeFile($fileId, $name, (int) filesize($target));

        return 'done';
    }

    /** @return string 'ok' | 'canceled' | 'timeout' */
    private function waitForSlot(string $jobId, string $stepId, int $maxParallelism): string
    {
        $waited = 0.0;
        while (! $this->queue->startStep($stepId, $maxParallelism)) {
            if ($this->queue->isCanceled($jobId)) {
                return 'canceled';
            }
            if ($waited >= $this->maxWaitSeconds) {
                return 'timeout';
            }
            ($this->sleep)($this->pollSeconds);
            $waited += $this->pollSeconds;
        }

        return 'ok';
    }

    /** @param list<string> $produced */
    private function discardOutputs(string $jobId, array $produced): void
    {
        foreach ($produced as $path) {
            @unlink($path);
        }
        try {
            @rmdir($this->storage->outDir($jobId)); // hanya berhasil bila kosong
        } catch (Throwable) {
        }
    }

    private function removeWork(string $jobId): void
    {
        try {
            $this->removeTree($this->storage->workDir($jobId));
        } catch (Throwable $e) {
            $this->say("Job {$jobId}: gagal membersihkan folder kerja. " . $e->getMessage());
        }
    }

    /** Hapus isi dan folder; symlink dihapus sebagai link. */
    private function removeTree(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir) || @rmdir($dir);

            return;
        }
        $items = is_dir($dir) ? scandir($dir) : false;
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($p) && ! is_link($p)) {
                $this->removeTree($p);
            } elseif (! @unlink($p) && is_link($p)) {
                @rmdir($p);
            }
        }
        @rmdir($dir);
    }

    private function baseName(string $name): string
    {
        $parts = preg_split('#[\\\\/]#', $name);

        return (string) end($parts);
    }

    private function say(string $message): void
    {
        ($this->log)($message);
    }
}
