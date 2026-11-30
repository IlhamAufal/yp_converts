<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use InvalidArgumentException;
use PDO;

/**
 * Membuka koneksi PDO MySQL dengan pengaturan standar yp_convert.
 */
final class MysqlConnection
{
    /**
     * @param array{host?:string, port?:int|string, database:string, username?:string, password?:string, charset?:string} $cfg
     */
    public static function open(array $cfg): PDO
    {
        $host    = (string) ($cfg['host'] ?? 'localhost');
        $port    = (int) ($cfg['port'] ?? 3306);
        $charset = (string) ($cfg['charset'] ?? 'utf8mb4');
        if (! preg_match('/^[A-Za-z0-9_]+$/', $charset)) {
            throw new InvalidArgumentException('Charset tidak valid.');
        }
        $database = (string) ($cfg['database'] ?? '');
        if ($database === '') {
            throw new InvalidArgumentException('Nama database wajib diisi.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);
        $pdo = new PDO($dsn, (string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_FOUND_ROWS   => true,
        ]);

        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec('SET NAMES ' . $charset);

        return $pdo;
    }
}
