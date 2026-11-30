<?php

declare(strict_types=1);

namespace App\Domain\Core;

/** Satu langkah konversi yang diberikan ke Converter::convert(). */
final readonly class ConversionStep
{
    /**
     * @param string               $converterId Id Converter yang menjalankan langkah ini.
     * @param string               $from        Id format sumber.
     * @param string               $to          Id format tujuan.
     * @param string               $inputPath   Jalur absolut file input (tidak boleh diubah).
     * @param string               $outputDir   Jalur absolut folder tempat hasil ditulis.
     * @param string               $workDir     Jalur absolut folder kerja sementara milik job.
     * @param array<string, mixed> $options     Opsi tambahan (mis. kualitas, urutan merge).
     * @param (\Closure(): bool)|null $isCanceled Dicek converter saat menjalankan proses; true = hentikan.
     */
    public function __construct(
        public string $converterId,
        public string $from,
        public string $to,
        public string $inputPath,
        public string $outputDir,
        public string $workDir,
        public array $options = [],
        public ?\Closure $isCanceled = null,
    ) {
    }
}
