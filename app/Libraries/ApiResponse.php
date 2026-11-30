<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\ResponseInterface;

/** Pembentuk respons JSON error yang seragam (tanpa path server / stack trace). */
final class ApiResponse
{
    /** @param array<string,string> $headers */
    public static function error(ResponseInterface $response, string $code, string $message, int $status, array $headers = []): ResponseInterface
    {
        foreach ($headers as $name => $value) {
            $response->setHeader($name, $value);
        }

        return $response
            ->setStatusCode($status)
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON(['error' => ['code' => $code, 'message' => $message]]);
    }

    /** True untuk path (relatif baseURL) yang diawali api/. */
    public static function isApiPath(string $path): bool
    {
        $path = trim($path, '/');

        return $path === 'api' || str_starts_with($path, 'api/');
    }
}
