<?php

declare(strict_types=1);

namespace App\Domain\Core;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Antrean job di atas MySQL 8 / InnoDB (PDO). PHP murni, tanpa kelas CI4.
 * Semua waktu = epoch detik UTC (int). Semua query memakai prepared statement.
 *
 * Konkurensi antarproses:
 *  - Setiap operasi tulis berjalan dalam transaksi (START TRANSACTION) yang diulang
 *    otomatis (maks. 3 percobaan) bila terkena deadlock / lock wait timeout.
 *  - claimNext memakai SELECT ... FOR UPDATE SKIP LOCKED, sehingga worker tidak saling menunggu.
 *  - startStep diserialisasi per converter dengan GET_LOCK (lihat docblock-nya).
 */
final class JobQueue
{
    public const ACTIONS = ['convert', 'merge_pdf', 'archive'];

    private const STATES = ['draft', 'queued', 'running', 'done', 'failed', 'canceled'];

    private const MAX_ATTEMPTS = 3;

    /** Batas panjang kolom TEXT (64 KB) dalam byte, disisakan margin. */
    private const MAX_TEXT_BYTES = 60000;

    private const STEP_LOCK_TIMEOUT = 5;

    /** @var callable(): int */
    private $clock;

    private int $txDepth = 0;

    public function __construct(private PDO $pdo, ?callable $clock = null)
    {
        $this->clock = $clock ?? time(...);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    // ---------------------------------------------------------------- draft

    public function createDraft(string $ownerToken, int $ttlSeconds): string
    {
        $id  = Ulid::generate();
        $now = $this->now();
        $this->run(
            'INSERT INTO jobs (id, created_at, updated_at, state, owner_token, expires_at) VALUES (?, ?, ?, \'draft\', ?, ?)',
            [$id, $now, $now, $ownerToken, $now + $ttlSeconds],
        );

        return $id;
    }

    public function findDraft(string $ownerToken): ?string
    {
        $id = $this->scalar(
            'SELECT id FROM jobs WHERE owner_token = ? AND state = \'draft\' AND expires_at > ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$ownerToken, $this->now()],
        );

        return $id === null ? null : (string) $id;
    }

    public function addFile(
        string $jobId,
        string $originalName,
        string $storedName,
        string $sourceFormat,
        int $size,
        int $sortOrder = 0,
    ): string {
        return $this->transaction(function () use ($jobId, $originalName, $storedName, $sourceFormat, $size, $sortOrder): string {
            $this->requireState($jobId, 'draft');
            $id = Ulid::generate();
            $this->run(
                'INSERT INTO job_files (id, job_id, original_name, stored_name, source_format, size, sort_order, state, progress)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'uploaded\', 0)',
                [$id, $jobId, $originalName, $storedName, $sourceFormat, $size, $sortOrder],
            );
            $this->touchJob($jobId);

            return $id;
        });
    }

    public function removeFile(string $jobId, string $fileId): void
    {
        $this->transaction(function () use ($jobId, $fileId): void {
            $this->requireState($jobId, 'draft');
            $this->run('DELETE FROM job_files WHERE id = ? AND job_id = ?', [$fileId, $jobId]);
            $this->touchJob($jobId);
        });
    }

    // ----------------------------------------------------------------- read

    public function getJob(string $jobId): ?array
    {
        $job = $this->row('SELECT * FROM jobs WHERE id = ?', [$jobId]);
        if ($job === null) {
            return null;
        }

        $files = $this->rows('SELECT * FROM job_files WHERE job_id = ? ORDER BY sort_order, id', [$jobId]);
        $steps = $this->rows(
            'SELECT s.* FROM job_steps s JOIN job_files f ON f.id = s.job_file_id
             WHERE f.job_id = ? ORDER BY s.step_order, s.id',
            [$jobId],
        );
        $byFile = [];
        foreach ($steps as $s) {
            $byFile[$s['job_file_id']][] = $s;
        }
        foreach ($files as &$f) {
            $f['steps'] = $byFile[$f['id']] ?? [];
        }
        unset($f);

        $job['files'] = $files;

        return $job;
    }

    public function getJobForOwner(string $jobId, string $ownerToken): ?array
    {
        $job = $this->getJob($jobId);
        if ($job === null || ! hash_equals((string) $job['owner_token'], $ownerToken)) {
            return null;
        }

        return $job;
    }

    // -------------------------------------------------------------- enqueue

    /**
     * $stepsByFileId boleh kosong untuk aksi tanpa rute (merge_pdf, archive): tidak ada job_steps dan
     * JobRunner menjalankan aksi lewat PdfMergeTool/ArchiveTool.
     *
     * @param array<string, list<array{converterId:string, from:string, to:string}>> $stepsByFileId
     */
    public function enqueue(string $jobId, string $action, ?string $targetFormat, array $options, array $stepsByFileId): void
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException('Action tidak valid: ' . $action);
        }
        $optionsJson = json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->transaction(function () use ($jobId, $action, $targetFormat, $optionsJson, $stepsByFileId): void {
            $this->requireState($jobId, 'draft');

            $fileIds = array_column($this->rows('SELECT id FROM job_files WHERE job_id = ?', [$jobId]), 'id');
            if ($fileIds === []) {
                throw new RuntimeException('Job tidak memiliki file.');
            }
            foreach (array_keys($stepsByFileId) as $fid) {
                if (! in_array((string) $fid, $fileIds, true)) {
                    throw new InvalidArgumentException('File bukan bagian dari job: ' . $fid);
                }
            }

            if ($action === 'convert') {
                foreach ($fileIds as $fid) {
                    if (empty($stepsByFileId[(string) $fid])) {
                        throw new InvalidArgumentException('Setiap file harus punya langkah konversi: ' . $fid);
                    }
                }
            }

            foreach ($stepsByFileId as $fid => $steps) {
                $order = 1;
                foreach ($steps as $step) {
                    $this->run(
                        'INSERT INTO job_steps (id, job_file_id, step_order, converter_id, from_format, to_format, state)
                         VALUES (?, ?, ?, ?, ?, ?, \'pending\')',
                        [Ulid::generate(), (string) $fid, $order++, $step['converterId'], $step['from'], $step['to']],
                    );
                }
            }

            $now = $this->now();
            $this->run('UPDATE job_files SET state = \'queued\', progress = 0 WHERE job_id = ?', [$jobId]);
            $this->run(
                'UPDATE jobs SET state = \'queued\', action = ?, target_format = ?, options_json = ?, queued_at = ?, updated_at = ? WHERE id = ?',
                [$action, $targetFormat, $optionsJson, $now, $now, $jobId],
            );
        });
    }

