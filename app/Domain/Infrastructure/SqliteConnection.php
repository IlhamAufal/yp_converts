<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use PDO;
use RuntimeException;

/**
 * Membuka koneksi PDO SQLite dengan pengaturan standar yp_convert.
 */
final class SqliteConnection
{
    public static function open(string $path): PDO
    {
        if ($path !== ':memory:') {
            $dir = dirname($path);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new RuntimeException('Tidak dapat membuat folder database: ' . $dir);
            }
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        // busy_timeout lebih dulu agar PRAGMA berikutnya ikut menunggu bila file terkunci.
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    }
}
