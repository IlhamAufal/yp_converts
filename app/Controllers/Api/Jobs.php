<?php

namespace App\Controllers\Api;

use App\Domain\Engines\ArchiveTool;
use App\Libraries\JobPresenter;
use App\Libraries\PublicText;
use CodeIgniter\HTTP\ResponseInterface;
use RuntimeException;
use ZipArchive;

class Jobs extends BaseApiController
{
    /** POST /api/jobs */
    public function create(): ResponseInterface
    {
        return $this->guard(function (): ResponseInterface {
            $body = $this->jsonBody();
            $job  = $this->ownedJob($body['job_id'] ?? null);

            if ($job['state'] !== 'draft') {
                $this->fail('job_not_draft', 'Job ini sudah dijalankan.', 422);
            }
            if ($job['files'] === []) {
                $this->fail('no_files', 'Tambahkan minimal satu file sebelum memulai konversi.', 422);
            }

            $action = $body['action'] ?? null;
            if (! is_string($action) || ! in_array($action, ['convert', 'merge_pdf', 'archive'], true)) {
                $this->fail('invalid_action', 'Aksi tidak dikenal.', 400);
            }
            if ($action !== 'convert') {
                return $this->createGroupJob($job, $action, $body);
            }

            $target = $body['target_format'] ?? null;
            if (! is_string($target) || $target === '') {
                $this->fail('invalid_target', 'Format tujuan wajib diisi.', 400);
            }
            $target = strtolower($target);
            $def    = $this->registry()->get($target);
            if ($def === null) {
                $this->fail('unsupported_target', 'Format tujuan tidak didukung.', 422);
            }

            $options = $this->options($body['options'] ?? []);

            $planner = $this->planner();
            $steps   = [];
            foreach ($job['files'] as $f) {
                $from = strtolower((string) $f['source_format']);
                if ($from === $def->id) {
                    $this->fail('same_format', sprintf('File "%s" sudah berformat %s.', $f['original_name'], $def->name), 422);
                }
                $plan = $planner->plan($from, $def->id);
                if ($plan === null) {
                    $this->fail('no_route', sprintf('File "%s" tidak dapat dikonversi ke %s.', $f['original_name'], $def->name), 422);
                }
                $reason = $planner->unavailableReason($plan);
                if ($reason !== null) {
                    $this->fail('engine_unavailable', sprintf(
                        'Konversi "%s" ke %s belum tersedia di server: %s',
                        $f['original_name'],
                        $def->name,
                        PublicText::scrub($reason),
                    ), 422);
                }

                foreach ($plan->edges as $e) {
                    $steps[$f['id']][] = ['converterId' => $e->converterId, 'from' => $e->from, 'to' => $e->to];
                }
            }

            try {
                $this->queue()->enqueue($job['id'], 'convert', $def->id, $options, $steps);
            } catch (RuntimeException) { // balapan: job berpindah state
                $this->fail('job_not_draft', 'Job ini sudah dijalankan.', 422);
            }

            return $this->json(['job' => JobPresenter::summary($this->queue()->getJob($job['id']) ?? $job)], 202);
        });
    }

    /**
     * merge_pdf / archive: semua file job menjadi satu file. Tanpa rute RoutePlanner, jadi tanpa job_steps.
     *
     * @param array<string,mixed> $job
     * @param array<string,mixed> $body
     */
    private function createGroupJob(array $job, string $action, array $body): ResponseInterface
    {
        $rawOptions = $body['options'] ?? [];
        $order      = null;
        $target     = $body['target_format'] ?? null;

        if ($action === 'merge_pdf') {
            if (is_array($rawOptions) && array_key_exists('order', $rawOptions)) {
                $order = $this->mergeOrder($rawOptions['order'], $job['files']);
                unset($rawOptions['order']);
            }
            $target = is_string($target) ? strtolower($target) : null;
            if ($target !== 'pdf') {
                $this->fail('invalid_target', 'Format tujuan penggabungan harus pdf.', 400);
            }
            if (count($job['files']) < 2) {
                $this->fail('merge_needs_two', 'Pilih minimal 2 file PDF untuk digabung.', 422);
            }
            foreach ($job['files'] as $f) {
                if (strtolower((string) $f['source_format']) !== 'pdf') {
                    $this->fail('merge_not_pdf', sprintf('File "%s" bukan PDF. Penggabungan hanya untuk PDF.', $f['original_name']), 422);
                }
            }
            $status = service('pdfMergeTool')->status();
        } else {
            $target = is_string($target) ? strtolower($target) : null;
            if ($target === null || $target === '') {
                $this->fail('invalid_target', 'Format arsip wajib diisi.', 400);
            }
            if (! in_array($target, ArchiveTool::FORMATS, true)) {
                $this->fail('unsupported_target', 'Format arsip tidak didukung.', 422);
            }
            $status = service('archiveTool')->status($target);
        }

        if (! $status->available) {
            $this->fail('engine_unavailable', 'Fitur ini belum tersedia di server: ' . PublicText::scrub($status->reason), 422);
        }

        $options = $this->options($rawOptions);
        if ($order !== null) {
            $options['order'] = $order;
        }

        try {
            $this->queue()->enqueue($job['id'], $action, $target, $options, []);
        } catch (RuntimeException) { // balapan: job berpindah state
            $this->fail('job_not_draft', 'Job ini sudah dijalankan.', 422);
        }

        return $this->json(['job' => JobPresenter::summary($this->queue()->getJob($job['id']) ?? $job)], 202);
    }

