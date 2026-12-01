<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Engines\ArchiveTool;
use App\Domain\Engines\PdfMergeTool;
use App\Domain\Infrastructure\StorageManager;
use RuntimeException;
use Throwable;

/**
 * Menjalankan satu job yang sudah di-claim.
 *
 * - `convert`: tiap file, tiap langkah, berurutan. Langkah yang menghasilkan banyak file (pdf -> png multi
 *   halaman) diteruskan ke langkah berikutnya untuk SETIAP file; hasil akhir banyak file dikemas menjadi
 *   satu ZIP `<nama>.zip`.
 * - `merge_pdf` / `archive`: seluruh file job menghasilkan SATU file (lihat JobQueue::completeGroup).
 */
final class JobRunner
{
    /** Batas jumlah file hasil satu langkah (jaring pengaman memori/disk). */
    private const MAX_OUTPUTS = 500;

    private const UNKNOWN_ACTION = 'Aksi tidak dikenal.';

    /** @var array<string, Converter> */
    private array $converters = [];

    /** @var callable(float): void */
    private $sleep;

    /** @var callable(string): void */
    private $log;

    /**
     * @param iterable<Converter> $converters
     * @param callable|null       $sleep              Menerima detik (float). Default: usleep.
     * @param callable|null       $log                Menerima satu baris teks. Default: diam.
     * @param float               $cancelPollSeconds  Jeda minimum antar pengecekan batal ke DB dari dalam proses engine.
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
        private readonly ?PdfMergeTool $merge = null,
        private readonly ?ArchiveTool $archive = null,
        private readonly float $cancelPollSeconds = 1.0,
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

            if ($action === 'convert') {
                $canceled = $this->runConvert($job, $produced);
            } elseif ($action === 'merge_pdf' || $action === 'archive') {
                $canceled = $this->runGroup($job, $action, $produced) === 'canceled';
            } else {
                $this->queue->failJobFiles($jobId, self::UNKNOWN_ACTION);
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
     * @param list<string>         $produced
     *
     * @return bool true bila dibatalkan
     */
    private function runConvert(array $job, array &$produced): bool
    {
        $jobId = (string) $job['id'];
        $files = is_array($job['files'] ?? null) ? $job['files'] : [];
        $taken = [];

        foreach ($files as $file) {
            if ($this->queue->isCanceled($jobId)) {
                return true;
            }

            $fileId = (string) $file['id'];

            try {
                $outcome = $this->runFile($job, $file, $taken, $produced);
            } catch (Throwable $e) {
                $this->say("Job {$jobId} file {$fileId}: " . $e->getMessage());
                $this->queue->failFile($fileId, 'Konversi gagal.');
                continue;
            }

            if ($outcome === 'canceled') {
                return true;
            }
        }

        return false;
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

        $options    = $this->options($job);
        $isCanceled = $this->cancelProbe($jobId);
        $workRoot   = $this->storage->workDir($jobId);
        $total      = count($steps);
        $current    = [$input]; // satu atau lebih file; langkah dijalankan untuk tiap file
        $lastPct    = -1;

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

            $stepDir  = $workRoot . DIRECTORY_SEPARATOR . 'f' . $fileId . DIRECTORY_SEPARATOR . 'step' . ($i + 1);
            $started  = hrtime(true);
            $ok       = false;
            $wasCancel = false;
            $results  = [];
            $error    = null;

            try {
                $n = count($current);
                foreach ($current as $k => $in) {
                    $dir = $n === 1 ? $stepDir : $stepDir . DIRECTORY_SEPARATOR . 'p' . ($k + 1);
                    if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                        throw new RuntimeException('Gagal membuat folder langkah.');
                    }

                    $step = new ConversionStep(
                        (string) $stepRow['converter_id'],
                        (string) $stepRow['from_format'],
                        (string) $stepRow['to_format'],
                        $in,
                        $dir,
                        $workRoot,
                        $options,
                        $isCanceled,
                    );

                    $progress = function (int $pct) use ($fileId, $i, $k, $n, $total, &$lastPct): void {
                        $pct     = max(0, min(100, $pct));
                        $stepPct = intdiv($k * 100 + $pct, $n);
                        $overall = intdiv($i * 100 + $stepPct, $total);
                        if ($overall !== $lastPct) {
                            $lastPct = $overall;
                            $this->queue->setFileProgress($fileId, $overall);
                        }
                    };

                    $made = $converter->convert($step, $progress);
                    if ($made === []) {
                        throw new RuntimeException('Langkah tidak menghasilkan file.');
                    }
                    foreach ($made as $m) {
                        if (! is_file((string) $m)) {
                            throw new RuntimeException('Langkah tidak menghasilkan file.');
                        }
                        $results[] = (string) $m;
                    }
                    if (count($results) > self::MAX_OUTPUTS) {
                        throw new RuntimeException('Langkah menghasilkan terlalu banyak file.');
                    }
                }
                $ok = true;
            } catch (ConversionCanceled) {
                $wasCancel = true;
            } catch (Throwable $e) {
                $error = $e;
            }

