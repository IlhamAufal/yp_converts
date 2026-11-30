<?php

namespace App\Controllers\Api;

use App\Domain\Core\OutputPathResolver;
use App\Domain\Infrastructure\FileSniffer;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\ResponseInterface;
use PDO;
use Throwable;

class Upload extends BaseApiController
{
    /** POST /api/upload: satu file per request. */
    public function create(): ResponseInterface
    {
        return $this->guard(function (): ResponseInterface {
            $cfg  = $this->cfg();
            $file = $this->incomingFile();

            // 1. Validasi file (tanpa menyentuh DB / disk job): ukuran, isi (magic bytes), format.
            $size = (int) $file->getSize();
            if ($size <= 0) {
                $this->fail('empty_file', 'File kosong tidak dapat diproses.', 422);
            }
            if ($size > $cfg->maxFileBytes) {
                $this->fail('file_too_large', 'Ukuran file melebihi batas ' . self::human($cfg->maxFileBytes) . ' per file.', 413);
            }

            $displayName = (new OutputPathResolver())->safeDisplayName($file->getClientName());
            $sniff       = (new FileSniffer())->sniff((string) $file->getRealPath(), $file->getClientExtension());

            if ($sniff->dangerous) {
                $this->fail('file_rejected', sprintf('File "%s" ditolak karena berbahaya. Terdeteksi: %s', $displayName, $sniff->reason ?? $sniff->mime), 422);
            }
            $def = $sniff->format === null ? null : $this->registry()->get($sniff->format);
            if ($def === null) {
                $this->fail('unsupported_format', sprintf('Format file "%s" (terdeteksi: %s) belum didukung.', $displayName, $sniff->mime), 422);
            }

            // 2. Batas penyimpanan global (aplikasi publik).
            if ($this->queue()->totalStoredBytes() + $size > $cfg->maxTotalStorageBytes) {
                $this->fail('storage_full', 'Server sedang penuh. Silakan coba lagi beberapa saat lagi.', 503);
            }

            // 3. Tentukan job + batas per job, diserialisasi per owner agar unggahan paralel tidak melewati batas.
            return $this->withOwnerLock(function () use ($file, $size, $displayName, $def, $sniff, $cfg): ResponseInterface {
                $jobId = $this->resolveDraft();
                $job   = $this->queue()->getJob($jobId);

                $count = count($job['files']);
                $total = array_sum(array_map(static fn (array $f): int => (int) $f['size'], $job['files']));
                if ($count >= $cfg->maxFilesPerJob) {
                    $this->fail('too_many_files', 'Jumlah file maksimum per job adalah ' . $cfg->maxFilesPerJob . '.', 422);
                }
                if ($total + $size > $cfg->maxJobBytes) {
                    $this->fail('job_too_large', 'Total ukuran file dalam satu job melebihi batas ' . self::human($cfg->maxJobBytes) . '.', 413);
                }

                // 4. Simpan: nama acak di uploadDir; hapus file fisik bila DB gagal.
                $storage = $this->storage();
                $dir     = $storage->uploadDir($jobId);
                $stored  = $storage->newStoredName();
                $target  = $storage->ensureInside($dir . DIRECTORY_SEPARATOR . $stored, $dir);

                $file->move($dir, $stored);
                try {
                    $fileId = $this->queue()->addFile($jobId, $displayName, $stored, $def->id, $size, $count);
                } catch (Throwable $e) {
                    @unlink($target);

                    throw $e;
                }

                return $this->json([
                    'job_id'      => $jobId,
                    'file'        => [
                        'id'       => $fileId,
                        'name'     => $displayName,
                        'size'     => $size,
                        'format'   => $def->id,
                        'mime'     => $sniff->mime,
                        'category' => $def->category,
                    ],
                    'files_count' => $count + 1,
                    'total_bytes' => $total + $size,
                ], 201);
            });
        });
    }

