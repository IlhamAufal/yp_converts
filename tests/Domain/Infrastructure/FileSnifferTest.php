<?php

declare(strict_types=1);

namespace Tests\Domain\Infrastructure;

use App\Domain\Infrastructure\FileSniffer;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class FileSnifferTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yp_sniff_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function make(string $name, string $content): string
    {
        $p = $this->dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($p, $content);

        return $p;
    }

    public function testPng(): void
    {
        $r = (new FileSniffer())->sniff($this->make('a.bin', "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32)));
        $this->assertSame('png', $r->format);
        $this->assertSame('image/png', $r->mime);
        $this->assertFalse($r->dangerous);
    }

    public function testJpg(): void
    {
        $r = (new FileSniffer())->sniff($this->make('a.dat', "\xFF\xD8\xFF\xE0" . str_repeat("\x01", 32)));
        $this->assertSame('jpg', $r->format);
    }

    public function testPdf(): void
    {
        $r = (new FileSniffer())->sniff($this->make('a.x', "%PDF-1.4\n1 0 obj\n"));
        $this->assertSame('pdf', $r->format);
        $this->assertFalse($r->dangerous);
    }

    public function testPlainZipAndOoxml(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('Ekstensi zip tidak tersedia.');
        }

        $zipPath = $this->dir . '/plain.zip';
        $z       = new ZipArchive();
        $z->open($zipPath, ZipArchive::CREATE);
        $z->addFromString('hello.txt', 'hi');
        $z->close();
        $this->assertSame('zip', (new FileSniffer())->sniff($zipPath)->format);

        $docx = $this->dir . '/doc.bin';
        $z    = new ZipArchive();
        $z->open($docx, ZipArchive::CREATE);
        $z->addFromString('[Content_Types].xml', '<Types/>');
        $z->addFromString('word/document.xml', '<w/>');
        $z->close();
        $this->assertSame('docx', (new FileSniffer())->sniff($docx)->format);

        $odt = $this->dir . '/x.odt';
        $z   = new ZipArchive();
        $z->open($odt, ZipArchive::CREATE);
        $z->addFromString('mimetype', 'application/vnd.oasis.opendocument.text');
        $z->close();
        $this->assertSame('odt', (new FileSniffer())->sniff($odt)->format);
    }

    public function testPhpFileIsDangerous(): void
    {
        $r = (new FileSniffer())->sniff($this->make('x.txt', "<?php system(\$_GET['c']);"));
        $this->assertTrue($r->dangerous);
        $this->assertNotNull($r->reason);
    }

    public function testPhpTagInsideTextIsDangerous(): void
    {
        $r = (new FileSniffer())->sniff($this->make('x.txt', "halo dunia\n<?php echo 1; ?>\n"));
        $this->assertTrue($r->dangerous);
    }

    public function testExeNamedJpgIsDangerous(): void
    {
        $r = (new FileSniffer())->sniff($this->make('foto.jpg', "MZ\x90\0\x03\0\0\0" . str_repeat("\0", 64)), 'jpg');
        $this->assertTrue($r->dangerous);
        $this->assertNull($r->format);
    }

    public function testElfAndShebangAreDangerous(): void
    {
        $s = new FileSniffer();
        $this->assertTrue($s->sniff($this->make('a.png', "\x7fELF" . str_repeat("\0", 32)))->dangerous);
        $this->assertTrue($s->sniff($this->make('b.txt', "#!/bin/sh\necho hi\n"))->dangerous);
    }

    public function testPhpNamedJpgIsDangerous(): void
    {
        $r = (new FileSniffer())->sniff($this->make('shell.jpg', "<?php echo 'x';"), 'jpg');
        $this->assertTrue($r->dangerous);
    }

    public function testPlainText(): void
    {
        $s = new FileSniffer();
        $r = $s->sniff($this->make('a.txt', "Halo dunia\nini teks biasa.\n"));
        $this->assertSame('txt', $r->format);
        $this->assertFalse($r->dangerous);

        $this->assertSame('md', $s->sniff($this->make('b.md', "# Judul\n\nteks\n"), 'md')->format);
        $this->assertSame('html', $s->sniff($this->make('c.html', "<!DOCTYPE html><html><body>x</body></html>"))->format);
        $this->assertSame('svg', $s->sniff($this->make('d.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'))->format);
    }

    public function testUnknownBinary(): void
    {
        $r = (new FileSniffer())->sniff($this->make('u.bin', "\x01\x02\x03\x04\x00\x00\x05\x06"));
        $this->assertNull($r->format);
        $this->assertFalse($r->dangerous);
    }
}
