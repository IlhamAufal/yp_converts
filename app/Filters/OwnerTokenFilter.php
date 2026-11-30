<?php

namespace App\Filters;

use App\Libraries\OwnerContext;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Menjamin setiap pengunjung punya cookie `owner_token` valid (32 hex).
 * Cookie hilang / tidak valid diganti baru (bukan error). HttpOnly, SameSite=Lax,
 * Secure otomatis bila request HTTPS, berlaku 30 hari (ConverterApp::$ownerCookieSeconds).
 */
class OwnerTokenFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }

        /** @var OwnerContext $owner */
        $owner = service('ownerContext');
        $token = $request->getCookie(OwnerContext::COOKIE);

        if (! OwnerContext::isValidToken($token)) {
            $token = OwnerContext::generateToken();

            service('response')->setCookie([
                'name'     => OwnerContext::COOKIE,
                'value'    => $token,
                'expire'   => config('ConverterApp')->ownerCookieSeconds,
                'path'     => '/',
                'domain'   => '',
                'prefix'   => '',
                'secure'   => $request->isSecure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        $owner->set((string) $token);

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
