<?php

declare(strict_types=1);

namespace App\Libraries;

use RuntimeException;

/**
 * Identitas anonim pemanggil (aplikasi publik, tanpa akun).
 *
 * Cookie `owner_token` = 32 hex dari random_bytes(16). Di database HANYA hash SHA-256 token
 * yang disimpan (jobs.owner_token), sehingga kebocoran DB tidak memberi kendali atas sesi aktif.
 * Dibagikan lewat service `ownerContext` dan diisi oleh OwnerTokenFilter.
 */
final class OwnerContext
{
    public const COOKIE = 'owner_token';

    private ?string $token = null;

    public static function isValidToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[0-9a-f]{32}$/', $token) === 1;
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    public function set(string $token): void
    {
        if (! self::isValidToken($token)) {
            throw new RuntimeException('Format owner token tidak valid.');
        }
        $this->token = $token;
    }

    public function has(): bool
    {
        return $this->token !== null;
    }

    /** Nilai yang disimpan di DB (jobs.owner_token). */
    public function hash(): string
    {
        if ($this->token === null) {
            throw new RuntimeException('Owner token belum ditetapkan (OwnerTokenFilter tidak berjalan).');
        }

        return self::hashOf($this->token);
    }
}
