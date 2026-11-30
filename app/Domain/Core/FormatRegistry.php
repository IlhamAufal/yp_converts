<?php

declare(strict_types=1);

namespace App\Domain\Core;

use InvalidArgumentException;

/** Daftar format yang dikenal aplikasi. */
final class FormatRegistry
{
    /** @var array<string, FormatDefinition> */
    private array $formats = [];

    /** @var array<string, string> ekstensi => id format */
    private array $extensionMap = [];

    public function register(FormatDefinition $format): void
    {
        if (isset($this->formats[$format->id])) {
            throw new InvalidArgumentException("Format sudah terdaftar: {$format->id}");
        }

        $this->formats[$format->id] = $format;
        foreach ($format->extensions as $ext) {
            // Ekstensi pertama yang mendaftar menang.
            $this->extensionMap[$ext] ??= $format->id;
        }
    }

    public function get(string $id): ?FormatDefinition
    {
        return $this->formats[strtolower($id)] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->formats[strtolower($id)]);
    }

    /** Cari format dari ekstensi (dengan atau tanpa titik). */
    public function byExtension(string $ext): ?FormatDefinition
    {
        $id = $this->extensionMap[strtolower(ltrim($ext, '.'))] ?? null;

        return $id === null ? null : $this->formats[$id];
    }

    /** @return array<string, FormatDefinition> */
    public function all(): array
    {
        return $this->formats;
    }

    /** @return FormatDefinition[] */
    public function byCategory(string $category): array
    {
        $category = strtolower($category);

        return array_values(array_filter(
            $this->formats,
            static fn (FormatDefinition $f): bool => $f->category === $category,
        ));
    }

    /** Registry berisi format v1. */
    public static function default(): self
    {
        $r = new self();

        $defs = [
            ['jpg', 'JPEG', 'image', 'image/jpeg', ['jpg', 'jpeg']],
            ['png', 'PNG', 'image', 'image/png'],
            ['webp', 'WebP', 'image', 'image/webp'],
            ['gif', 'GIF', 'image', 'image/gif'],
            ['bmp', 'BMP', 'image', 'image/bmp'],
            ['tiff', 'TIFF', 'image', 'image/tiff', ['tiff', 'tif']],
            ['ico', 'ICO', 'image', 'image/vnd.microsoft.icon'],
            ['svg', 'SVG', 'image', 'image/svg+xml'],
            ['docx', 'Word (DOCX)', 'document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            ['doc', 'Word (DOC)', 'document', 'application/msword'],
            ['xlsx', 'Excel (XLSX)', 'spreadsheet', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            ['xls', 'Excel (XLS)', 'spreadsheet', 'application/vnd.ms-excel'],
            ['pptx', 'PowerPoint (PPTX)', 'presentation', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            ['ppt', 'PowerPoint (PPT)', 'presentation', 'application/vnd.ms-powerpoint'],
            ['odt', 'OpenDocument Text', 'document', 'application/vnd.oasis.opendocument.text'],
            ['ods', 'OpenDocument Spreadsheet', 'spreadsheet', 'application/vnd.oasis.opendocument.spreadsheet'],
            ['odp', 'OpenDocument Presentation', 'presentation', 'application/vnd.oasis.opendocument.presentation'],
            ['rtf', 'RTF', 'document', 'application/rtf'],
            ['pdf', 'PDF', 'pdf', 'application/pdf'],
            ['txt', 'Teks', 'text', 'text/plain'],
            ['md', 'Markdown', 'text', 'text/markdown', ['md', 'markdown']],
            ['html', 'HTML', 'text', 'text/html', ['html', 'htm']],
            ['zip', 'ZIP', 'archive', 'application/zip'],
            ['7z', '7-Zip', 'archive', 'application/x-7z-compressed'],
            ['tar', 'TAR', 'archive', 'application/x-tar'],
            ['gz', 'GZip', 'archive', 'application/gzip'],
            ['mp4', 'MP4', 'video', 'video/mp4'],
            ['webm', 'WebM', 'video', 'video/webm'],
            ['mp3', 'MP3', 'audio', 'audio/mpeg'],
            ['wav', 'WAV', 'audio', 'audio/wav'],
            ['ogg', 'OGG', 'audio', 'audio/ogg'],
        ];

        foreach ($defs as $d) {
            $r->register(new FormatDefinition($d[0], $d[1], $d[2], $d[3], $d[4] ?? []));
        }

        return $r;
    }
}