            $this->queue->finishStep($stepId, $ok, (int) round((hrtime(true) - $started) / 1_000_000));

            if ($wasCancel) {
                return 'canceled';
            }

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

            $current = $results;
        }

        $outDir = $this->storage->outDir($jobId);
        $last   = $steps[$total - 1];

        if (count($current) === 1) {
            // Hasil tunggal: salin sebagai file tunggal.
            $result = $current[0];
            $ext    = strtolower(pathinfo($result, PATHINFO_EXTENSION));
            if ($ext === '') {
                $ext = (string) $last['to_format'];
            }
            $name   = $this->resolver->resolve($outDir, (string) $file['original_name'], $ext, $taken);
            $target = $outDir . DIRECTORY_SEPARATOR . $name;
            if (! @copy($result, $target)) {
                $this->queue->failFile($fileId, 'Gagal menyimpan hasil konversi.');

                return 'failed';
            }
            $produced[] = $target;
        } else {
            // Banyak file (mis. halaman PDF): kemas menjadi satu ZIP bernama <nama>.zip.
            if ($this->archive === null) {
                $this->queue->failFile($fileId, 'Hasil berupa banyak file tetapi pengemas ZIP tidak tersedia di server.');

                return 'failed';
            }
            $name   = $this->resolver->resolve($outDir, (string) $file['original_name'], 'zip', $taken);
            $target = $outDir . DIRECTORY_SEPARATOR . $name;
            $produced[] = $target;

            try {
                $this->archive->create(
                    $this->pageEntries($current, (string) $file['original_name']),
                    $target,
                    'zip',
                    $isCanceled,
                    static function (int $pct): void {
                    },
                    $workRoot,
                );
            } catch (ConversionCanceled) {
                return 'canceled';
            } catch (Throwable $e) {
                $this->say("Job {$jobId} file {$fileId} pengemasan ZIP: " . $e->getMessage());
                @unlink($target);
                $this->queue->failFile($fileId, 'Gagal mengemas hasil konversi menjadi ZIP.');

                return 'failed';
            }
        }

        if ($this->queue->isCanceled($jobId)) {
            return 'canceled';
        }

        $this->queue->completeFile($fileId, $name, (int) filesize($target));

        return 'done';
    }

    /**
     * Nama entri ZIP untuk hasil banyak file: <nama asli>-001.<ext>, -002, ... (urutan = urutan hasil).
     *
     * @param list<string> $paths
     *
     * @return list<array{path: string, name: string}>
     */
    private function pageEntries(array $paths, string $originalName): array
    {
        $display = $this->resolver->safeDisplayName($originalName);
        $dot     = strrpos($display, '.');
        $stem    = $dot !== false && $dot > 0 ? substr($display, 0, $dot) : $display;
        $width   = max(3, strlen((string) count($paths)));

        $entries = [];
        foreach ($paths as $i => $path) {
            $ext       = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $entries[] = [
                'path' => $path,
                'name' => sprintf('%s-%0' . $width . 'd%s', $stem, $i + 1, $ext === '' ? '' : '.' . $ext),
            ];
        }

        return $entries;
    }

    /**
     * Aksi yang menggabungkan seluruh file job menjadi satu file (merge_pdf, archive).
     *
     * @param array<string, mixed> $job
     * @param list<string>         $produced
     *
     * @return string 'done' | 'failed' | 'canceled'
     */
    private function runGroup(array $job, string $action, array &$produced): string
    {
        $jobId = (string) $job['id'];
        $files = array_values(is_array($job['files'] ?? null) ? $job['files'] : []);
        if ($files === []) {
            return 'failed';
        }

        $options    = $this->options($job);
        $isCanceled = $this->cancelProbe($jobId);
        $workRoot   = $this->storage->workDir($jobId);
        $outDir     = $this->storage->outDir($jobId);
        $target     = null;
        $lastPct    = -1;

        $progress = function (int $pct) use ($jobId, &$lastPct): void {
            $pct = max(0, min(99, $pct)); // 100 hanya lewat completeGroup
            if ($pct !== $lastPct) {
                $lastPct = $pct;
                $this->queue->setJobProgress($jobId, $pct);
            }
        };

        // Sumber: urutan sort_order (dari JobQueue::getJob), kecuali merge_pdf punya options.order.
        $paths = [];
        foreach ($files as $f) {
            $p = $this->storage->uploadDir($jobId) . DIRECTORY_SEPARATOR . $this->baseName((string) $f['stored_name']);
            if (! is_file($p)) {
                $this->queue->failJobFiles($jobId, 'File sumber tidak ditemukan.');

                return 'failed';
            }
            $paths[(string) $f['id']] = $p;
        }

        try {
            if ($action === 'merge_pdf') {
                if ($this->merge === null) {
                    $this->queue->failJobFiles($jobId, 'Fitur gabung PDF belum tersedia di server.');

                    return 'failed';
                }
                foreach ($files as $f) {
                    if (strtolower((string) $f['source_format']) !== 'pdf') {
                        $this->queue->failJobFiles($jobId, 'Semua file harus berformat PDF untuk digabung.');

                        return 'failed';
                    }
                }

                $ordered = $this->orderedIds($files, $options['order'] ?? null);
                if ($ordered === null) {
                    $this->queue->failJobFiles($jobId, 'Urutan file untuk penggabungan tidak valid.');

                    return 'failed';
                }

                $name   = $this->resolver->resolve($outDir, 'gabungan', 'pdf');
                $target = $outDir . DIRECTORY_SEPARATOR . $name;
                $produced[] = $target;

                $this->merge->merge(array_map(static fn (string $id): string => $paths[$id], $ordered), $target, $isCanceled, $progress);
                $failMessage = 'Penggabungan PDF gagal.';
            } else {
                $format = strtolower((string) ($job['target_format'] ?? ($options['format'] ?? 'zip')));
                if ($format === '') {
                    $format = 'zip';
                }
                if (! in_array($format, ArchiveTool::FORMATS, true)) {
                    $this->queue->failJobFiles($jobId, 'Format arsip tidak didukung.');

                    return 'failed';
                }
                if ($this->archive === null) {
                    $this->queue->failJobFiles($jobId, 'Fitur arsip belum tersedia di server.');

                    return 'failed';
                }

                $name   = $this->resolver->resolve($outDir, 'arsip', $format);
                $target = $outDir . DIRECTORY_SEPARATOR . $name;
                $produced[] = $target;

                $inputs = [];
                foreach ($files as $f) {
                    $inputs[] = ['path' => $paths[(string) $f['id']], 'name' => (string) $f['original_name']];
                }
                $this->archive->create($inputs, $target, $format, $isCanceled, $progress, $workRoot);
                $failMessage = 'Pembuatan arsip gagal.';
            }
        } catch (ConversionCanceled) {
            return 'canceled';
        } catch (Throwable $e) {
            $this->say("Job {$jobId} aksi {$action}: " . $e->getMessage());
            if ($target !== null) {
                @unlink($target);
            }
            $this->queue->failJobFiles($jobId, $action === 'merge_pdf' ? 'Penggabungan PDF gagal.' : 'Pembuatan arsip gagal.');

            return 'failed';
        }

        if ($this->queue->isCanceled($jobId)) {
            return 'canceled';
        }
        if (! is_file($target) || filesize($target) === 0) {
            $this->queue->failJobFiles($jobId, $failMessage);

            return 'failed';
        }

        // Konvensi: file pertama (sort_order) membawa output; file lain selesai tanpa output.
        $this->queue->completeGroup($jobId, (string) $files[0]['id'], (string) $name, (int) filesize($target));

        return 'done';
    }

    /**
     * Urutan id file untuk merge: options.order bila ada (harus permutasi lengkap id file job), selain itu sort_order.
     *
     * @param list<array<string,mixed>> $files
     *
     * @return list<string>|null null bila options.order tidak valid
     */
    private function orderedIds(array $files, mixed $order): ?array
    {
        $ids = array_map(static fn (array $f): string => (string) $f['id'], $files);
        if ($order === null) {
            return $ids;
        }
        if (! is_array($order) || ! array_is_list($order) || count($order) !== count($ids)) {
            return null;
        }
        $order = array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $order);
        $a     = $order;
        $b     = $ids;
        sort($a);
        sort($b);

        return $a === $b ? $order : null;
    }

    /** @return array<string, mixed> */
    private function options(array $job): array
    {
        if (is_string($job['options_json'] ?? null) && $job['options_json'] !== '') {
            $decoded = json_decode($job['options_json'], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * Closure pembatalan untuk proses engine: true bila job dibatalkan. Hasil `true` bersifat final;
     * pengecekan ke DB dibatasi satu kali per cancelPollSeconds agar tidak membebani database.
     *
     * @return \Closure(): bool
     */
    private function cancelProbe(string $jobId): \Closure
    {
        $last      = null;
        $canceled  = false;
        $interval  = (int) ($this->cancelPollSeconds * 1_000_000_000);
        $beatEvery = 30 * 1_000_000_000;
        $lastBeat  = hrtime(true);

        return function () use ($jobId, &$last, &$canceled, $interval, $beatEvery, &$lastBeat): bool {
            if ($canceled) {
                return true;
            }
            $now = hrtime(true);
            if ($last !== null && $now - $last < $interval) {
                return false;
            }
            $last = $now;

            if ($now - $lastBeat >= $beatEvery) {
                $lastBeat = $now;
                $this->queue->heartbeat($jobId);
            }

            return $canceled = $this->queue->isCanceled($jobId);
        };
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
