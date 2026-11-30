<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

/** Hasil deteksi tipe file berdasarkan isi. */
final readonly class SniffResult
{
    public function __construct(
        public ?string $format,
        public string $mime,
        public bool $dangerous = false,
        public ?string $reason = null,
    ) {
    }
}
