<?php

declare(strict_types=1);

namespace App\Domain\Core;

final readonly class EngineStatus
{
    private function __construct(
        public bool $available,
        public ?string $version,
        public ?string $reason,
    ) {
    }

    public static function available(?string $version = null): self
    {
        return new self(true, $version, null);
    }

    public static function unavailable(string $reason): self
    {
        return new self(false, null, $reason);
    }
}
