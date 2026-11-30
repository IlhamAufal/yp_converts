<?php

declare(strict_types=1);

namespace Tests\Domain\Support;

use App\Domain\Infrastructure\MysqlConnection;
use App\Domain\Infrastructure\Schema;
use PDO;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * Database MySQL sementara (yp_test_<random>) untuk tes. Tidak pernah menyentuh yp_convert.
 * Env: YP_TEST_DB_HOST (localhost), YP_TEST_DB_PORT (3306), YP_TEST_DB_USER (root), YP_TEST_DB_PASS (root).
 * Bila MySQL tak terjangkau, tes dilewati (markTestSkipped).
 */
final class MysqlTestDatabase
{
    private bool $dropped = false;

    /** @param array{host:string, port:int, username:string, password:string, database:string} $cfg */
    private function __construct(private array $cfg)
    {
    }

    /** Buat database sementara + skema; lewati tes bila server tak terjangkau. */
    public static function createOrSkip(): self
    {
        $base = self::serverConfig();

        try {
            $admin = new PDO(
                sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']),
                $base['username'],
                $base['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3],
            );
            $name = 'yp_test_' . bin2hex(random_bytes(6));
            $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            Assert::markTestSkipped('MySQL uji tidak tersedia / tanpa hak CREATE DATABASE: ' . $e->getMessage());
        }

        $db = new self($base + ['database' => $name]);
        register_shutdown_function(static fn () => $db->drop()); // jaring pengaman bila tes mati di tengah
        Schema::apply($db->connect());

        return $db;
    }

    /** Dipakai proses anak: bangun dari env yang disiapkan childEnv(). */
    public static function fromEnv(): self
    {
        $cfg = self::serverConfig();
        $cfg['database'] = (string) getenv('YP_TEST_DB_NAME');
        if (! str_starts_with($cfg['database'], 'yp_test_')) {
            throw new \RuntimeException('YP_TEST_DB_NAME tidak valid.');
        }
        $db          = new self($cfg);
        $db->dropped = true; // anak tidak pernah menghapus database

        return $db;
    }

    /** @return array{host:string, port:int, username:string, password:string} */
    private static function serverConfig(): array
    {
        return [
            'host'     => getenv('YP_TEST_DB_HOST') ?: 'localhost',
            'port'     => (int) (getenv('YP_TEST_DB_PORT') ?: 3306),
            'username' => getenv('YP_TEST_DB_USER') ?: 'root',
            'password' => false !== getenv('YP_TEST_DB_PASS') ? (string) getenv('YP_TEST_DB_PASS') : 'root',
        ];
    }

    /** Koneksi baru (tiap pemanggilan = koneksi terpisah). */
    public function connect(): PDO
    {
        return MysqlConnection::open($this->cfg);
    }

    public function name(): string
    {
        return $this->cfg['database'];
    }

    /** Environment untuk proc_open anak (menggabungkan env saat ini). @return array<string,string> */
    public function childEnv(): array
    {
        $env = [];
        foreach (getenv() as $k => $v) {
            $env[(string) $k] = (string) $v;
        }

        return array_merge($env, [
            'YP_TEST_DB_HOST' => $this->cfg['host'],
            'YP_TEST_DB_PORT' => (string) $this->cfg['port'],
            'YP_TEST_DB_USER' => $this->cfg['username'],
            'YP_TEST_DB_PASS' => $this->cfg['password'],
            'YP_TEST_DB_NAME' => $this->cfg['database'],
        ]);
    }

    public function drop(): void
    {
        if ($this->dropped) {
            return;
        }
        $this->dropped = true;

        try {
            $admin = new PDO(
                sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $this->cfg['host'], $this->cfg['port']),
                $this->cfg['username'],
                $this->cfg['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $admin->exec('DROP DATABASE IF EXISTS `' . $this->cfg['database'] . '`');
        } catch (Throwable) {
            // best effort
        }
    }
}
