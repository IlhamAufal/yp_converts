<?php

declare(strict_types=1);

namespace Tests\Domain\Infrastructure;

use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessRunner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EngineEnvironmentTest extends TestCase
{
    private function env(array $cfg): EngineEnvironment
    {
        return new EngineEnvironment($cfg, new ProcessRunner());
    }

    public function testMissingBinary(): void
    {
        $env = $this->env(['magick' => ['path' => '/tidak/ada/magick', 'versionArgs' => ['-version']]]);
        $st  = $env->status('magick');

        $this->assertFalse($st->available);
        $this->assertStringContainsString('Binary tidak ditemukan di /tidak/ada/magick', (string) $st->reason);
    }

    public function testUnknownEngineKey(): void
    {
        $st = $this->env([])->status('x');
        $this->assertFalse($st->available);
    }

    public function testNullVersionArgsSkipsRunningBinary(): void
    {
        // Runner yang gagal bila dipanggil: cek versi tidak boleh menjalankan proses.
        $runner = new class extends ProcessRunner {
            public function run(array $command, ?string $cwd = null, int $timeoutSeconds = 60, ?callable $isCanceled = null, int $maxOutputBytes = 1048576, array $env = []): \App\Domain\Infrastructure\ProcessResult
            {
                throw new \LogicException('binary tidak boleh dijalankan');
            }
        };
        $env = new EngineEnvironment(['soffice' => ['path' => PHP_BINARY, 'versionArgs' => null]], $runner);
        $st  = $env->status('soffice');

        $this->assertTrue($st->available);
        $this->assertNull($st->version);
    }

    public function testNullVersionArgsStillRequiresBinary(): void
    {
        $st = $this->env(['soffice' => ['path' => '/tidak/ada/soffice', 'versionArgs' => null]])->status('soffice');

        $this->assertFalse($st->available);
    }

    public function testFakeEngineAvailable(): void
    {
        $env = $this->env(['fake' => [
            'path' => PHP_BINARY, 'versionArgs' => ['-r', 'echo "v 1.2.3";'], 'minVersion' => '1.0', 'timeout' => 30,
        ]]);
        $st = $env->status('fake');

        $this->assertTrue($st->available);
        $this->assertSame('1.2.3', $st->version);
        $this->assertSame(PHP_BINARY, $env->path('fake'));
        $this->assertSame(30, $env->timeout('fake'));
    }

    public function testMinVersionFails(): void
    {
        $env = $this->env(['fake' => [
            'path' => PHP_BINARY, 'versionArgs' => ['-r', 'echo "v 1.2.3";'], 'minVersion' => '7.0',
        ]]);
        $st = $env->status('fake');

        $this->assertFalse($st->available);
        $this->assertStringContainsString('1.2.3', (string) $st->reason);
        $this->assertStringContainsString('7.0', (string) $st->reason);
    }

    public function testNonZeroExitIsUnavailable(): void
    {
        $env = $this->env(['fake' => ['path' => PHP_BINARY, 'versionArgs' => ['-r', 'exit(2);']]]);
        $this->assertFalse($env->status('fake')->available);
    }

    public function testStatusIsCached(): void
    {
        $env = $this->env(['fake' => ['path' => PHP_BINARY, 'versionArgs' => ['-r', 'echo "1.0";']]]);
        $this->assertSame($env->status('fake'), $env->status('fake'));
    }

    public function testPathUnknownThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->env([])->path('nope');
    }
}
