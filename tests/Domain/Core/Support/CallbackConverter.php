<?php

declare(strict_types=1);

namespace Tests\Domain\Core\Support;

use App\Domain\Core\ConversionEdge;
use App\Domain\Core\ConversionStep;
use App\Domain\Core\Converter;
use App\Domain\Core\EngineStatus;
use Closure;

/** Converter palsu: perilaku diatur lewat closure. Default: salin input ke <outputDir>/<nama>.<to>. */
final class CallbackConverter implements Converter
{
    public int $calls = 0;

    /** @param (Closure(ConversionStep, callable): array<int, string>)|null $handler */
    public function __construct(
        private readonly string $id,
        private readonly int $parallelism = 0,
        private readonly ?Closure $handler = null,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function edges(): array
    {
        return [new ConversionEdge('a', 'b', $this->id)];
    }

    public function status(): EngineStatus
    {
        return EngineStatus::available('1.0');
    }

    public function maxParallelism(): int
    {
        return $this->parallelism;
    }

    public function convert(ConversionStep $step, callable $onProgress): array
    {
        $this->calls++;
        if ($this->handler !== null) {
            return ($this->handler)($step, $onProgress);
        }
        $onProgress(50);
        $out = $step->outputDir . DIRECTORY_SEPARATOR . 'result.' . $step->to;
        copy($step->inputPath, $out);
        $onProgress(100);

        return [$out];
    }
}
