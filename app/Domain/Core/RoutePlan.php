<?php

declare(strict_types=1);

namespace App\Domain\Core;

/** Rute konversi: urutan sisi dari format sumber ke tujuan. */
final readonly class RoutePlan
{
    /**
     * @param ConversionEdge[] $edges
     */
    public function __construct(
        public array $edges,
        public int $totalCost,
    ) {
    }

    public function stepCount(): int
    {
        return count($this->edges);
    }
}
