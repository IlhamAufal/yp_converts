<?php

declare(strict_types=1);

namespace Tests\Domain\Core\Support;

use App\Domain\Core\ConversionEdge;
use App\Domain\Core\ConversionStep;
use App\Domain\Core\Converter;
use App\Domain\Core\EngineStatus;

/** Converter palsu untuk tes. */
final class FakeConverter implements Converter
{
    /** @param ConversionEdge[] $edges */
    public function __construct(
        private readonly string $id,
        private readonly array $edges,
        private readonly ?string $unavailableReason = null,
    ) {
    }

    /** Bantuan: buat converter dari daftar "from>to" dengan biaya standar. */
    public static function of(string $id, array $pairs, ?string $unavailableReason = null): self
    {
        $edges = [];
        foreach ($pairs as $pair) {
            [$f, $t] = explode('>', $pair);
            $edges[] = new ConversionEdge($f, $t, $id);
        }

        return new self($id, $edges, $unavailableReason);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function edges(): array
    {
        return $this->edges;
    }

    public function status(): EngineStatus
    {
        return $this->unavailableReason === null
            ? EngineStatus::available('1.0')
            : EngineStatus::unavailable($this->unavailableReason);
    }

    public function maxParallelism(): int
    {
        return 0;
    }

    public function convert(ConversionStep $step, callable $onProgress): array
    {
        return [];
    }
}
