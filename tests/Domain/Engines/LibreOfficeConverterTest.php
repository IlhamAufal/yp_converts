<?php

declare(strict_types=1);

namespace Tests\Domain\Engines;

use App\Domain\Core\ConversionCanceled;
use App\Domain\Core\ConversionStep;
use App\Domain\Engines\LibreOfficeConverter;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessResult;
use App\Domain\Infrastructure\ProcessRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LibreOfficeConverterTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_' . bin2hex(random_bytes(4));
        mkdir($this->tmp . DIRECTORY_SEPARATOR . 'work', 0775, true);
        mkdir($this->tmp . DIRECTORY_SEPARATOR . 'out', 0775, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->tmp);
    }

    private function converter(?ProcessRunner $runner = null, string $path = '/opt/none/soffice'): LibreOfficeConverter
    {
        $runner ??= new ProcessRunner();
        $env = new EngineEnvironment(['soffice' => [
            'path'        => $path,
            'timeout'     => 30,
            // Windows: soffice.exe --version menggantung (dialog), jadi cek versi dilewati.
            'versionArgs' => PHP_OS_FAMILY === 'Windows' ? null : ['--version'],
        ]], $runner);

        return new LibreOfficeConverter($env, $runner);
    }

    private function step(string $from = 'docx', string $to = 'pdf', ?string $input = null): ConversionStep
    {
        return new ConversionStep(
            'libreoffice',
            $from,
            $to,
            $input ?? $this->tmp . DIRECTORY_SEPARATOR . 'in.' . $from,
            $this->tmp . DIRECTORY_SEPARATOR . 'out',
            $this->tmp . DIRECTORY_SEPARATOR . 'work',
        );
    }

    public function testEdges(): void
    {
        $c = $this->converter();
        $this->assertSame('libreoffice', $c->id());
        $this->assertSame(1, $c->maxParallelism());

        $keys = [];
        foreach ($c->edges() as $e) {
            $this->assertNotSame($e->from, $e->to);
            $this->assertSame('libreoffice', $e->converterId);
            $this->assertArrayNotHasKey($e->from . '>' . $e->to, $keys, 'edge duplikat');
            $keys[$e->from . '>' . $e->to] = $e->cost;
            $this->assertNotSame('pdf', $e->from);
        }

        foreach (['docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'odt', 'ods', 'odp', 'rtf', 'txt', 'html'] as $f) {
            $this->assertArrayHasKey($f . '>pdf', $keys);
        }
        $this->assertSame(10, $keys['docx>pdf']);
        $this->assertSame(15, $keys['txt>pdf']);
        $this->assertSame(15, $keys['html>pdf']);
        $this->assertSame(15, $keys['doc>docx']);
        $this->assertSame(15, $keys['pptx>ppt']);
        $this->assertSame(20, $keys['rtf>html']);
        $this->assertSame(20, $keys['odt>txt']);
        // Teks polos (file .txt atau hasil ekstraksi PDF) menjadi dokumen Office.
        $this->assertSame(15, $keys['txt>docx']);
        $this->assertSame(15, $keys['txt>odt']);
    }

    public function testBuildCommand(): void
    {
        $c   = $this->converter();
        $cmd = $c->buildCommand($this->step('docx', 'docx'), '-evil.docx');

        $this->assertSame('/opt/none/soffice', $cmd[0]);
        $this->assertSame('-env:UserInstallation=' . LibreOfficeConverter::profileUrl($this->tmp . DIRECTORY_SEPARATOR . 'work'), $cmd[1]);
        foreach (['--headless', '--invisible', '--nologo', '--nodefault', '--nolockcheck', '--norestore'] as $flag) {
            $this->assertContains($flag, $cmd);
        }
        $i = array_search('--convert-to', $cmd, true);
        $this->assertSame('docx:MS Word 2007 XML', $cmd[$i + 1], 'tanpa tanda kutip literal');
        $this->assertSame($this->tmp . DIRECTORY_SEPARATOR . 'out', $cmd[array_search('--outdir', $cmd, true) + 1]);
        $this->assertSame('./-evil.docx', end($cmd));

        $pdf = $c->buildCommand($this->step(), '/w/abc.docx');
        $this->assertSame('pdf', $pdf[array_search('--convert-to', $pdf, true) + 1]);
        $this->assertSame('/w/abc.docx', end($pdf));
    }

    public function testProfileUrl(): void
    {
        $this->assertSame('file:///C:/Users/a/work/lo_profile', LibreOfficeConverter::profileUrl('C:\\Users\\a\\work'));
        $this->assertSame('file:///C:/My%20Dir/job/lo_profile', LibreOfficeConverter::profileUrl('C:/My Dir/job/'));
        $this->assertSame('file:///tmp/job1/lo_profile', LibreOfficeConverter::profileUrl('/tmp/job1'));
        $this->assertNotSame(LibreOfficeConverter::profileUrl('/tmp/a'), LibreOfficeConverter::profileUrl('/tmp/b'));
    }

    public function testStatusUnavailableWhenBinaryMissing(): void
    {
        $st = $this->converter()->status();
        $this->assertFalse($st->available);
        $this->assertNotNull($st->reason);
    }

    public function testConvertRejectsUnsupportedFrom(): void
    {
        $this->expectException(RuntimeException::class);
        $this->converter()->convert($this->step('pdf', 'docx'), static function (int $p): void {});
    }

    public function testConvertRejectsMissingInput(): void
    {
        $this->expectException(RuntimeException::class);
        $this->converter()->convert($this->step(), static function (int $p): void {});
    }

    public function testConvertWithFakeRunnerWritesMacroPolicyAndKeepsInput(): void
    {
        $input = $this->tmp . DIRECTORY_SEPARATOR . 'in.docx';
        file_put_contents($input, 'ORIGINAL');

        $runner = new class () extends ProcessRunner {
            /** @var list<string> */
            public array $cmd = [];

            public function run(
                array $command,
                ?string $cwd = null,
                int $timeoutSeconds = 60,
                ?callable $isCanceled = null,
                int $maxOutputBytes = 1048576,
                array $env = [],
            ): ProcessResult {
                $this->cmd = $command;
                $in        = end($command);
                $outDir    = $command[array_search('--outdir', $command, true) + 1];
                file_put_contents($outDir . DIRECTORY_SEPARATOR . pathinfo($in, PATHINFO_FILENAME) . '.pdf', '%PDF');

                return new ProcessResult(0, '', '', false, false, 1);
            }
        };

        $progress = [];
        $out      = $this->converter($runner)->convert($this->step(), function (int $p) use (&$progress): void {
            $progress[] = $p;
        });

        $this->assertCount(1, $out);
        $this->assertFileExists($out[0]);
        $this->assertMatchesRegularExpression('/[0-9a-f]{16}\.pdf$/', $out[0]);
        $this->assertSame([0, 100], $progress);
        $this->assertSame('ORIGINAL', file_get_contents($input));
        $this->assertNotSame($input, end($runner->cmd));

        $xcu = $this->tmp . '/work/lo_profile/user/registrymodifications.xcu';
        $this->assertFileExists($xcu);
        $body = (string) file_get_contents($xcu);
        $this->assertStringContainsString('MacroSecurityLevel', $body);
        $this->assertMatchesRegularExpression('#MacroSecurityLevel.*?<value>3</value>#s', $body);
        $this->assertStringContainsString('DisableMacrosExecution', $body);
    }

    public function testConvertThrowsOnNonZeroExitWithTruncatedStderr(): void
    {
        file_put_contents($this->tmp . '/in.docx', 'x');
        $runner = new class () extends ProcessRunner {
            public function run(
                array $command,
                ?string $cwd = null,
                int $timeoutSeconds = 60,
                ?callable $isCanceled = null,
                int $maxOutputBytes = 1048576,
                array $env = [],
            ): ProcessResult {
                return new ProcessResult(1, '', str_repeat('E', 2000), false, false, 1);
            }
        };

        try {
            $this->converter($runner)->convert($this->step(), static function (int $p): void {});
            $this->fail('Harus melempar.');
        } catch (RuntimeException $e) {
            $this->assertLessThan(600, strlen($e->getMessage()));
        }
    }

    public function testRealConversionWhenSofficeAvailable(): void
    {
        $path = getenv('SOFFICE_PATH') ?: '';
        if ($path === '') {
            foreach (['C:\\Program Files\\LibreOffice\\program\\soffice.exe', '/usr/bin/soffice', '/usr/local/bin/soffice'] as $p) {
                if (is_file($p)) {
                    $path = $p;
                    break;
                }
            }
        }
        if ($path === '' || ! is_file($path)) {
            $this->markTestSkipped('soffice tidak tersedia.');
        }

        $input = $this->tmp . '/in.txt';
        file_put_contents($input, "Halo dunia\n");
        $c = $this->converter(null, $path);
        if (! $c->status()->available) {
            $this->markTestSkipped('soffice tidak dapat dijalankan.');
        }

        $out = $c->convert($this->step('txt', 'pdf', $input), static function (int $p): void {});
        $this->assertStringStartsWith('%PDF', (string) file_get_contents($out[0]));
        $this->assertSame("Halo dunia\n", file_get_contents($input));
    }

    public function testRealTxtToDocxWhenSofficeAvailable(): void
    {
        $path = getenv('SOFFICE_PATH') ?: '';
        if ($path === '') {
            foreach (['C:\\Program Files\\LibreOffice\\program\\soffice.exe', '/usr/bin/soffice', '/usr/local/bin/soffice'] as $p) {
                if (is_file($p)) {
                    $path = $p;
                    break;
                }
            }
        }
        if ($path === '' || ! is_file($path)) {
            $this->markTestSkipped('soffice tidak tersedia.');
        }

        $input = $this->tmp . '/catatan.txt';
        file_put_contents($input, "Halo dunia\nParagraf kedua.\n");
        $c = $this->converter(null, $path);
        if (! $c->status()->available) {
            $this->markTestSkipped('soffice tidak dapat dijalankan.');
        }

        $out = $c->convert($this->step('txt', 'docx', $input), static function (int $p): void {});
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($out[0]) === true, 'hasil harus berupa DOCX (zip) valid');
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('Halo dunia', $xml);
        $this->assertStringContainsString('Paragraf kedua', $xml);
        $this->assertSame("Halo dunia\nParagraf kedua.\n", file_get_contents($input));
    }

    public function testCanceledProcessThrowsConversionCanceledAndCleansUp(): void
    {
        $input = $this->tmp . DIRECTORY_SEPARATOR . 'in.docx';
        file_put_contents($input, 'ORIGINAL');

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
                $in             = end($command);
                $outDir         = $command[array_search('--outdir', $command, true) + 1];
                file_put_contents($outDir . DIRECTORY_SEPARATOR . pathinfo($in, PATHINFO_FILENAME) . '.pdf', 'partial');

                return new ProcessResult(137, '', '', false, true, 5);
            }
        };

        $flag = static fn (): bool => true;
        $step = new ConversionStep('libreoffice', 'docx', 'pdf', $input, $this->tmp . '/out', $this->tmp . '/work', [], $flag);

        try {
            $this->converter($runner)->convert($step, static function (int $p): void {});
            $this->fail('Harus melempar ConversionCanceled.');
        } catch (ConversionCanceled) {
            $this->assertSame($flag, $runner->received);
            $this->assertSame([], glob($this->tmp . '/out/*') ?: [], 'Output parsial harus dihapus.');
            $this->assertSame([], glob($this->tmp . '/work/*.docx') ?: [], 'Salinan input harus dihapus.');
            $this->assertSame('ORIGINAL', file_get_contents($input));
        }
    }
}
