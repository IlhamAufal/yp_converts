<?php

declare(strict_types=1);

namespace App\Libraries;

/** Membersihkan teks dari domain/engine sebelum dikirim ke publik: tidak boleh memuat path server. */
final class PublicText
{
    public static function scrub(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        foreach (array_filter([defined('ROOTPATH') ? ROOTPATH : null, defined('WRITEPATH') ? WRITEPATH : null]) as $root) {
            $root = rtrim($root, '/\\');
            $text = str_ireplace([$root, str_replace('\\', '/', $root)], 'server', $text);
        }

        // Path Windows (sampai akhir baris, karena bisa memuat spasi) dan path Unix absolut.
        $text = (string) preg_replace('~[A-Za-z]:[\\\\/][^\r\n]*~', 'server', $text);
        $text = (string) preg_replace('~(?<![\w.])/(?:[\w.@+-]+/)+[\w.@+-]*~', 'server', $text);

        return $text;
    }
}
