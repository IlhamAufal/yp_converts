<?php

namespace App\Filters;

use App\Libraries\ApiResponse;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Header keamanan dasar untuk halaman dan API. Untuk /api/* juga menyertakan token CSRF terkini
 * di header X-CSRF-TOKEN supaya frontend selalu bisa menyegarkan token (mis. setelah cookie CSRF kedaluwarsa).
 */
class SecurityHeadersFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        $response->setHeader('X-Frame-Options', 'DENY');
        $response->setHeader('Referrer-Policy', 'same-origin');

        if ($request instanceof IncomingRequest) {
            // Instansiasi security di sini juga memastikan cookie CSRF terkirim pada GET pertama.
            $hash = service('security')->getHash();
            if (ApiResponse::isApiPath($request->getPath()) && $hash !== null) {
                $response->setHeader(config('Security')->headerName, $hash);
            }
        }

        return null;
    }
}
