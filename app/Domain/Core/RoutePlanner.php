<?php

declare(strict_types=1);

namespace App\Domain\Core;

/** Mencari rute konversi termurah di graf format. */
final class RoutePlanner
{
    public const MAX_STEPS = 3;

    /** @var array<string, Converter> */
    private array $converters = [];

    /** @var array<string, list<ConversionEdge>> from => sisi keluar */
    private array $outgoing = [];

    /** @var array<string, int> converterId => peringkat prioritas */
    private array $rank;

    /** @var array<string, bool> converterId => tersedia (cache per instance) */
    private array $availability = [];

    /**
     * @param Converter[]  $converters
     * @param list<string> $priority   Id converter; indeks kecil = prioritas tinggi.
     */
    public function __construct(array $converters, array $priority = [])
    {
        $this->rank = array_flip(array_values($priority));

        foreach ($converters as $converter) {
            $this->converters[$converter->id()] = $converter;
            foreach ($converter->edges() as $edge) {
                $this->outgoing[strtolower($edge->from)][] = $edge;
            }
        }
    }

    public function plan(string $from, string $to): ?RoutePlan
    {
        $from = strtolower($from);
        $to   = strtolower($to);

        if ($from === $to) {
            return null;
        }

        return $this->reachableTargets($from)[$to] ?? null;
    }

    /**
     * Semua format tujuan yang punya rute dari $from.
     *
     * @return array<string, RoutePlan>
     */
    public function reachableTargets(string $from): array
    {
        $from = strtolower($from);

        /** @var array<string, array{0: RoutePlan, 1: list<int>}> $best */
        $best = [];
        $this->walk($from, [], 0, [$from => true], $best, $from);

        $result = [];
        foreach ($best as $format => [$plan]) {
            $result[$format] = $plan;
        }
        ksort($result);

        return $result;
    }

    /**
     * Irisan format tujuan dari semua sumber.
     *
     * @param string[] $sourceFormats
     *
     * @return array<string, list<RoutePlan>> format => rute per sumber (urutan sama dengan input)
     */
    public function commonTargets(array $sourceFormats): array
    {
        $sourceFormats = array_values($sourceFormats);
        if ($sourceFormats === []) {
            return [];
        }

        $common = null;
        $perSource = [];
        foreach ($sourceFormats as $i => $source) {
            $perSource[$i] = $this->reachableTargets($source);
            $keys          = array_keys($perSource[$i]);
            $common        = $common === null ? $keys : array_values(array_intersect($common, $keys));
        }

        $result = [];
        foreach ($common ?? [] as $format) {
            $plans = [];
            foreach ($perSource as $targets) {
                $plans[] = $targets[$format];
            }
            $result[$format] = $plans;
        }

        return $result;
    }

    /** True bila semua converter di rute tersedia. */
    public function isRouteAvailable(RoutePlan $plan): bool
    {
        return $this->unavailableReason($plan) === null;
    }

    /** Alasan converter pertama yang tidak tersedia, atau null bila semua tersedia. */
    public function unavailableReason(RoutePlan $plan): ?string
    {
        foreach ($plan->edges as $edge) {
            $converter = $this->converters[$edge->converterId] ?? null;
            if ($converter === null) {
                return "Converter tidak dikenal: {$edge->converterId}";
            }

            $status = $converter->status();
            if (! $status->available) {
                return "{$edge->converterId}: " . ($status->reason ?? 'tidak tersedia');
            }
        }

        return null;
    }

    /**
     * Penelusuran semua jalur sederhana sampai MAX_STEPS; simpan yang terbaik per tujuan.
     * Urutan: biaya, jumlah langkah, lalu peringkat prioritas converter per langkah.
     *
     * @param ConversionEdge[]                                       $path
     * @param array<string, bool>                                    $visited
     * @param array<string, array{0: RoutePlan, 1: list<int>}>       $best
     */
    private function walk(string $node, array $path, int $cost, array $visited, array &$best, string $origin): void
    {
        if (count($path) >= self::MAX_STEPS) {
            return;
        }

        foreach ($this->outgoing[$node] ?? [] as $edge) {
            $next = strtolower($edge->to);
            if (isset($visited[$next])) {
                continue;
            }
            // Sisi directOnly hanya sah sebagai rute satu langkah.
            if ($edge->directOnly && $path !== []) {
                continue;
            }

            $newPath = [...$path, $edge];
            $newCost = $cost + $edge->cost;

            // Sisi directOnly tidak boleh diikuti sisi lain.
            if (! ($edge->directOnly)) {
                $ranks = array_map(fn (ConversionEdge $e): int => $this->rank[$e->converterId] ?? PHP_INT_MAX, $newPath);
                $cand  = [new RoutePlan($newPath, $newCost), $ranks];
                if (! isset($best[$next]) || $this->isBetter($cand, $best[$next])) {
                    $best[$next] = $cand;
                }
                $this->walk($next, $newPath, $newCost, $visited + [$next => true], $best, $origin);

                continue;
            }

            $ranks = [$this->rank[$edge->converterId] ?? PHP_INT_MAX];
            $cand  = [new RoutePlan($newPath, $newCost), $ranks];
            if (! isset($best[$next]) || $this->isBetter($cand, $best[$next])) {
                $best[$next] = $cand;
            }
        }
    }

    /**
     * Rute yang semua converternya tersedia selalu menang atas rute yang tidak bisa dijalankan;
     * setelah itu biaya, jumlah langkah, lalu prioritas.
     *
     * @param array{0: RoutePlan, 1: list<int>} $a
     * @param array{0: RoutePlan, 1: list<int>} $b
     */
    private function isBetter(array $a, array $b): bool
    {
        [$pa, $ra] = $a;
        [$pb, $rb] = $b;

        return [$this->runnable($pa) ? 0 : 1, $pa->totalCost, $pa->stepCount(), $ra]
            < [$this->runnable($pb) ? 0 : 1, $pb->totalCost, $pb->stepCount(), $rb];
    }

    private function runnable(RoutePlan $plan): bool
    {
        foreach ($plan->edges as $edge) {
            $id = $edge->converterId;
            $this->availability[$id] ??= isset($this->converters[$id]) && $this->converters[$id]->status()->available;
            if (! $this->availability[$id]) {
                return false;
            }
        }

        return true;
    }
}
