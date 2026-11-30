<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/** Format yang ditampilkan di UI (v1; audio/video menunggu v1.1). */
class Formats extends BaseConfig
{
    /** @var list<string> */
    public array $enabled = [
        // Gambar
        'jpg', 'png', 'webp', 'gif', 'bmp', 'tiff', 'ico', 'svg',
        // Dokumen Office
        'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'odt', 'ods', 'odp', 'rtf',
        // Teks & markup
        'pdf', 'txt', 'md', 'html',
        // Arsip
        'zip', '7z', 'tar', 'gz',
    ];
}
