<?php

declare(strict_types=1);

namespace Tests\Domain\Infrastructure;

use App\Domain\Infrastructure\ProcessRunner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProcessRunnerTest extends TestCase
{
    private function php(string $code, string ...$args): array
    {
        return [PHP_BINARY, '-r', $code, ...($args !== [] ? ['--', ...$args] : [])];
    }

    public function testCapturesStdoutStderrAndExitCode(): void
    {
        $r = (new ProcessRunner())->run($this->php('fwrite(STDOUT,"out"); fwrite(STDERR,"err"); exit(3);'));

        $this->assertSame('out', $r->stdout);
        $this->assertSame('err', $r->stderr);
        $this->assertSame(3, $r->exitCode);
        $this->assertFalse($r->timedOut);
        $this->assertFalse($r->canceled);
    }

    public function testTimeoutKillsProcess(): void
    {
        $r = (new ProcessRunner())->run($this->php('sleep(30);'), null, 1);

        $this->assertTrue($r->timedOut);
        $this->assertLessThan(10000, $r->durationMs);
    }

    public function testCancelCallbackKillsProcess(): void
    {
        $n = 0;
        $r = (new ProcessRunner())->run($this->php('sleep(30);'), null, 60, function () use (&$n): bool {
            return ++$n > 3;
        });

        $this->assertTrue($r->canceled);
        $this->assertFalse($r->timedOut);
        $this->assertLessThan(10000, $r->durationMs);
    }

    public function testOutputIsTruncated(): void
    {
        $r = (new ProcessRunner())->run($this->php('echo str_repeat("a", 200000);'), null, 30, null, 1000);

        $this->assertSame(1000, strlen($r->stdout));
        $this->assertSame(0, $r->exitCode);
    }

    public function testLargeOutputOnBothStreamsDoesNotDeadlock(): void
    {
        $r = (new ProcessRunner())->run(
            $this->php('fwrite(STDERR, str_repeat("e", 300000)); echo str_repeat("o", 300000);'),
            null,
            30,
            null,
            10_000_000,
        );

        $this->assertSame(300000, strlen($r->stdout));
        $this->assertSame(300000, strlen($r->stderr));
    }

    public function testEmptyCommandThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ProcessRunner())->run([]);
    }

    public function testNonStringElementThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ProcessRunner())->run([PHP_BINARY, 123]);
    }

    public function testNoShellInterpretation(): void
    {
        $r = (new ProcessRunner())->run($this->php('echo $argv[1];', '; echo x'));

        $this->assertSame('; echo x', $r->stdout);
    }

    public function testEnvIsPassed(): void
    {
        $r = (new ProcessRunner())->run($this->php('echo getenv("YP_TEST_VAR");'), null, 30, null, 1024, ['YP_TEST_VAR' => 'hai']);

        $this->assertSame('hai', $r->stdout);
    }

    public function testSafeArg(): void
    {
        $this->assertSame('./-evil.png', ProcessRunner::safeArg('-evil.png'));
        $this->assertSame('/tmp/-x', ProcessRunner::safeArg('/tmp/-x'));
        $this->assertSame('a.png', ProcessRunner::safeArg('a.png'));
    }
}
