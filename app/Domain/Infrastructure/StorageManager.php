<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use InvalidArgumentException;
use RuntimeException;

/** Pengelola direktori job: <base>/upload|work|out/<jobId>. */
final class StorageManager
{
    private const ULID_RE  = '/^[0-9A-HJKMNP-TV-Z]{26}$/i';
    private const ALNUM_RE = '/^[A-Za-z0-9]{8,40}$/';

    private string $base;

    public function __construct(string $baseDir)
    {
        $this->base = $this->mkdir($baseDir);
    }

    public function uploadDir(string $jobId): string
    {
        return $this->jobDir('upload', $jobId);
    }

    public function workDir(string $jobId): string
    {
        return $this->jobDir('work', $jobId);
    }

    public function outDir(string $jobId): string
    {
        return $this->jobDir('out', $jobId);
    }

    /**
     * Pastikan $path berada di dalam $parent (realpath). Path belum ada diperbolehkan
     * selama direktori induknya ada dan di dalam $parent.
     *
     * @throws RuntimeException
     */
    public function ensureInside(string $path, string $parent): string
    {
        $realParent = realpath($parent);
        if ($realParent === false) {
            throw new RuntimeException('Direktori induk tidak ada.');
        }

        $real = realpath($path);
        if ($real === false) {
            $name = basename($path);
            $dir  = realpath(dirname($path));
            if ($dir === false || $name === '' || $name === '.' || $name === '..') {
                throw new RuntimeException('Path tidak valid atau di luar direktori yang diizinkan.');
            }
            $real = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
        }

        $prefix = rtrim($realParent, '/\\') . DIRECTORY_SEPARATOR;
        $cmp    = DIRECTORY_SEPARATOR === '\\' ? 'strncasecmp' : 'strncmp';

        if ($cmp($real . DIRECTORY_SEPARATOR, $prefix, strlen($prefix)) !== 0 || strlen($real) < strlen($prefix)) {
            throw new RuntimeException('Path di luar direktori yang diizinkan.');
        }

        return $real;
    }

    /** Nama file acak 32 hex, tanpa ekstensi. */
    public function newStoredName(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Hapus upload/work/out job secara rekursif; symlink dihapus sebagai link, tidak diikuti. */
    public function deleteJob(string $jobId): void
    {
        $this->validateJobId($jobId);

        foreach (['upload', 'work', 'out'] as $kind) {
            $dir = $this->base . DIRECTORY_SEPARATOR . $kind . DIRECTORY_SEPARATOR . $jobId;
            if (is_link($dir)) {
                $this->removeLink($dir);
            } elseif (is_dir($dir)) {
                $this->removeTree($dir);
            }
        }
    }

    public function validateJobId(string $jobId): void
    {
        if (preg_match(self::ULID_RE, $jobId) !== 1 && preg_match(self::ALNUM_RE, $jobId) !== 1) {
            throw new InvalidArgumentException('Job ID tidak valid.');
        }
    }

    private function jobDir(string $kind, string $jobId): string
    {
        $this->validateJobId($jobId);
        $dir = $this->mkdir($this->base . DIRECTORY_SEPARATOR . $kind . DIRECTORY_SEPARATOR . $jobId);

        return $this->ensureInside($dir, $this->base);
    }

    private function mkdir(string $dir): string
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Gagal membuat direktori: ' . $dir);
        }
        $real = realpath($dir);
        if ($real === false) {
            throw new RuntimeException('Direktori tidak dapat di-resolve: ' . $dir);
        }

        return $real;
    }

    private function removeTree(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            throw new RuntimeException('Gagal membaca direktori: ' . $dir);
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($p)) {
                $this->removeLink($p);
            } elseif (is_dir($p)) {
                $this->removeTree($p);
            } elseif (! @unlink($p) && file_exists($p)) {
                throw new RuntimeException('Gagal menghapus file: ' . $p);
            }
        }
        if (! @rmdir($dir) && is_dir($dir)) {
            throw new RuntimeException('Gagal menghapus direktori: ' . $dir);
        }
    }

    /** Hapus link itu sendiri (Windows: symlink direktori perlu rmdir). */
    private function removeLink(string $p): void
    {
        if (! @unlink($p) && ! @rmdir($p)) {
            throw new RuntimeException('Gagal menghapus symlink: ' . $p);
        }
    }
}
