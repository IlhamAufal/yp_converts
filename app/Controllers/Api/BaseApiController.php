<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Domain\Core\FormatRegistry;
use App\Domain\Core\JobQueue;
use App\Domain\Core\RoutePlanner;
use App\Domain\Infrastructure\StorageManager;
use App\Libraries\ApiException;
use App\Libraries\ApiResponse;
use App\Libraries\OwnerContext;
use CodeIgniter\HTTP\ResponseInterface;
use Config\ConverterApp;
use Throwable;

/**
 * Dasar semua controller /api: respons JSON seragam, pemetaan ApiException ke error kontrak,
 * dan jaring pengaman 500 yang tidak membocorkan detail (detail hanya masuk log).
 */
abstract class BaseApiController extends BaseController
{
    private const ULID_RE = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    /** Jalankan aksi; ApiException -> error kontrak, Throwable lain -> 500 internal_error. */
    protected function guard(callable $action): ResponseInterface
    {
        try {
            return $action();
        } catch (ApiException $e) {
            return ApiResponse::error($this->response, $e->errorCode, $e->getMessage(), $e->status, $e->headers);
        } catch (Throwable $e) {
            log_message('error', '[api] {class}: {message} @ {file}:{line}', [
                'class'   => $e::class,
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            return ApiResponse::error($this->response, 'internal_error', 'Terjadi kesalahan di server. Silakan coba lagi.', 500);
        }
    }

    /** @param array<string,mixed> $data */
    protected function json(array $data, int $status = 200): ResponseInterface
    {
        return $this->response
            ->setStatusCode($status)
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($data);
    }

    protected function fail(string $code, string $message, int $status): never
    {
        throw new ApiException($code, $message, $status);
    }

    protected function ownerHash(): string
    {
        /** @var OwnerContext $o */
        $o = service('ownerContext');

        return $o->hash();
    }

    protected function queue(): JobQueue
    {
        return service('jobQueue');
    }

    protected function storage(): StorageManager
    {
        return service('storageManager');
    }

    protected function planner(): RoutePlanner
    {
        return service('routePlanner');
    }

    protected function registry(): FormatRegistry
    {
        return service('formatRegistry');
    }

    protected function cfg(): ConverterApp
    {
        return config(ConverterApp::class);
    }

    protected function isUlid(mixed $id): bool
    {
        return is_string($id) && preg_match(self::ULID_RE, $id) === 1;
    }

    /**
     * Job milik pemanggil. Bukan milik / tidak ada / ID tidak valid -> 404 yang sama
     * (tidak membedakan, supaya keberadaan job orang lain tidak bocor).
     *
     * @return array<string,mixed>
     */
    protected function ownedJob(mixed $jobId): array
    {
        if (! $this->isUlid($jobId)) {
            $this->fail('job_not_found', 'Job tidak ditemukan.', 404);
        }
        $job = $this->queue()->getJobForOwner((string) $jobId, $this->ownerHash());
        if ($job === null) {
            $this->fail('job_not_found', 'Job tidak ditemukan.', 404);
        }

        return $job;
    }

    /** Body JSON berupa objek; selain itu 400. @return array<string,mixed> */
    protected function jsonBody(): array
    {
        $raw = (string) $this->request->getBody();
        if ($raw === '' || strlen($raw) > 65536) {
            $this->fail('invalid_json', 'Body permintaan harus berupa JSON yang valid.', 400);
        }
        $data = json_decode($raw, true);
        if (! is_array($data) || array_is_list($data)) {
            $this->fail('invalid_json', 'Body permintaan harus berupa JSON yang valid.', 400);
        }

        return $data;
    }
}
