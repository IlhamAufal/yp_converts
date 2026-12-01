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

    public function testCancelKillsChildQuickly(): void
    {
        $canceledAt = null;
        $calls      = 0;
        $r = (new ProcessRunner())->run($this->php('sleep(30);'), null, 60, function () use (&$canceledAt, &$calls): bool {
            if (++$calls < 3) {
                return false;
            }
            $canceledAt ??= hrtime(true);

            return true;
        });

        $this->assertTrue($r->canceled);
        $this->assertNotNull($canceledAt);
        $this->assertLessThan(2.0, (hrtime(true) - $canceledAt) / 1e9, 'Proses harus mati < 2 detik setelah cancel.');
    }

    public function testCancelCallbackIsPolledAtMostEvery250ms(): void
    {
        $stamps = [];
        (new ProcessRunner())->run($this->php('usleep(1200000);'), null, 30, function () use (&$stamps): bool {
            $stamps[] = hrtime(true);

            return false;
        });

        $this->assertGreaterThanOrEqual(3, count($stamps));
        for ($i = 1; $i < count($stamps); $i++) {
            $this->assertLessThanOrEqual(0.25, ($stamps[$i] - $stamps[$i - 1]) / 1e9, 'Jeda cek cancel terlalu lama.');
        }
    }

    public function testCancelKillsGrandchildToo(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' && ! self::canListWindowsPids()) {
            $this->markTestSkipped('tasklist tidak tersedia untuk membuktikan cucu proses mati.');
        }

        $pidFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ypgc_' . bin2hex(random_bytes(4));
        $code    = '$g = proc_open([PHP_BINARY, "-r", "sleep(60);"], [], $p);'
            . '$s = proc_get_status($g); file_put_contents($argv[1], $s["pid"]); sleep(60);';

        $grandPid = 0;
        try {
            $r = (new ProcessRunner())->run($this->php($code, $pidFile), null, 60, function () use ($pidFile, &$grandPid): bool {
                $v = is_file($pidFile) ? trim((string) file_get_contents($pidFile)) : '';
                if ($v !== '' && ctype_digit($v)) {
                    $grandPid = (int) $v;

                    return true;
                }

                return false;
            });

            $this->assertTrue($r->canceled);
            $this->assertGreaterThan(0, $grandPid, 'PID cucu tidak terbaca.');

            $dead = false;
            for ($i = 0; $i < 20 && ! $dead; $i++) {
                $dead = ! self::isAlive($grandPid);
                $dead || usleep(100000);
            }
            if (! $dead) {
                $this->killPid($grandPid);
            }
            $this->assertTrue($dead, 'Proses cucu masih hidup setelah cancel.');
        } finally {
            @unlink($pidFile);
        }
    }

    public function testNoTempFilesLeftBehind(): void
    {
        $before = glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ypp*') ?: [];
        (new ProcessRunner())->run($this->php('echo "x";'));
        (new ProcessRunner())->run($this->php('sleep(30);'), null, 60, static fn (): bool => true);
        $after = glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ypp*') ?: [];

        $this->assertSame([], array_values(array_diff($after, $before)));
    }

    public function testExceptionInCancelCallbackKillsProcessAndPropagates(): void
    {
        $pidFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ypex_' . bin2hex(random_bytes(4));
        $pid     = 0;
        try {
            (new ProcessRunner())->run(
                $this->php('file_put_contents($argv[1], getmypid()); sleep(60);', $pidFile),
                null,
                60,
                function () use ($pidFile, &$pid): bool {
                    $v = is_file($pidFile) ? trim((string) file_get_contents($pidFile)) : '';
                    if ($v !== '' && ctype_digit($v)) {
                        $pid = (int) $v;
                        throw new \LogicException('boom');
                    }

                    return false;
                },
            );
            $this->fail('Harus melempar.');
        } catch (\LogicException) {
            $this->assertGreaterThan(0, $pid);
            $dead = false;
            for ($i = 0; $i < 20 && ! $dead; $i++) {
                $dead = ! self::isAlive($pid);
                $dead || usleep(100000);
            }
            $this->assertTrue($dead);
        } finally {
            @unlink($pidFile);
        }
    }

    public function testWindowsRunawayOutputIsStopped(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Batas file output hanya berlaku di Windows (Linux memakai pipa yang dikuras).');
        }

        $r = (new ProcessRunner())->run(
            $this->php('for ($i = 0; $i < 400; $i++) { echo str_repeat("a", 100000); usleep(5000); }'),
            null,
            60,
            null,
            1000,
        );

        $this->assertNotSame(0, $r->exitCode);
        $this->assertLessThanOrEqual(1000, strlen($r->stdout));
    }

    private static function canListWindowsPids(): bool
    {
        return is_file('C:\\Windows\\System32\\tasklist.exe');
    }

    private static function isAlive(int $pid): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $out = (string) shell_exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>NUL');

            return preg_match('/\b' . $pid . '\b/', $out) === 1;
        }

        $status = @file_get_contents("/proc/{$pid}/status");
        if ($status === false) {
            return false;
        }

        // Zombie (belum di-reap) dianggap sudah mati.
        return preg_match('/^State:\s+Z/m', $status) !== 1;
    }

    private function killPid(int $pid): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            shell_exec('taskkill /F /PID ' . $pid . ' 2>NUL');
        } elseif (function_exists('posix_kill')) {
            posix_kill($pid, 9);
        }
    }
}
