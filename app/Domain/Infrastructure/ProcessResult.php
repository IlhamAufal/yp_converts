<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

/** Hasil eksekusi satu proses eksternal. */
final readonly class ProcessResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public bool $timedOut,
        public bool $canceled,
        public int $durationMs,
    ) {
    }

    public function succeeded(): bool
    {
        return $this->exitCode === 0 && ! $this->timedOut && ! $this->canceled;
    }
}