    // ---------------------------------------------------------------- claim

    public function claimNext(): ?array
    {
        $id = $this->transaction(function (): ?string {
            $id = $this->scalar(
                'SELECT id FROM jobs WHERE state = \'queued\' ORDER BY queued_at, id LIMIT 1 FOR UPDATE SKIP LOCKED',
            );
            if ($id === null) {
                return null;
            }
            $now = $this->now();
            $this->run(
                'UPDATE jobs SET state = \'running\', started_at = COALESCE(started_at, ?), updated_at = ? WHERE id = ? AND state = \'queued\'',
                [$now, $now, $id],
            );

            return (string) $id;
        });

        return $id === null ? null : $this->getJob($id);
    }

    /**
     * Mulai step bila batas paralelisme converter belum tercapai.
     *
     * Cek "COUNT running" lalu "UPDATE running" harus atomik antarproses. Row lock
     * tidak cukup (tidak ada baris yang bisa dikunci untuk phantom), maka seluruh
     * transaksi diserialisasi per converter dengan advisory lock GET_LOCK. Kunci
     * diambil SEBELUM START TRANSACTION dan dilepas SESUDAH COMMIT, sehingga proses
     * berikutnya yang mendapat kunci pasti melihat hasil commit pemegang sebelumnya
     * (snapshot REPEATABLE READ baru dibuat setelah kunci didapat). Lock bersifat
     * per-koneksi dan otomatis lepas bila koneksi mati. Gagal mendapat kunci dalam
     * 5 detik = false (JobRunner akan mencoba lagi).
     */
    public function startStep(string $stepId, int $maxParallelism): bool
    {
        $step = $this->row('SELECT converter_id, state FROM job_steps WHERE id = ?', [$stepId]);
        if ($step === null || $step['state'] !== 'pending') {
            return false;
        }
        if ($maxParallelism <= 0) {
            return $this->doStartStep($stepId, 0);
        }

        // md5 menjaga nama kunci <= 64 karakter (batas MySQL) dan aman dari karakter aneh.
        $lock = 'yp_step_' . md5((string) $step['converter_id']);
        $got  = $this->scalar('SELECT GET_LOCK(?, ?)', [$lock, self::STEP_LOCK_TIMEOUT]);
        if ($got === null) {
            throw new RuntimeException('GET_LOCK gagal (error server).');
        }
        if ((int) $got !== 1) {
            return false;
        }

        try {
            return $this->doStartStep($stepId, $maxParallelism);
        } finally {
            try {
                $this->run('SELECT RELEASE_LOCK(?)', [$lock])->closeCursor();
            } catch (Throwable) {
                // koneksi putus: server melepas lock sendiri
            }
        }
    }

