<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use RuntimeException;
use ZipArchive;

/**
 * Deteksi tipe file dari ISI (magic bytes + finfo), bukan dari nama/ekstensi.
 * $claimedExtension hanya dipakai membedakan teks (txt/md/html/svg); tidak pernah meloloskan file berbahaya.
 */
final class FileSniffer
{
    private const HEAD_BYTES = 8192;
    private const TEXT_SCAN_BYTES = 1048576;

    private const DANGEROUS_MIMES = [
        'application/x-php', 'text/x-php', 'application/x-httpd-php',
        'application/x-dosexec', 'application/x-msdownload', 'application/x-executable',
        'application/x-pie-executable', 'application/x-sharedlib', 'application/x-mach-binary',
        'application/x-shellscript', 'text/x-shellscript', 'application/x-sh',
        'application/x-elf', 'application/vnd.microsoft.portable-executable',
    ];

    private const MIMES = [
        'jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'bmp' => 'image/bmp', 'tiff' => 'image/tiff', 'ico' => 'image/vnd.microsoft.icon',
        'pdf' => 'application/pdf', 'zip' => 'application/zip',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        '7z' => 'application/x-7z-compressed', 'gz' => 'application/gzip', 'tar' => 'application/x-tar',
        'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
        'webm' => 'video/webm', 'mkv' => 'video/x-matroska', 'rtf' => 'application/rtf',
        'svg' => 'image/svg+xml', 'html' => 'text/html', 'md' => 'text/markdown', 'txt' => 'text/plain',
    ];

    private const ODF = [
        'application/vnd.oasis.opendocument.text'         => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet'  => 'ods',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
    ];

