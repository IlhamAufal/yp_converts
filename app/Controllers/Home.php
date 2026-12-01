<?php

namespace App\Controllers;

use Config\Services;

class Home extends BaseController
{
    public function index(): string
    {
        return view('home', ['tools' => $this->availableTools()]);
    }

    /**
     * Alat di beranda yang engine-nya terpasang. Alat tanpa engine tidak ditampilkan.
     *
     * @return array<string, bool>
     */
    private function availableTools(): array
    {
        $ok = [];
        foreach (Services::converters() as $converter) {
            $ok[$converter->id()] = $converter->status()->available;
        }
        $has = static fn (string $id): bool => $ok[$id] ?? false;

        $tools = [
            'office_pdf'   => $has('libreoffice'),
            'pdf_image'    => $has('ghostscript'),
            'pdf_docx'     => $has('pdf2docx') || $has('ghostscript'),
            'image'        => $has('imagemagick') || $has('gd'),
            'merge_pdf'    => service('pdfMergeTool')->status()->available,
            'markdown_pdf' => $has('pandoc') && $has('libreoffice'),
            'archive'      => extension_loaded('zip'),
            'media'        => false, // FFmpeg belum didukung
        ];
        $tools['document'] = $tools['office_pdf'] || $tools['pdf_image'] || $tools['pdf_docx']
            || $tools['merge_pdf'] || $tools['markdown_pdf'];

        return $tools;
    }
}
