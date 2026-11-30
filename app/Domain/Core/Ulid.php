<?php

declare(strict_types=1);

namespace App\Domain\Core;

/**
 * Generator ULID kecil: 48-bit waktu (ms) + 80-bit acak, Crockford base32, 26 karakter.
 */
final class Ulid
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function generate(?int $millis = null): string
    {
        $millis ??= (int) floor(microtime(true) * 1000);

        $time = '';
        for ($i = 0; $i < 10; $i++) {
            $time = self::ALPHABET[$millis & 31] . $time;
            $millis >>= 5;
        }

        $bytes = random_bytes(10);
        $bits  = '';
        foreach (str_split($bytes) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }
        $rand = '';
        foreach (str_split($bits, 5) as $chunk) {
            $rand .= self::ALPHABET[bindec($chunk)];
        }

        return $time . $rand;
    }
}