    private function doStartStep(string $stepId, int $maxParallelism): bool
    {
        return $this->transaction(function () use ($stepId, $maxParallelism): bool {
            $step = $this->row('SELECT converter_id, state FROM job_steps WHERE id = ?', [$stepId]);
            if ($step === null || $step['state'] !== 'pending') {
                return false;
            }
            if ($maxParallelism > 0) {
                $running = (int) $this->scalar(
                    'SELECT COUNT(*) FROM job_steps WHERE converter_id = ? AND state = \'running\'',
                    [$step['converter_id']],
                );
                if ($running >= $maxParallelism) {
                    return false;
                }
            }
            $this->run('UPDATE job_steps SET state = \'running\' WHERE id = ?', [$stepId]);
            $this->touchByStep($stepId);

            return true;
        });
    }

    public function finishStep(string $stepId, bool $ok, int $durationMs): void
    {
        $this->transaction(function () use ($stepId, $ok, $durationMs): void {
            $this->run(
                'UPDATE job_steps SET state = ?, duration_ms = ? WHERE id = ?',
                [$ok ? 'done' : 'failed', $durationMs, $stepId],
            );
            $this->touchByStep($stepId);
        });
    }

    public function setFileProgress(string $fileId, int $percent): void
    {
        $percent = max(0, min(100, $percent));
        $this->transaction(function () use ($fileId, $percent): void {
            $this->run(
                'UPDATE job_files SET progress = ?, state = \'running\' WHERE id = ? AND state IN (\'queued\', \'running\')',
                [$percent, $fileId],
            );
            $this->touchByFile($fileId);
        });
    }

    public function completeFile(string $fileId, string $outputName, int $outputSize): void
    {
        $this->transaction(function () use ($fileId, $outputName, $outputSize): void {
            $this->run(
                'UPDATE job_files SET state = \'done\', progress = 100, output_name = ?, output_size = ?, error = NULL WHERE id = ?',
                [$outputName, $outputSize, $fileId],
            );
            $this->touchByFile($fileId);
        });
    }

    /** Progres seragam untuk semua file job yang belum final (aksi gabungan: merge_pdf, archive). */
    public function setJobProgress(string $jobId, int $percent): void
    {
        $percent = max(0, min(100, $percent));
        $this->transaction(function () use ($jobId, $percent): void {
            $this->run(
                'UPDATE job_files SET progress = ?, state = \'running\' WHERE job_id = ? AND state IN (\'queued\', \'running\')',
                [$percent, $jobId],
            );
            $this->run('UPDATE jobs SET updated_at = ? WHERE id = ?', [$this->now(), $jobId]);
        });
    }

