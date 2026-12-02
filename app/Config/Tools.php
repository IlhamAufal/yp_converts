<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Daftar kartu alat di beranda (satu-satunya sumber). Urutan = urutan tampil.
 * Kartu hanya tampil bila `Home::availableTools()` mengembalikan true untuk `id`-nya.
 *
 * Kunci: id, group (document|image|archive), tier (primary|secondary), cat (kelas warna kategori),
 * icon, name, desc, formats (opsional), mode (convert|merge_pdf|archive), prefer (format tujuan yang disarankan),
 * accept (filter file picker), flag (null | 'hidden' = label "Segera hadir" disembunyikan JS | 'soon' = tidak aktif).
 */
class Tools extends BaseConfig
{
    /** @var list<array<string, mixed>> */
    public array $items = [
        [
            'id' => 'office_pdf', 'group' => 'document', 'tier' => 'primary', 'cat' => 'cat-pdf', 'icon' => 'pdf',
            'name' => 'Office ke PDF', 'desc' => 'Ubah dokumen Word, Excel, dan PowerPoint menjadi PDF siap cetak.',
            'formats' => 'DOCX · XLSX · PPTX · ODT · RTF', 'mode' => 'convert', 'prefer' => 'pdf',
            'accept' => '.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp,.rtf,.txt,.html', 'flag' => null,
        ],
        [
            'id' => 'image', 'group' => 'image', 'tier' => 'primary', 'cat' => 'cat-image', 'icon' => 'image',
            'name' => 'Konversi Gambar', 'desc' => 'Ubah JPG, PNG, WEBP, SVG, dan ICO antar format dengan cepat.',
            'formats' => 'JPG · PNG · WEBP · SVG · ICO', 'mode' => 'convert', 'prefer' => null,
            'accept' => 'image/*,.svg,.ico,.bmp,.tif,.tiff,.webp', 'flag' => null,
        ],
        [
            'id' => 'pdf_image', 'group' => 'document', 'tier' => 'secondary', 'cat' => 'cat-doc', 'icon' => 'pdf-img',
            'name' => 'PDF ke Gambar', 'desc' => 'Ekstrak halaman PDF ke PNG/JPG.',
            'formats' => null, 'mode' => 'convert', 'prefer' => 'png', 'accept' => '.pdf,application/pdf', 'flag' => null,
        ],
        [
            'id' => 'pdf_docx', 'group' => 'document', 'tier' => 'secondary', 'cat' => 'cat-doc', 'icon' => 'doc',
            'name' => 'PDF ke DOCX', 'desc' => 'Ubah PDF jadi dokumen Word — teks, tabel, dan gambar ikut terbawa.',
            'formats' => null, 'mode' => 'convert', 'prefer' => 'docx', 'accept' => '.pdf,application/pdf', 'flag' => null,
        ],
        [
            'id' => 'merge_pdf', 'group' => 'document', 'tier' => 'secondary', 'cat' => 'cat-pdf', 'icon' => 'merge',
            'name' => 'Gabung PDF', 'desc' => 'Satukan beberapa PDF sesuai urutan.',
            'formats' => null, 'mode' => 'merge_pdf', 'prefer' => null, 'accept' => '.pdf,application/pdf', 'flag' => 'hidden',
        ],
        [
            'id' => 'markdown_pdf', 'group' => 'document', 'tier' => 'secondary', 'cat' => 'cat-doc', 'icon' => 'doc',
            'name' => 'Markdown ke PDF', 'desc' => 'Render dokumen MD rapi siap cetak.',
            'formats' => null, 'mode' => 'convert', 'prefer' => 'pdf', 'accept' => '.md,.markdown,.txt,text/markdown,text/plain', 'flag' => null,
        ],
        [
            'id' => 'archive', 'group' => 'archive', 'tier' => 'secondary', 'cat' => 'cat-archive', 'icon' => 'archive',
            'name' => 'Buat Arsip ZIP', 'desc' => 'Satukan banyak file ke format ZIP.',
            'formats' => null, 'mode' => 'archive', 'prefer' => null, 'accept' => null, 'flag' => 'hidden',
        ],
        [
            'id' => 'media', 'group' => 'archive', 'tier' => 'secondary', 'cat' => 'cat-archive', 'icon' => 'media',
            'name' => 'Audio & Video', 'desc' => 'Ubah MP4, MP3, WAV (v1.1).',
            'formats' => null, 'mode' => null, 'prefer' => null, 'accept' => null, 'flag' => 'soon',
        ],
    ];
}
