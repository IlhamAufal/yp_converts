<?php

declare(strict_types=1);

namespace Tests\Domain\Core;

use App\Domain\Core\FormatDefinition;
use App\Domain\Core\FormatRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FormatRegistryTest extends TestCase
{
    public function testRegisterAndGetCaseInsensitive(): void
    {
        $r = new FormatRegistry();
        $r->register(new FormatDefinition('PNG', 'PNG', 'image', 'image/png', ['PNG']));

        $this->assertTrue($r->has('png'));
        $this->assertTrue($r->has('PnG'));
        $this->assertSame('png', $r->get('PNG')?->id);
        $this->assertNull($r->get('xyz'));
        $this->assertSame('png', $r->byExtension('.PNG')?->id);
    }

    public function testDuplicateIdThrows(): void
    {
        $r = new FormatRegistry();
        $r->register(new FormatDefinition('png', 'PNG', 'image', 'image/png'));

        $this->expectException(InvalidArgumentException::class);
        $r->register(new FormatDefinition('PNG', 'Lagi', 'image', 'image/png'));
    }

    public function testDefaultContainsV1Formats(): void
    {
        $r   = FormatRegistry::default();
        $ids = ['jpg', 'png', 'webp', 'gif', 'bmp', 'tiff', 'ico', 'svg', 'docx', 'doc', 'xlsx', 'xls',
            'pptx', 'ppt', 'odt', 'ods', 'odp', 'rtf', 'pdf', 'txt', 'md', 'html', 'zip', '7z', 'tar',
            'gz', 'mp4', 'webm', 'mp3', 'wav', 'ogg'];

        foreach ($ids as $id) {
            $this->assertTrue($r->has($id), $id);
        }
        $this->assertCount(count($ids), $r->all());
        $this->assertSame('jpg', $r->byExtension('jpeg')?->id);
        $this->assertSame('tiff', $r->byExtension('tif')?->id);
    }

    public function testByCategory(): void
    {
        $r = FormatRegistry::default();

        $audio = array_map(static fn (FormatDefinition $f): string => $f->id, $r->byCategory('audio'));
        $this->assertSame(['mp3', 'wav', 'ogg'], $audio);
        $this->assertSame([], $r->byCategory('nonexistent'));
    }
}