    /**
     * Selesaikan semua file job sekaligus untuk aksi yang menghasilkan SATU file (merge_pdf, archive).
     * Konvensi: file pembawa ($carrierFileId) memegang output_name/output_size; file lain 'done' tanpa output
     * (output_name NULL), sehingga unduhan job = satu file dan ukuran tersimpan tidak terhitung ganda.
     */
    public function completeGroup(string $jobId, string $carrierFileId, string $outputName, int $outputSize): void
    {
        $this->transaction(function () use ($jobId, $carrierFileId, $outputName, $outputSize): void {
            $ok = $this->scalar('SELECT COUNT(*) FROM job_files WHERE id = ? AND job_id = ?', [$carrierFileId, $jobId]);
            if ((int) $ok !== 1) {
                throw new InvalidArgumentException('File pembawa bukan bagian dari job.');
            }
            $this->run(
                'UPDATE job_files SET state = \'done\', progress = 100, output_name = NULL, output_size = NULL, error = NULL
                 WHERE job_id = ? AND id <> ?',
                [$jobId, $carrierFileId],
            );
            $this->run(
                'UPDATE job_files SET state = \'done\', progress = 100, output_name = ?, output_size = ?, error = NULL WHERE id = ?',
                [$outputName, $outputSize, $carrierFileId],
            );
            $this->run('UPDATE jobs SET updated_at = ? WHERE id = ?', [$this->now(), $jobId]);
        });
    }

    /** Gagalkan semua file job yang belum final dengan pesan yang sama (aksi gabungan). */
    public function failJobFiles(string $jobId, string $error): void
    {
        $this->transaction(function () use ($jobId, $error): void {
            $this->run(
                'UPDATE job_files SET state = \'failed\', error = ? WHERE job_id = ? AND state IN (\'queued\', \'running\', \'uploaded\')',
                [$this->clip($error), $jobId],
            );
            $this->run('UPDATE jobs SET updated_at = ? WHERE id = ?', [$this->now(), $jobId]);
        });
    }

    public function failFile(string $fileId, string $error): void
    {
        $this->transaction(function () use ($fileId, $error): void {
            $this->run('UPDATE job_files SET state = \'failed\', error = ? WHERE id = ?', [$this->clip($error), $fileId]);
            $this->touchByFile($fileId);
        });
    }

    /**
     * @throws RuntimeException bila masih ada file yang belum final (queued/running/uploaded).
     */
    public function finishJob(string $jobId): string
    {
        return $this->transaction(function () use ($jobId): string {
            $job = $this->row('SELECT state FROM jobs WHERE id = ?', [$jobId]);
            if ($job === null) {
                throw new RuntimeException('Job tidak ditemukan: ' . $jobId);
            }
            if (in_array($job['state'], ['canceled', 'done', 'failed'], true)) {
                return (string) $job['state'];
            }

            $files = $this->rows('SELECT original_name, state, error FROM job_files WHERE job_id = ? ORDER BY sort_order, id', [$jobId]);
            if ($files === []) {
                throw new RuntimeException('Job tidak memiliki file.');
            }
            $failed = array_values(array_filter($files, static fn (array $f): bool => $f['state'] === 'failed'));
            $open   = array_filter($files, static fn (array $f): bool => ! in_array($f['state'], ['done', 'failed'], true));
            if ($open !== []) {
                throw new RuntimeException('Masih ada file yang belum selesai.');
            }

            $state = $failed === [] ? 'done' : 'failed';
            $error = null;
            if ($failed !== []) {
                $first = $failed[0];
                $error = sprintf('%d dari %d file gagal. %s: %s', count($failed), count($files), $first['original_name'], (string) $first['error']);
            }
            $now = $this->now();
            $this->run(
                'UPDATE jobs SET state = ?, error = ?, finished_at = ?, updated_at = ? WHERE id = ?',
                [$state, $error === null ? null : $this->clip($error), $now, $now, $jobId],
            );

            return $state;
        });
    }

