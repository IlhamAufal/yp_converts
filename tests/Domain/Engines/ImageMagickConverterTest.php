<?php

declare(strict_types=1);

namespace Tests\Domain\Engines;

use App\Domain\Core\ConversionCanceled;
use App\Domain\Core\ConversionStep;
use App\Domain\Engines\ImageMagickConverter;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessResult;
use App\Domain\Infrastructure\ProcessRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImageMagickConverterTest extends TestCase
{
    private function converter(string $path = '/nonexistent/magick'): ImageMagickConverter
    {
        $runner = new ProcessRunner();
        $env    = new EngineEnvironment(['magick' => ['path' => $path, 'timeout' => 30]], $runner);

        return new ImageMagickConverter($env, $runner);
    }

    private function step(string $from, string $to, string $in = '/tmp/in.png'): ConversionStep
    {
        return new ConversionStep('imagemagick', $from, $to, $in, '/tmp/out', '/tmp/work');
    }

    public function testIdentityAndParallelism(): void
    {
        $c = $this->converter();
        $this->assertSame('imagemagick', $c->id());
        $this->assertSame(0, $c->maxParallelism());
    }

    public function testEdges(): void
    {
        $edges = $this->converter()->edges();
        $map   = [];
        foreach ($edges as $e) {
            $this->assertSame('imagemagick', $e->converterId);
            $this->assertNotSame($e->from, $e->to);
            $this->assertNotSame('pdf', $e->from);
            $this->assertNotSame('pdf', $e->to);
            $map[$e->from . '>' . $e->to] = $e->cost;
        }

        $this->assertSame(7 * 6 + 6 + 7, count($edges));
        $this->assertSame(10, $map['png>jpg']);
        $this->assertSame(10, $map['tiff>webp']);
        $this->assertSame(15, $map['gif>png']);
        $this->assertSame(15, $map['png>gif']);
        $this->assertSame(15, $map['png>ico']);
        $this->assertSame(10, $map['ico>png']);
        $this->assertSame(15, $map['svg>png']);
        $this->assertArrayNotHasKey('svg>ico', $map);
        $this->assertSame(12, $map['png>svg']);
        $this->assertArrayNotHasKey('svg>svg', $map);
    }

    public function testBuildCommandHasNoDangerousPrefixAndHasLimits(): void
    {
        $cmd = $this->converter()->buildCommand($this->step('png', 'webp'), '/tmp/out/in.webp');

        $this->assertSame('/nonexistent/magick', $cmd[0]);
        $this->assertContains('png:/tmp/in.png', $cmd);
        $this->assertSame('webp:/tmp/out/in.webp', end($cmd));
        foreach (['memory' => '256MiB', 'map' => '512MiB', 'disk' => '1GiB', 'time' => '30'] as $k => $v) {
            $i = array_search($k, $cmd, true);
            $this->assertNotFalse($i);
            $this->assertSame('-limit', $cmd[$i - 1]);
            $this->assertSame($v, $cmd[$i + 1]);
        }
        foreach ($cmd as $a) {
            $this->assertDoesNotMatchRegularExpression('/^(msl|mvg|ephemeral|url|http|https|ftp|@)/i', $a);
        }
        $this->assertNotContains('-alpha', $cmd);
    }

    public function testDashLeadingInputIsSafe(): void
    {
        $cmd = $this->converter()->buildCommand($this->step('png', 'jpg', '-evil.png'), '-out.jpg');
        $this->assertContains('png:./-evil.png', $cmd);
        $this->assertSame('jpg:./-out.jpg', end($cmd));
        foreach (array_slice($cmd, 1) as $a) {
            $this->assertStringNotContainsString('-evil.png', str_starts_with($a, '-') ? $a : '');
        }
    }

    public function testAlphaFlagsForJpgAndBmpOnly(): void
    {
        $jpg = $this->converter()->buildCommand($this->step('png', 'jpg'), '/tmp/o.jpg');
        $str = implode(' ', $jpg);
        $this->assertStringContainsString('-background white -alpha remove -alpha off', $str);
        $this->assertLessThan(
            array_search('-alpha', $jpg, true),
            array_search('png:/tmp/in.png', $jpg, true),
        );

        $bmp = $this->converter()->buildCommand($this->step('png', 'bmp'), '/tmp/o.bmp');
        $this->assertContains('-alpha', $bmp);

        $png = $this->converter()->buildCommand($this->step('jpg', 'png'), '/tmp/o.png');
        $this->assertNotContains('-alpha', $png);
    }

    public function testGifInputTakesFirstFrame(): void
    {
        $cmd = $this->converter()->buildCommand($this->step('gif', 'png', '/tmp/a.gif'), '/tmp/o.png');
        $this->assertContains('gif:/tmp/a.gif[0]', $cmd);
    }

    public function testUnsupportedThrows(): void
    {
        $c = $this->converter();
        foreach ([['pdf', 'png'], ['png', 'svg'], ['png', 'png'], ['svg', 'ico']] as [$f, $t]) {
            try {
                $c->buildCommand($this->step($f, $t), '/tmp/o');
                $this->fail("{$f}->{$t} harus ditolak");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStatusUnavailableWhenBinaryMissing(): void
    {
        $st = $this->converter('/definitely/not/here/magick')->status();
        $this->assertFalse($st->available);
        $this->assertNotNull($st->reason);
    }

    public function testConvertThrowsOnUnsupportedFrom(): void
    {
        $this->expectException(RuntimeException::class);
        $this->converter()->convert($this->step('pdf', 'png'), static function (int $p): void {
        });
    }

    public function testConvertThrowsOnMissingInput(): void
    {
        $this->expectException(RuntimeException::class);
        $this->converter()->convert($this->step('png', 'jpg', '/no/such/file.png'), static function (int $p): void {
        });
    }

    private function findMagick(): ?string
    {
        $names = DIRECTORY_SEPARATOR === '\\' ? ['magick.exe'] : ['magick'];
        $dirs  = explode(PATH_SEPARATOR, (string) getenv('PATH'));
        foreach ($dirs as $d) {
            foreach ($names as $n) {
                $p = rtrim($d, '\\/') . DIRECTORY_SEPARATOR . $n;
                if ($d !== '' && is_file($p) && is_executable($p)) {
                    return $p;
                }
            }
        }

        return null;
    }

    public function testRealPngToJpg(): void
    {
        $magick = $this->findMagick();
        if ($magick === null) {
            $this->markTestSkipped('Binary magick tidak tersedia.');
        }
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('Ekstensi GD tidak tersedia.');
        }

        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'imtest_' . bin2hex(random_bytes(6));
        $in   = $base . DIRECTORY_SEPARATOR . 'in';
        $out  = $base . DIRECTORY_SEPARATOR . 'out';
        $work = $base . DIRECTORY_SEPARATOR . 'work';
        mkdir($in, 0777, true);
        mkdir($out);
        mkdir($work);

        $file = $in . DIRECTORY_SEPARATOR . 'foto uji.png';
        $img  = imagecreatetruecolor(20, 10);
        imagepng($img, $file);
        $before = hash_file('sha256', $file);

        try {
            $c      = $this->converter($magick);
            $prog   = [];
            $result = $c->convert(
                new ConversionStep('imagemagick', 'png', 'jpg', $file, $out, $work),
                static function (int $p) use (&$prog): void {
                    $prog[] = $p;
                },
            );

            $this->assertCount(1, $result);
            $this->assertSame(realpath($out) . DIRECTORY_SEPARATOR . 'foto_uji.jpg', $result[0]);
            $this->assertFileExists($result[0]);
            $this->assertSame("\xFF\xD8", substr((string) file_get_contents($result[0]), 0, 2));
            $this->assertSame($before, hash_file('sha256', $file));
            $this->assertSame(0, $prog[0]);
            $this->assertSame(100, end($prog));
        } finally {
            foreach ([$out, $in, $work] as $d) {
                foreach (glob($d . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($d);
            }
            @rmdir($base);
        }
    }

    public function testCanceledProcessThrowsConversionCanceledAndRemovesPartialOutput(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'imc_' . bin2hex(random_bytes(4));
        mkdir($dir . '/in', 0775, true);
        mkdir($dir . '/out', 0775, true);
        mkdir($dir . '/work', 0775, true);
        file_put_contents($dir . '/in/a.png', 'ORIGINAL');

        $runner = new class () extends ProcessRunner {
            public mixed $received = null;

            public function run(
                array $command,
                ?string $cwd = null,
                int $timeoutSeconds = 60,
                ?callable $isCanceled = null,
                int $maxOutputBytes = 1048576,
                array $env = [],
            ): ProcessResult {
                $this->received = $isCanceled;
                $out            = substr((string) end($command), strlen('jpg:'));
                file_put_contents($out, 'partial');

                return new ProcessResult(137, '', '', false, true, 5);
            }
        };
        $env       = new EngineEnvironment(['magick' => ['path' => '/x/magick', 'timeout' => 30]], $runner);
        $converter = new ImageMagickConverter($env, $runner);
        $flag      = static fn (): bool => true;
        $step      = new ConversionStep('imagemagick', 'png', 'jpg', $dir . '/in/a.png', $dir . '/out', $dir . '/work', [], $flag);

        try {
            $converter->convert($step, static function (int $p): void {});
            $this->fail('Harus melempar ConversionCanceled.');
        } catch (ConversionCanceled) {
            $this->assertSame($flag, $runner->received);
            $this->assertSame([], glob($dir . '/out/*') ?: []);
            $this->assertSame('ORIGINAL', file_get_contents($dir . '/in/a.png'));
        } finally {
            foreach (glob($dir . '/*/*') ?: [] as $f) {
                @unlink($f);
            }
            foreach (['in', 'out', 'work'] as $d) {
                @rmdir($dir . '/' . $d);
            }
            @rmdir($dir);
        }
    }
}
