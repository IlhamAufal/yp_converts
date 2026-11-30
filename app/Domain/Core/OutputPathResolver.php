<?php

declare(strict_types=1);

namespace App\Domain\Core;

/** Menentukan nama file hasil yang aman dan tidak bentrok. */
final class OutputPathResolver
{
    private const MAX_BASENAME = 120;
    private const RESERVED     = '/^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i';

    /**
     * Mengembalikan NAMA file (bukan path) hasil konversi.
     *
     * @param array<string, bool> $taken Nama (huruf kecil) yang sudah dipakai dalam job; diperbarui.
     */
    public function resolve(string $outDir, string $originalName, string $targetExt, array &$taken = []): string
    {
        $ext = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $targetExt));

        $name = $this->lastSegment($originalName);
        $dot  = strrpos($name, '.');
        if ($dot !== false && $dot > 0) {
            $name = substr($name, 0, $dot);
        }

        $base = $this->sanitize($name, self::MAX_BASENAME);
        if (preg_match(self::RESERVED, $base) === 1) {
            $base = '_' . $base;
        }

        $suffix = $ext === '' ? '' : '.' . $ext;
        $n      = 1;
        do {
            $label     = $n === 1 ? $base : "{$base} ({$n})";
            $candidate = $label . $suffix;
            $key       = strtolower($candidate);
            $n++;
        } while (isset($taken[$key]) || file_exists(rtrim($outDir, '/\\') . DIRECTORY_SEPARATOR . $candidate));

        $taken[$key] = true;

        return $candidate;
    }

    /** Nama tampilan aman (ekstensi dipertahankan). */
    public function safeDisplayName(string $name): string
    {
        return $this->sanitize($this->lastSegment($name), 255);
    }

    private function lastSegment(string $name): string
    {
        $parts = preg_split('#[\\\\/]#', $name);

        return (string) end($parts);
    }

    private function sanitize(string $name, int $max): string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            $name = (string) preg_replace('/[^\x20-\x7E]/', '_', $name);
        }

        // Karakter kontrol dan karakter ilegal Windows.
        $name = (string) preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]/u', '', $name);
        // Urutan "..".
        $name = str_replace('..', '', $name);
        // Awalan "-" atau "." dan akhiran titik atau spasi.
        $name = trim($name);
        $name = ltrim($name, "-. \t");
        $name = rtrim($name, '. ');

        if (mb_strlen($name) > $max) {
            $name = rtrim(mb_substr($name, 0, $max), '. ');
        }

        return $name === '' ? 'file' : $name;
    }
}