    /** DELETE /api/jobs/{jobId}/files/{fileId}: hanya file di draft milik pemanggil. */
    public function delete(string $jobId, string $fileId): ResponseInterface
    {
        return $this->guard(function () use ($jobId, $fileId): ResponseInterface {
            $job = $this->ownedJob($jobId);
            if (! $this->isUlid($fileId)) {
                $this->fail('file_not_found', 'File tidak ditemukan.', 404);
            }
            $row = null;
            foreach ($job['files'] as $f) {
                if ($f['id'] === $fileId) {
                    $row = $f;
                }
            }
            if ($row === null) {
                $this->fail('file_not_found', 'File tidak ditemukan.', 404);
            }
            if ($job['state'] !== 'draft') {
                $this->fail('job_not_draft', 'File hanya bisa dihapus sebelum job dijalankan.', 422);
            }

            try {
                $this->queue()->removeFile($jobId, $fileId);
            } catch (\RuntimeException) { // job berpindah state di antara pemeriksaan dan penghapusan
                $this->fail('job_not_draft', 'File hanya bisa dihapus sebelum job dijalankan.', 422);
            }

            $dir = $this->storage()->uploadDir($jobId);
            try {
                $path = $this->storage()->ensureInside($dir . DIRECTORY_SEPARATOR . $row['stored_name'], $dir);
                if (is_file($path)) {
                    @unlink($path);
                }
            } catch (\RuntimeException) {
                // path tidak valid: tidak ada yang dihapus
            }

            return $this->json(['ok' => true]);
        });
    }

    private function incomingFile(): UploadedFile
    {
        $files = $this->request->getFiles();
        $file  = $files['file'] ?? null;

        if (is_array($file)) {
            $this->fail('one_file_per_request', 'Kirim satu file per permintaan.', 400);
        }
        if ($file === null) {
            // post_max_size terlampaui: PHP membuang seluruh body (FILES & POST kosong).
            if ((int) $this->request->getServer('CONTENT_LENGTH') > 0 && $files === [] && $this->request->getPost() === []) {
                $this->fail('file_too_large', 'Ukuran permintaan melebihi batas server.', 413);
            }
            $this->fail('no_file', 'Sertakan file pada field "file".', 400);
        }

        if (! $file->isValid()) {
            $err = $file->getError();
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $this->fail('file_too_large', 'Ukuran file melebihi batas server.', 413);
            }
            if ($err === UPLOAD_ERR_NO_FILE) {
                $this->fail('no_file', 'Sertakan file pada field "file".', 400);
            }
            $this->fail('upload_failed', 'Unggahan gagal. Silakan coba lagi.', 400);
        }

        return $file;
    }

    /** job_id eksplisit (harus draft milik pemanggil) atau draft aktif owner, atau draft baru. */
    private function resolveDraft(): string
    {
        $given = $this->request->getPost('job_id');
        if ($given !== null && $given !== '') {
            $job = $this->ownedJob($given);
            if ($job['state'] !== 'draft') {
                $this->fail('job_not_draft', 'Job sudah dijalankan; mulai job baru untuk menambah file.', 422);
            }
            if ((int) $job['expires_at'] <= time()) {
                $this->fail('job_not_found', 'Job tidak ditemukan.', 404);
            }

            return $job['id'];
        }

        $owner = $this->ownerHash();

        return $this->queue()->findDraft($owner) ?? $this->queue()->createDraft($owner, $this->cfg()->ttlSeconds);
    }

    /** Serialisasi unggahan satu owner dengan advisory lock MySQL (per koneksi, lepas otomatis bila koneksi mati). */
    private function withOwnerLock(callable $fn): ResponseInterface
    {
        /** @var PDO $pdo */
        $pdo  = service('jobDatabase');
        $lock = 'yp_up_' . substr($this->ownerHash(), 0, 40);

        $st = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $st->execute([$lock]);
        if ((int) $st->fetchColumn() !== 1) {
            $this->fail('busy', 'Server sedang sibuk memproses unggahan Anda. Coba lagi sebentar.', 503);
        }

        try {
            return $fn();
        } finally {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
            } catch (Throwable) {
                // koneksi putus: server melepas lock sendiri
            }
        }
    }

    private static function human(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576) . ' MB' : round($bytes / 1024) . ' KB';
    }
}
