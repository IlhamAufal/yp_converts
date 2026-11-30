<?php

namespace App\Filters;

use App\Libraries\ApiResponse;
use App\Libraries\OwnerContext;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * Pembatas laju untuk /api/*, token bucket (Services::throttler), terpisah per IP dan per owner_token.
 *
 * Bucket:
 *  - upload : POST /api/upload
 *  - job    : POST /api/jobs
 *  - read   : semua request /api/* lain (GET status/targets/download, DELETE)
 *
 * IP memakai $request->getIPAddress(). Di belakang reverse proxy WAJIB mengisi
 * Config\App::$proxyIPs (mis. ['10.0.0.5' => 'X-Forwarded-For']); bila kosong, header
 * X-Forwarded-For diabaikan (aman dari spoofing) tetapi semua pengunjung tampak berasal dari IP proxy
 * sehingga batas per IP menjadi batas global. Batas per owner_token tetap berlaku, namun owner
 * bisa dibuang dengan menghapus cookie, jadi batas IP adalah pagar utama.
 */
class ApiThrottleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest || ! ApiResponse::isApiPath($request->getPath())) {
            return null;
        }

        $cfg    = config('ConverterApp');
        $path   = trim($request->getPath(), '/');
        $method = strtoupper($request->getMethod());

        if ($method === 'POST' && $path === 'api/upload') {
            [$bucket, $limit] = ['upload', $cfg->uploadLimitPerMinute];
        } elseif ($method === 'POST' && $path === 'api/jobs') {
            [$bucket, $limit] = ['job', $cfg->jobCreateLimitPerMinute];
        } else {
            [$bucket, $limit] = ['read', $cfg->readLimitPerMinute];
        }

        $throttler = Services::throttler();
        $subjects  = ['ip' => $request->getIPAddress()];
        /** @var OwnerContext $owner */
        $owner = service('ownerContext');
        if ($owner->has()) {
            $subjects['own'] = $owner->hash();
        }

        foreach ($subjects as $kind => $value) {
            $key = sprintf('%s_%s_%s_%s', $cfg->throttlePrefix, $bucket, $kind, md5($value));
            if (! $throttler->check($key, max(1, $limit), 60)) {
                $retry = max(1, $throttler->getTokenTime());

                return ApiResponse::error(
                    service('response'),
                    'rate_limited',
                    'Terlalu banyak permintaan. Coba lagi dalam beberapa detik.',
                    429,
                    ['Retry-After' => (string) $retry],
                );
            }
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