    /**
     * options.order: daftar fileId yang harus permutasi lengkap dari file job.
     *
     * @param list<array<string,mixed>> $files
     *
     * @return list<string>
     */
    private function mergeOrder(mixed $order, array $files): array
    {
        $ids = array_map(static fn (array $f): string => (string) $f['id'], $files);
        if (! is_array($order) || ! array_is_list($order) || count($order) !== count($ids)) {
            $this->fail('invalid_order', 'Urutan file harus memuat semua file job tepat satu kali.', 422);
        }
        foreach ($order as $id) {
            if (! is_string($id) || ! $this->isUlid($id)) {
                $this->fail('invalid_order', 'Urutan file harus memuat semua file job tepat satu kali.', 422);
            }
        }
        $a = $order;
        $b = $ids;
        sort($a);
        sort($b);
        if ($a !== $b) {
            $this->fail('invalid_order', 'Urutan file harus memuat semua file job tepat satu kali.', 422);
        }

        return $order;
    }

    /** GET /api/jobs/{id} */
    public function show(string $id): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->json(JobPresenter::summary($this->ownedJob($id))));
    }

    /** DELETE /api/jobs/{id}: batalkan queued/running, atau hapus draft beserta file fisiknya. */
    public function cancel(string $id): ResponseInterface
    {
        return $this->guard(function () use ($id): ResponseInterface {
            $job = $this->ownedJob($id);

            if ($job['state'] === 'draft') {
                // Hapus fisik dulu: bila gagal, baris DB tetap ada dan dibersihkan cleanup.
                $this->storage()->deleteJob($job['id']);
                $this->queue()->deleteJob($job['id']);
            } elseif (! in_array($job['state'], ['queued', 'running'], true) || ! $this->queue()->cancel($job['id'], $this->ownerHash())) {
                $this->fail('job_not_cancelable', 'Job ini sudah selesai dan tidak bisa dibatalkan.', 422);
            }

            return $this->json(['ok' => true, 'state' => 'canceled']);
        });
    }

    /** GET /api/session/jobs */
    /** GET /api/session/draft: draft aktif milik pemanggil beserta file-nya (untuk memulihkan ruang kerja setelah refresh). */
    public function draft(): ResponseInterface
    {
        return $this->guard(function (): ResponseInterface {
            $id = $this->queue()->findDraft($this->ownerHash());
            $job = $id === null ? null : $this->queue()->getJob($id);
            if ($job === null || $job['files'] === []) {
                return $this->json(['draft' => null]);
            }

            $files = [];
            foreach ($job['files'] as $f) {
                $def     = $this->registry()->get((string) $f['source_format']);
                $files[] = [
                    'id'       => (string) $f['id'],
                    'name'     => (string) $f['original_name'],
                    'size'     => (int) $f['size'],
                    'format'   => (string) $f['source_format'],
                    'category' => $def === null ? '' : $def->category,
                ];
            }

            return $this->json(['draft' => ['id' => (string) $job['id'], 'files' => $files]]);
        });
    }

    public function mine(): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->json([
            'jobs' => array_map(JobPresenter::listItem(...), $this->queue()->listByOwner($this->ownerHash(), 20)),
        ]));
    }

    /** GET /api/jobs/{id}/download[?file=<fileId>] */
    public function download(string $id): ResponseInterface
    {
        return $this->guard(function () use ($id): ResponseInterface {
            $job = $this->ownedJob($id);
            if ($job['state'] !== 'done') {
                $this->fail('job_not_ready', 'Hasil konversi belum siap diunduh.', 422);
            }

            $outDir = $this->storage()->outDir($job['id']);
            $done   = array_values(array_filter(
                $job['files'],
                static fn (array $f): bool => $f['state'] === 'done' && is_string($f['output_name']) && $f['output_name'] !== '',
            ));

            $wanted = $this->request->getGet('file');
            if ($wanted !== null) {
                if (! $this->isUlid($wanted)) {
                    $this->fail('file_not_found', 'File tidak ditemukan.', 404);
                }
                $done = array_values(array_filter($done, static fn (array $f): bool => $f['id'] === $wanted));
            }
            if ($done === []) {
                $this->fail('file_not_found', 'File hasil tidak ditemukan.', 404);
            }

            // Path output dari DB divalidasi lagi: harus berada di dalam out/<jobId>.
            $paths = [];
            foreach ($done as $f) {
                $paths[] = [$this->outputPath($outDir, (string) $f['output_name']), (string) $f['output_name']];
            }

            if (count($paths) === 1) {
                return $this->send($paths[0][0], $paths[0][1]);
            }

            return $this->sendZip($job['id'], $paths);
        });
    }

    private function outputPath(string $outDir, string $name): string
    {
        if ($name !== basename(str_replace('\\', '/', $name))) {
            $this->fail('file_not_found', 'File hasil tidak ditemukan.', 404);
        }
        try {
            $path = $this->storage()->ensureInside($outDir . DIRECTORY_SEPARATOR . $name, $outDir);
        } catch (RuntimeException) {
            $this->fail('file_not_found', 'File hasil tidak ditemukan.', 404);
        }
        if (! is_file($path) || is_link($path)) {
            $this->fail('file_not_found', 'File hasil sudah dihapus atau kedaluwarsa.', 404);
        }

        return $path;
    }

    private function send(string $path, string $name, ?string $deleteAfter = null): ResponseInterface
    {
        if ($deleteAfter !== null) {
            register_shutdown_function(static function () use ($deleteAfter): void {
                @unlink($deleteAfter);
            });
        }

        $resp = $this->response->download($path, null);

        return $resp
            ->removeHeader('Cache-Control')
            ->setHeader('Content-Disposition', self::disposition($name))
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cache-Control', 'no-store');
    }

    /** @param list<array{0:string,1:string}> $items [path, namaFile] */
    private function sendZip(string $jobId, array $items): ResponseInterface
    {
        $work = $this->storage()->workDir($jobId);
        $zip  = $this->storage()->ensureInside($work . DIRECTORY_SEPARATOR . 'dl_' . bin2hex(random_bytes(8)) . '.zip', $work);
        // Hapus zip sementara sesudah respons terkirim (juga bila pembuatan gagal).
        register_shutdown_function(static function () use ($zip): void {
            @unlink($zip);
        });

        $za = new ZipArchive();
        if ($za->open($zip, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Gagal membuat ZIP.');
        }

        $used = [];
        foreach ($items as [$path, $name]) {
            $entry = $this->uniqueEntry($name, $used);
            if (! $za->addFile($path, $entry)) {
                $za->close();
                throw new RuntimeException('Gagal menambah file ke ZIP.');
            }
        }
        if (! $za->close()) {
            throw new RuntimeException('Gagal menyelesaikan ZIP.');
        }

        return $this->send($zip, 'hasil-konversi.zip');
    }

    /** Nama entri ZIP aman (tanpa folder/traversal) dan unik (tak peka huruf besar-kecil). @param array<string,bool> $used */
    private function uniqueEntry(string $name, array &$used): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = ltrim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $base), '.-');
        $base = $base === '' ? 'file' : $base;

        $dot  = strrpos($base, '.');
        $stem = $dot === false || $dot === 0 ? $base : substr($base, 0, $dot);
        $ext  = $dot === false || $dot === 0 ? '' : substr($base, $dot);

        $n = 1;
        do {
            $candidate = $n === 1 ? $base : "{$stem} ({$n}){$ext}";
            $n++;
        } while (isset($used[strtolower($candidate)]));
        $used[strtolower($candidate)] = true;

        return $candidate;
    }

    /** Content-Disposition attachment dengan fallback ASCII dan filename* UTF-8. */
    private static function disposition(string $name): string
    {
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $ascii = (string) preg_replace('/[^\x20-\x7E]/u', '_', $clean);
        $ascii = str_replace(['"', '\\', '%', ';'], '_', $ascii);

        return sprintf('attachment; filename="%s"; filename*=UTF-8\'\'%s', $ascii, rawurlencode($clean));
    }

    /**
     * Opsi v1: objek datar dengan kunci [a-z_] dan nilai skalar pendek (nilai dilewatkan ke converter,
     * jadi dibatasi ketat).
     *
     * @return array<string, scalar>
     */
    private function options(mixed $raw): array
    {
        if (! is_array($raw) || count($raw) > 16) {
            $this->fail('invalid_options', 'Opsi tidak valid.', 400);
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (! is_string($k) || preg_match('/^[a-z_]{1,32}$/', $k) !== 1
                || ! (is_int($v) || is_bool($v) || (is_string($v) && strlen($v) <= 64 && preg_match('/^[\w.\- ]*$/u', $v) === 1))) {
                $this->fail('invalid_options', 'Opsi tidak valid.', 400);
            }
            $out[$k] = $v;
        }

        return $out;
    }
}
