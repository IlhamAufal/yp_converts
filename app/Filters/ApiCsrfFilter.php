<?php

namespace App\Filters;

use App\Libraries\ApiResponse;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Security\Exceptions\SecurityException;

/**
 * CSRF untuk /api/*: POST/PUT/PATCH/DELETE wajib header X-CSRF-TOKEN (Security::verify melewati GET/HEAD).
 * Gagal = JSON 403 `csrf_failed` (bukan redirect / halaman HTML).
 */
class ApiCsrfFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest || ! ApiResponse::isApiPath($request->getPath())) {
            return null;
        }

        try {
            service('security')->verify($request);
        } catch (SecurityException) {
            return ApiResponse::error(
                service('response'),
                'csrf_failed',
                'Sesi keamanan tidak valid atau kedaluwarsa. Muat ulang halaman lalu coba lagi.',
                403,
            );
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