    // --------------------------------------------------------------- cancel

    public function cancel(string $jobId, string $ownerToken): bool
    {
        return $this->transaction(function () use ($jobId, $ownerToken): bool {
            $now = $this->now();
            $st  = $this->run(
                'UPDATE jobs SET state = \'canceled\', finished_at = ?, updated_at = ?
                 WHERE id = ? AND owner_token = ? AND state IN (\'draft\', \'queued\', \'running\')',
                [$now, $now, $jobId, $ownerToken],
            );

            return $st->rowCount() > 0;
        });
    }

    /** Job yang tidak ada (mis. sudah dihapus cleanup) dianggap dibatalkan agar worker berhenti. */
    public function isCanceled(string $jobId): bool
    {
        $state = $this->scalar('SELECT state FROM jobs WHERE id = ?', [$jobId]);

        return $state === null || $state === 'canceled';
    }

    /**
     * Tanda hidup worker: perbarui updated_at job yang masih running agar
     * recoverStale tidak mengantrekan ulang langkah lambat yang masih berjalan.
     */
    public function heartbeat(string $jobId): void
    {
        $this->run('UPDATE jobs SET updated_at = ? WHERE id = ? AND state = \'running\'', [$this->now(), $jobId]);
    }

    // ------------------------------------------------------------- recovery

    public function recoverStale(int $olderThanSeconds): int
    {
        return $this->transaction(function () use ($olderThanSeconds): int {
            $now = $this->now();
            $ids = array_column($this->rows(
                'SELECT id FROM jobs WHERE state = \'running\' AND updated_at < ? FOR UPDATE SKIP LOCKED',
                [$now - $olderThanSeconds],
            ), 'id');

            foreach ($ids as $id) {
                $this->run(
                    'UPDATE job_steps SET state = \'pending\', duration_ms = NULL
                     WHERE state = \'running\' AND job_file_id IN (SELECT id FROM job_files WHERE job_id = ?)',
                    [$id],
                );
                $this->run('UPDATE job_files SET state = \'queued\', progress = 0 WHERE job_id = ? AND state = \'running\'', [$id]);
                $this->run('UPDATE jobs SET state = \'queued\', started_at = NULL, updated_at = ? WHERE id = ?', [$now, $id]);
            }

            return count($ids);
        });
    }

    // -------------------------------------------------------------- cleanup

    /** @return list<string> */
    public function expiredJobIds(): array
    {
        return array_map('strval', array_column(
            $this->rows('SELECT id FROM jobs WHERE expires_at <= ? ORDER BY expires_at, id', [$this->now()]),
            'id',
        ));
    }

    public function deleteJob(string $jobId): void
    {
        $this->run('DELETE FROM jobs WHERE id = ?', [$jobId]);
    }

    /** @return array<string, int> */
    public function countByState(): array
    {
        $out = array_fill_keys(self::STATES, 0);
        foreach ($this->rows('SELECT state, COUNT(*) AS n FROM jobs GROUP BY state') as $r) {
            $out[(string) $r['state']] = (int) $r['n'];
        }

        return $out;
    }

    // ------------------------------------------------------------ listing

    /**
     * Job non-draft milik owner, terbaru dulu, beserta files_count dan progress (rata-rata progres file).
     *
     * @return list<array<string,mixed>>
     */
    public function listByOwner(string $ownerToken, int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));

