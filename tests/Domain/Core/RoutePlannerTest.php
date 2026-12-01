<?php

declare(strict_types=1);

namespace Tests\Domain\Core;

use App\Domain\Core\ConversionEdge;
use App\Domain\Core\RoutePlanner;
use PHPUnit\Framework\TestCase;
use Tests\Domain\Core\Support\FakeConverter;

final class RoutePlannerTest extends TestCase
{
    public function testRunnableRouteBeatsCheaperUnavailableRoute(): void
    {
        $missing  = new FakeConverter('magick', [new ConversionEdge('png', 'jpg', 'magick', 10)], 'Binary tidak ditemukan');
        $fallback = new FakeConverter('gd', [new ConversionEdge('png', 'jpg', 'gd', 12)]);
        $p        = new RoutePlanner([$missing, $fallback], ['magick', 'gd']);

        $plan = $p->plan('png', 'jpg');
        $this->assertSame('gd', $plan->edges[0]->converterId);
        $this->assertTrue($p->isRouteAvailable($plan));
    }

    public function testCheaperRouteWinsWhenBothRunnable(): void
    {
        $magick = new FakeConverter('magick', [new ConversionEdge('png', 'jpg', 'magick', 10)]);
        $gd     = new FakeConverter('gd', [new ConversionEdge('png', 'jpg', 'gd', 12)]);

        $plan = (new RoutePlanner([$gd, $magick], ['magick', 'gd']))->plan('png', 'jpg');
        $this->assertSame('magick', $plan->edges[0]->converterId);
    }

    public function testUnavailableRouteStillReturnedWhenNoAlternative(): void
    {
        $missing = new FakeConverter('magick', [new ConversionEdge('png', 'jpg', 'magick', 10)], 'Binary tidak ditemukan');
        $p       = new RoutePlanner([$missing]);

        $plan = $p->plan('png', 'jpg');
        $this->assertNotNull($plan);
        $this->assertFalse($p->isRouteAvailable($plan));
    }

    public function testDirectRoute(): void
    {
        $p    = new RoutePlanner([FakeConverter::of('a', ['png>jpg'])]);
        $plan = $p->plan('png', 'jpg');

        $this->assertNotNull($plan);
        $this->assertSame(1, $plan->stepCount());
        $this->assertSame(10, $plan->totalCost);
    }

    public function testTwoStepRoute(): void
    {
        $p = new RoutePlanner([
            FakeConverter::of('office', ['docx>pdf']),
            FakeConverter::of('img', ['pdf>png']),
        ]);

        $plan = $p->plan('docx', 'png');
        $this->assertNotNull($plan);
        $this->assertSame(2, $plan->stepCount());
        $this->assertSame(20, $plan->totalCost);
        $this->assertSame(['office', 'img'], array_map(static fn (ConversionEdge $e) => $e->converterId, $plan->edges));
    }

    public function testMaxThreeSteps(): void
    {
        $p = new RoutePlanner([FakeConverter::of('a', ['a>b', 'b>c', 'c>d', 'd>e'])]);

        $this->assertSame(3, $p->plan('a', 'd')?->stepCount());
        $this->assertNull($p->plan('a', 'e'));
    }

    public function testDirectOnlyUsedOnlyAsSingleStep(): void
    {
        $conv = new \Tests\Domain\Core\Support\FakeConverter('x', [
            new ConversionEdge('a', 'b', 'x', 5, true),
            new ConversionEdge('b', 'c', 'x'),
            new ConversionEdge('c', 'd', 'x', 5, true),
            new ConversionEdge('b', 'd', 'x', 50),
        ]);
        $p = new RoutePlanner([$conv]);

        $this->assertSame(1, $p->plan('a', 'b')?->stepCount());
        // a>b directOnly tidak boleh jadi bagian rute a>c.
        $this->assertNull($p->plan('a', 'c'));
        // c>d directOnly boleh sendirian, tidak boleh di akhir rute b>c>d.
        $this->assertSame(1, $p->plan('c', 'd')?->stepCount());
        $this->assertSame(1, $p->plan('b', 'd')?->stepCount());
        $this->assertSame(50, $p->plan('b', 'd')?->totalCost);
    }

