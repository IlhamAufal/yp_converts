<?php

declare(strict_types=1);

namespace Tests\Domain\Core;

use App\Domain\Core\OutputPathResolver;
use PHPUnit\Framework\TestCase;

final class OutputPathResolverTest extends TestCase
{
    private OutputPathResolver $r;
    private string $dir;

    protected function setUp(): void
    {
        $this->r   = new OutputPathResolver();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ypc_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    public function testBasicName(): void
    {
        $this->assertSame('laporan.pdf', $this->r->resolve($this->dir, 'laporan.docx', 'pdf'));
    }

    public function testCollisionWithinJobIsCaseInsensitive(): void
    {
        $taken = [];
        $this->assertSame('a.pdf', $this->r->resolve($this->dir, 'a.docx', 'pdf', $taken));
        $this->assertSame('A (2).pdf', $this->r->resolve($this->dir, 'A.odt', 'pdf', $taken));
        $this->assertSame('a (3).pdf', $this->r->resolve($this->dir, 'a.rtf', 'pdf', $taken));
    }

    public function testExistingFileTreatedAsCollision(): void
    {
        touch($this->dir . DIRECTORY_SEPARATOR . 'doc.txt');

        $this->assertSame('doc (2).txt', $this->r->resolve($this->dir, 'doc.txt', 'txt'));
    }

    public function testPathTraversalStripped(): void
    {
        $this->assertSame('passwd.pdf', $this->r->resolve($this->dir, '../../etc/passwd', 'pdf'));
        $this->assertSame('boot.pdf', $this->r->resolve($this->dir, '..\\..\\windows\\boot.ini', 'pdf'));
        $this->assertSame('ab.pdf', $this->r->resolve($this->dir, 'a..b.txt', 'pdf'));
    }

    public function testLeadingDashOrDotFixed(): void
    {
        $this->assertSame('flag.pdf', $this->r->resolve($this->dir, '-flag.docx', 'pdf'));
        $this->assertSame('hidden.pdf', $this->r->resolve($this->dir, '.hidden', 'pdf'));
    }

    public function testControlAndIllegalCharsRemoved(): void
    {
        $this->assertSame('ab.pdf', $this->r->resolve($this->dir, "a\x00\x07b.docx", 'pdf'));
        $this->assertSame('abcdefgh.pdf', $this->r->resolve($this->dir, 'a<b>c:d"e|f?g*h.docx', 'pdf'));
    }

    public function testEmptyNameBecomesFile(): void
    {
        $this->assertSame('file.pdf', $this->r->resolve($this->dir, '', 'pdf'));
        $this->assertSame('file.pdf', $this->r->resolve($this->dir, '...docx', 'pdf'));
        $this->assertSame('file.pdf', $this->r->resolve($this->dir, "\x01\x02.txt", 'pdf'));
    }

    public function testLongNameTruncated(): void
    {
        $out = $this->r->resolve($this->dir, str_repeat('x', 300) . '.docx', 'pdf');

        $this->assertSame(120 + 4, strlen($out));
    }

    public function testReservedWindowsName(): void
    {
        $this->assertSame('_con.pdf', $this->r->resolve($this->dir, 'con.docx', 'pdf'));
    }

    public function testSafeDisplayName(): void
    {
        $this->assertSame('passwd', $this->r->safeDisplayName('../../etc/passwd'));
        $this->assertSame('a.docx', $this->r->safeDisplayName("a\x00<>.docx"));
        $this->assertSame('file', $this->r->safeDisplayName('...'));
    }
}
