<?php

declare(strict_types=1);

namespace App\Domain\Core;

/** Sisi graf: satu converter bisa mengubah format `from` menjadi `to` dengan biaya `cost`. */
final readonly class ConversionEdge
{
    /**
     * @param string $from        Id format sumber (huruf kecil, mis. "docx").
     * @param string $to          Id format tujuan.
     * @param string $converterId Id Converter pemilik sisi ini.
     * @param int    $cost        Biaya relatif. Standar 10, lossy atau lambat 15-30.
     * @param bool   $directOnly  Jika true, sisi hanya boleh dipakai sebagai rute satu langkah.
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $converterId,
        public int $cost = 10,
        public bool $directOnly = false,
    ) {
    }
}
