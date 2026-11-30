<?php

declare(strict_types=1);

namespace App\Domain\Core;

interface Converter
{
    /** Identifier unik yang stabil, dipakai pada konfigurasi dan database. */
    public function id(): string;

    /** @return ConversionEdge[] Sisi graf konversi yang didukung engine ini. */
    public function edges(): array;

    /** Status ketersediaan binary, versi terdeteksi, dan alasan jika tidak tersedia. */
    public function status(): EngineStatus;

    /** Batas eksekusi paralel: 0 = tidak dibatasi, 1 = sekuensial / tidak thread-safe. */
    public function maxParallelism(): int;

    /**
     * Menjalankan satu langkah konversi.
     *
     * @param callable(int): void $onProgress Menerima persen 0-100.
     *
     * @return string[] Jalur absolut file hasil langkah ini.
     */
    public function convert(ConversionStep $step, callable $onProgress): array;
}
