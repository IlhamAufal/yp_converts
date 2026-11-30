<?php

declare(strict_types=1);

namespace Tests\Domain\Infrastructure;

use App\Domain\Infrastructure\StorageManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StorageManagerTest extends TestCase
{
    private string $root;

    private StorageManager $sm;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yp_stor_' . bin2hex(random_bytes(6));
        $this->sm   = new StorageManager($this->root . DIRECTORY_SEPARATOR . 'storage');
    }

    protected function tearDown(): void
    {
        $this->rm($this->root);
    }

    private function rm(string $p): void
    {
        if (is_link($p)) {
            @unlink($p) || @rmdir($p);

            return;
        }
        if (is_dir($p)) {
            foreach (scandir($p) ?: [] as $i) {
                if ($i !== '.' && $i !== '..') {
                    $this->rm($p . DIRECTORY_SEPARATOR . $i);
                }
            }
            @rmdir($p);
        } elseif (file_exists($p)) {
            @unlink($p);
        }
    }

    public function testDirsAreCreated(): void
    {
        $id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
        foreach ([$this->sm->uploadDir($id), $this->sm->workDir($id), $this->sm->outDir($id)] as $d) {
            $this->assertDirectoryExists($d);
            $this->assertStringEndsWith($id, $d);
        }
    }

    public function testInvalidJobIdThrows(): void
    {
        foreach (['../x', 'abc', '', 'a/b/c/d/e/f/g/h', '..\\..\\windows', str_repeat('a', 41), "abcdefgh\0"] as $bad) {
            try {
                $this->sm->uploadDir($bad);
                $this->fail('Seharusnya melempar untuk: ' . $bad);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testValidJobIdForms(): void
    {
        $this->sm->validateJobId('01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $this->sm->validateJobId('abcDEF1234');
        $this->addToAssertionCount(1);
    }

    public function testEnsureInside(): void
    {
        $dir = $this->sm->uploadDir('abcdefgh12');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'f.bin', 'x');

        $ok = $this->sm->ensureInside($dir . DIRECTORY_SEPARATOR . 'f.bin', $dir);
        $this->assertSame(realpath($dir . DIRECTORY_SEPARATOR . 'f.bin'), $ok);

        // file baru (belum ada) di dalam parent
        $this->assertStringEndsWith('baru.png', $this->sm->ensureInside($dir . DIRECTORY_SEPARATOR . 'baru.png', $dir));
    }

    public function testEnsureInsideRejectsTraversal(): void
    {
        $dir = $this->sm->uploadDir('abcdefgh12');
        $this->expectException(RuntimeException::class);
        $this->sm->ensureInside($dir . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..', $dir);
    }

    public function testEnsureInsideRejectsSiblingWithSamePrefix(): void
    {
        $dir     = $this->sm->uploadDir('abcdefgh12');
        $sibling = $this->sm->uploadDir('abcdefgh123');
        $this->expectException(RuntimeException::class);
        $this->sm->ensureInside($sibling, $dir);
    }

    public function testEnsureInsideRejectsNewFileWithDotDot(): void
    {
        $dir = $this->sm->uploadDir('abcdefgh12');
        $this->expectException(RuntimeException::class);
        $this->sm->ensureInside($dir . DIRECTORY_SEPARATOR . 'nope' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'x', $dir);
    }

    public function testNewStoredName(): void
    {
        $a = $this->sm->newStoredName();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $a);
        $this->assertNotSame($a, $this->sm->newStoredName());
    }

    public function testDeleteJobRemovesEverything(): void
    {
        $id  = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
        $up  = $this->sm->uploadDir($id);
        $wk  = $this->sm->workDir($id);
        $out = $this->sm->outDir($id);
        mkdir($wk . DIRECTORY_SEPARATOR . 'sub');
        file_put_contents($wk . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'f', 'x');
        file_put_contents($up . DIRECTORY_SEPARATOR . 'f', 'x');

        $this->sm->deleteJob($id);

        $this->assertDirectoryDoesNotExist($up);
        $this->assertDirectoryDoesNotExist($wk);
        $this->assertDirectoryDoesNotExist($out);
    }

    public function testDeleteJobDoesNotFollowSymlinks(): void
    {
        $outside = $this->root . DIRECTORY_SEPARATOR . 'outside';
        mkdir($outside, 0700, true);
        file_put_contents($outside . DIRECTORY_SEPARATOR . 'keep.txt', 'jangan hapus');

        $id = 'abcdefgh12';
        $wk = $this->sm->workDir($id);
        if (! @symlink($outside, $wk . DIRECTORY_SEPARATOR . 'link')) {
            $this->markTestSkipped('Symlink tidak didukung di lingkungan ini.');
        }

        $this->sm->deleteJob($id);

        $this->assertDirectoryDoesNotExist($wk);
        $this->assertFileExists($outside . DIRECTORY_SEPARATOR . 'keep.txt');
    }

    public function testDeleteJobInvalidIdThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->sm->deleteJob('../..');
    }
}