        // $limit sudah int terkunci; LIMIT tidak bisa di-bind dengan emulate_prepares=false.
        return $this->rows(
            'SELECT j.id, j.state, j.action, j.target_format, j.expires_at, j.created_at, j.error,
                    (SELECT COUNT(*) FROM job_files f WHERE f.job_id = j.id) AS files_count,
                    (SELECT COALESCE(AVG(f.progress), 0) FROM job_files f WHERE f.job_id = j.id) AS progress
             FROM jobs j
             WHERE j.owner_token = ? AND j.state <> \'draft\'
             ORDER BY j.created_at DESC, j.id DESC
             LIMIT ' . $limit,
            [$ownerToken],
        );
    }

    /** Total byte input + output semua job yang masih tersimpan (untuk batas penyimpanan global). */
    public function totalStoredBytes(): int
    {
        return (int) $this->scalar('SELECT COALESCE(SUM(size + COALESCE(output_size, 0)), 0) FROM job_files');
    }

    // ------------------------------------------------------------- internal

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    private function touchJob(string $jobId): void
    {
        $this->run('UPDATE jobs SET updated_at = ? WHERE id = ?', [$this->now(), $jobId]);
    }

    private function touchByFile(string $fileId): void
    {
        $this->run('UPDATE jobs SET updated_at = ? WHERE id = (SELECT job_id FROM job_files WHERE id = ?)', [$this->now(), $fileId]);
    }

    private function touchByStep(string $stepId): void
    {
        $this->run(
            'UPDATE jobs SET updated_at = ? WHERE id = (SELECT f.job_id FROM job_steps s JOIN job_files f ON f.id = s.job_file_id WHERE s.id = ?)',
            [$this->now(), $stepId],
        );
    }

    private function requireState(string $jobId, string $expected): void
    {
        $state = $this->scalar('SELECT state FROM jobs WHERE id = ?', [$jobId]);
        if ($state === null) {
            throw new RuntimeException('Job tidak ditemukan: ' . $jobId);
        }
        if ($state !== $expected) {
            throw new RuntimeException(sprintf('Job %s berstatus %s, bukan %s.', $jobId, $state, $expected));
        }
    }

    /** Potong string ke batas kolom TEXT tanpa memotong karakter multibyte. */
    private function clip(string $s): string
    {
        return strlen($s) <= self::MAX_TEXT_BYTES ? $s : mb_strcut($s, 0, self::MAX_TEXT_BYTES, 'UTF-8');
    }

    /**
     * Jalankan dalam START TRANSACTION. Bila terkena deadlock (SQLSTATE 40001 / error
     * 1213) atau lock wait timeout (1205), transaksi di-ROLLBACK dan seluruh closure
     * dijalankan ulang (maks. MAX_ATTEMPTS kali, jeda acak 10-60 ms), sehingga closure
     * harus bebas efek samping di luar database. Nesting: closure dalam transaksi
     * aktif langsung dijalankan di transaksi luar (retry hanya di level terluar).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function transaction(callable $fn): mixed
    {
        if ($this->txDepth > 0) {
            return $fn();
        }

        for ($attempt = 1; ; $attempt++) {
            $this->txDepth = 1;
            try {
                $this->pdo->exec('START TRANSACTION');
                $result = $fn();
                $this->pdo->exec('COMMIT');

                return $result;
            } catch (Throwable $e) {
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (Throwable) {
                    // transaksi sudah berakhir
                }
                if ($attempt >= self::MAX_ATTEMPTS || ! self::isRetryable($e)) {
                    throw $e;
                }
                usleep(random_int(10_000, 60_000));
            } finally {
                $this->txDepth = 0;
            }
        }
    }

    private static function isRetryable(Throwable $e): bool
    {
        if (! $e instanceof \PDOException) {
            return false;
        }
        $info = $e->errorInfo;

        return ($info[0] ?? null) === '40001'
            || in_array((int) ($info[1] ?? 0), [1213, 1205], true)
            || $e->getCode() === '40001';
    }

    private function run(string $sql, array $params = []): \PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st;
    }

    private function row(string $sql, array $params = []): ?array
    {
        $r = $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC);

        return $r === false ? null : $r;
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function scalar(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();

        return $v === false ? null : $v;
    }
}