    public function testCheaperMultiStepBeatsExpensiveDirect(): void
    {
        $conv = new FakeConverter('x', [
            new ConversionEdge('a', 'c', 'x', 40),
            new ConversionEdge('a', 'b', 'x'),
            new ConversionEdge('b', 'c', 'x'),
        ]);

        $plan = (new RoutePlanner([$conv]))->plan('a', 'c');
        $this->assertSame(2, $plan?->stepCount());
        $this->assertSame(20, $plan?->totalCost);
    }

    public function testEqualCostPrefersFewerSteps(): void
    {
        $conv = new FakeConverter('x', [
            new ConversionEdge('a', 'c', 'x', 20),
            new ConversionEdge('a', 'b', 'x'),
            new ConversionEdge('b', 'c', 'x'),
        ]);

        $this->assertSame(1, (new RoutePlanner([$conv]))->plan('a', 'c')?->stepCount());
    }

    public function testEqualCostTieBreakByPriority(): void
    {
        $a = FakeConverter::of('alpha', ['a>b']);
        $b = FakeConverter::of('beta', ['a>b']);

        $this->assertSame('beta', (new RoutePlanner([$a, $b], ['beta', 'alpha']))->plan('a', 'b')?->edges[0]->converterId);
        $this->assertSame('alpha', (new RoutePlanner([$a, $b], ['alpha', 'beta']))->plan('a', 'b')?->edges[0]->converterId);
        // Urutan registrasi dibalik tidak mengubah hasil.
        $this->assertSame('beta', (new RoutePlanner([$b, $a], ['beta', 'alpha']))->plan('a', 'b')?->edges[0]->converterId);
    }

    public function testSameFormatReturnsNull(): void
    {
        $p = new RoutePlanner([FakeConverter::of('a', ['png>png', 'png>jpg'])]);

        $this->assertNull($p->plan('png', 'png'));
        $this->assertNull($p->plan('png', 'PNG'));
        $this->assertArrayNotHasKey('png', $p->reachableTargets('png'));
    }

    public function testNoRouteReturnsNull(): void
    {
        $p = new RoutePlanner([FakeConverter::of('a', ['png>jpg'])]);

        $this->assertNull($p->plan('jpg', 'png'));
        $this->assertNull($p->plan('zzz', 'png'));
    }

    public function testUnavailableConverterStillRoutedButFlagged(): void
    {
        $p = new RoutePlanner([
            FakeConverter::of('ok', ['a>b']),
            FakeConverter::of('broken', ['b>c'], 'binary tidak ditemukan'),
        ]);

        $plan = $p->plan('a', 'c');
        $this->assertNotNull($plan);
        $this->assertFalse($p->isRouteAvailable($plan));
        $this->assertSame('broken: binary tidak ditemukan', $p->unavailableReason($plan));

        $ok = $p->plan('a', 'b');
        $this->assertNotNull($ok);
        $this->assertTrue($p->isRouteAvailable($ok));
        $this->assertNull($p->unavailableReason($ok));
    }

    public function testReachableTargets(): void
    {
        $p = new RoutePlanner([FakeConverter::of('a', ['a>b', 'b>c'])]);

        $t = $p->reachableTargets('a');
        $this->assertSame(['b', 'c'], array_keys($t));
        $this->assertSame(2, $t['c']->stepCount());
    }

    public function testCommonTargets(): void
    {
        $p = new RoutePlanner([FakeConverter::of('a', [
            'docx>pdf', 'xlsx>pdf', 'docx>txt', 'pdf>png',
        ])]);

        $common = $p->commonTargets(['docx', 'xlsx']);
        $this->assertSame(['pdf', 'png'], array_keys($common));
        $this->assertCount(2, $common['pdf']);
        $this->assertSame('docx', $common['pdf'][0]->edges[0]->from);
        $this->assertSame('xlsx', $common['pdf'][1]->edges[0]->from);

        $this->assertSame([], $p->commonTargets([]));
        $this->assertSame([], $p->commonTargets(['docx', 'unknown']));
    }
}