    public function sniff(string $path, ?string $claimedExtension = null): SniffResult
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('File tidak dapat dibaca: ' . $path);
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException('File tidak dapat dibuka.');
        }
        $head = (string) fread($fh, self::HEAD_BYTES);
        fclose($fh);

        $finfoMime = $this->finfoMime($path);

        // 1. Executable / skrip (berdasarkan isi, abaikan ekstensi)
        $danger = $this->dangerReason($head, $finfoMime);
        if ($danger !== null) {
            return new SniffResult(null, $finfoMime ?? 'application/octet-stream', true, $danger);
        }

        // 2. Format biner dengan signature
        $format = $this->binaryFormat($head, $path);
        if ($format !== null) {
            return new SniffResult($format, self::MIMES[$format] ?? ($finfoMime ?? 'application/octet-stream'));
        }

        // 3. Teks
        if ($head !== '' && ! str_contains($head, "\0") && $this->looksLikeText($head)) {
            $body = (string) file_get_contents($path, false, null, 0, self::TEXT_SCAN_BYTES);
            if (preg_match('/<\?(php|=)/i', $body) === 1) {
                return new SniffResult(null, $finfoMime ?? 'text/plain', true, 'File teks berisi tag PHP.');
            }

            $format = $this->textFormat($body, $claimedExtension);

            return new SniffResult($format, self::MIMES[$format]);
        }

        return new SniffResult(null, $finfoMime ?? 'application/octet-stream');
    }

    private function finfoMime(string $path): ?string
    {
        if (! class_exists(\finfo::class)) {
            return null;
        }
        $f    = new \finfo(FILEINFO_MIME_TYPE);
        $mime = @$f->file($path);

        return is_string($mime) ? $mime : null;
    }

    private function dangerReason(string $head, ?string $mime): ?string
    {
        if (str_starts_with($head, 'MZ')) {
            return 'Executable Windows (PE) terdeteksi.';
        }
        if (str_starts_with($head, "\x7fELF")) {
            return 'Executable ELF terdeteksi.';
        }
        $m4 = substr($head, 0, 4);
        if (in_array($m4, ["\xFE\xED\xFA\xCE", "\xFE\xED\xFA\xCF", "\xCE\xFA\xED\xFE", "\xCF\xFA\xED\xFE", "\xCA\xFE\xBA\xBE"], true)) {
            return 'Executable Mach-O/Java class terdeteksi.';
        }

        // abaikan BOM UTF-8 dan spasi awal untuk pemeriksaan skrip
        $t = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? $head);
        if (str_starts_with($t, '#!')) {
            return 'Skrip (shebang) terdeteksi.';
        }
        if (stripos($t, '<?php') === 0 || str_starts_with($t, '<?=')) {
            return 'Skrip PHP terdeteksi.';
        }
        if ($mime !== null && in_array($mime, self::DANGEROUS_MIMES, true)) {
            return 'Tipe berbahaya terdeteksi: ' . $mime . '.';
        }

        return null;
    }

    private function binaryFormat(string $h, string $path): ?string
    {
        $len = strlen($h);
        $has = static fn (string $sig, int $off = 0): bool => substr($h, $off, strlen($sig)) === $sig;

        return match (true) {
            $has("\xFF\xD8\xFF") => 'jpg',
            $has("\x89PNG\r\n\x1a\n") => 'png',
            $has('GIF87a'), $has('GIF89a') => 'gif',
            $has('RIFF') && $has('WEBP', 8) => 'webp',
            $has('RIFF') && $has('WAVE', 8) => 'wav',
            $has("II*\0"), $has("MM\0*") => 'tiff',
            $has("\0\0\x01\0") && $len >= 6 && ord($h[4]) > 0 => 'ico',
            $has('BM') && $len >= 14 && substr($h, 6, 4) === "\0\0\0\0" => 'bmp',
            strpos(substr($h, 0, 1024), '%PDF-') !== false => 'pdf',
            $has("7z\xBC\xAF\x27\x1C") => '7z',
            $has("\x1f\x8b") => 'gz',
            $has('ustar', 257) => 'tar',
            $has('OggS') => 'ogg',
            $has('ID3'), ($len >= 2 && ord($h[0]) === 0xFF && (ord($h[1]) & 0xE0) === 0xE0) => 'mp3',
            $has('ftyp', 4) => 'mp4',
            $has("\x1A\x45\xDF\xA3") => str_contains(substr($h, 0, 64), 'webm') ? 'webm' : 'mkv',
            $has('{\rtf') => 'rtf',
            $has("PK\x03\x04"), $has("PK\x05\x06") => $this->zipFormat($path),
            default => null,
        };
    }

    /** Bedakan OOXML/ODF dari zip biasa lewat isi arsip. */
    private function zipFormat(string $path): string
    {
        if (! class_exists(ZipArchive::class)) {
            return 'zip';
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return 'zip';
        }

        try {
            $mt = $zip->getFromName('mimetype');
            if (is_string($mt) && isset(self::ODF[trim($mt)])) {
                return self::ODF[trim($mt)];
            }

            if ($zip->locateName('[Content_Types].xml') !== false) {
                $n = min($zip->numFiles, 5000);
                for ($i = 0; $i < $n; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if (str_starts_with($name, 'word/')) {
                        return 'docx';
                    }
                    if (str_starts_with($name, 'xl/')) {
                        return 'xlsx';
                    }
                    if (str_starts_with($name, 'ppt/')) {
                        return 'pptx';
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return 'zip';
    }

    private function looksLikeText(string $head): bool
    {
        // Tolak bila banyak byte kontrol non-teks.
        $bad = preg_match_all('/[\x00-\x08\x0E-\x1A\x1C-\x1F]/', $head);

        return $bad === 0 || $bad / strlen($head) < 0.01;
    }

    private function textFormat(string $body, ?string $ext): string
    {
        $ext = $ext !== null ? strtolower(ltrim($ext, '.')) : null;
        $s   = ltrim(substr($body, 0, 2048));

        $top = substr($body, 0, 4096);
        if (preg_match('/<svg[\s>]/i', $top) === 1 && preg_match('/<html[\s>]/i', $top) !== 1) {
            return 'svg';
        }
        if (preg_match('/^(<!doctype\s+html|<html[\s>])/i', $s) === 1 || ($ext === 'html' || $ext === 'htm')) {
            return 'html';
        }
        if ($ext === 'md' || $ext === 'markdown') {
            return 'md';
        }

        return 'txt';
    }
}
