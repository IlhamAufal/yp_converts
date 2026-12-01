<?php

namespace App\Controllers\Api;

use App\Libraries\PublicText;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

class Status extends BaseApiController
{
    /** Kunci engine di Config\Engines untuk tiap id converter. */
    private const ENGINE_KEYS = ['imagemagick' => 'magick', 'libreoffice' => 'soffice', 'ghostscript' => 'gs'];

    public function index(): ResponseInterface
    {
        return $this->guard(function (): ResponseInterface {
            $engines = [];
            $ready   = false;
            foreach (Services::converters() as $converter) {
                $st    = $converter->status();
                $ready = $ready || $st->available;

                $engines[] = [
                    'key'       => self::ENGINE_KEYS[$converter->id()] ?? $converter->id(),
                    'converter' => $converter->id(),
                    'available' => $st->available,
                    'version'   => $st->version,
                    'reason'    => PublicText::scrub($st->reason),
                ];
            }

            return $this->json(['ready' => $ready, 'engines' => $engines]);
        });
    }

    public function notFound(): ResponseInterface
    {
        return $this->guard(fn (): ResponseInterface => $this->failNotFound());
    }

    private function failNotFound(): never
    {
        $this->fail('not_found', 'Endpoint tidak ditemukan.', 404);
    }
}
