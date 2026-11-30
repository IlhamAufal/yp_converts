<?php

declare(strict_types=1);

namespace App\Domain\Core;

/** Deskripsi satu format file. Id dan ekstensi disimpan huruf kecil. */
final readonly class FormatDefinition
{
    public string $id;

    /** @var string[] */
    public array $extensions;

    /**
     * @param string   $id         Id format (mis. "docx").
     * @param string   $name       Nama tampilan.
     * @param string   $category   image, document, spreadsheet, presentation, pdf, text, archive, audio, video.
     * @param string   $mime       MIME type utama.
     * @param string[] $extensions Ekstensi tanpa titik; kosong berarti memakai id.
     */
    public function __construct(
        string $id,
        public string $name,
        public string $category,
        public string $mime,
        array $extensions = [],
    ) {
        $this->id = strtolower($id);

        $normalized = [];
        foreach ($extensions === [] ? [$id] : $extensions as $ext) {
            $normalized[] = strtolower(ltrim($ext, '.'));
        }
        $this->extensions = array_values(array_unique($normalized));
    }
}
