<?php

declare(strict_types=1);

namespace Tests\Domain\Infrastructure;

use App\Domain\Infrastructure\MysqlConnection;
use App\Domain\Infrastructure\Schema;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Tests\Domain\Support\MysqlTestDatabase;

final class SchemaTest extends TestCase
{
    private MysqlTestDatabase $db;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->db  = MysqlTestDatabase::createOrSkip();
        $this->pdo = $this->db->connect();
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        if (isset($this->db)) {
            $this->db->drop();
        }
    }

    public function testOpenSetsConnectionOptions(): void
    {
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $this->pdo->getAttribute(PDO::ATTR_ERRMODE));
        $this->assertSame(PDO::FETCH_ASSOC, $this->pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));
        $this->assertSame('+00:00', $this->pdo->query('SELECT @@session.time_zone')->fetchColumn());
        $this->assertSame('utf8mb4', $this->pdo->query('SELECT @@character_set_client')->fetchColumn());
        $this->assertSame('utf8mb4', $this->pdo->query('SELECT @@character_set_connection')->fetchColumn());
        $this->assertSame($this->db->name(), $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        // prepared statement native: bilangan bulat kembali sebagai int
        $st = $this->pdo->prepare('SELECT ? + 1 AS n');
        $st->execute([1]);
        $this->assertSame(2, $st->fetchColumn());
    }

    public function testOpenRejectsBadCharsetAndMissingDatabase(): void
    {
        try {
            MysqlConnection::open(['database' => 'x', 'charset' => 'utf8mb4; DROP TABLE x']);
            $this->fail();
        } catch (InvalidArgumentException) {
        }
        $this->expectException(InvalidArgumentException::class);
        MysqlConnection::open(['database' => '']);
    }

    public function testApplyCreatesTablesAndIndexesAndIsIdempotent(): void
    {
        Schema::apply($this->pdo);
        Schema::apply($this->pdo);

        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        sort($tables);
        $this->assertSame(['job_files', 'job_steps', 'jobs'], $tables);

        $idx = $this->pdo->query(
            "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()",
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach (['idx_jobs_owner_token', 'idx_jobs_expires_at', 'idx_jobs_state', 'idx_job_files_job_id', 'idx_job_files_state', 'idx_job_steps_job_file_id', 'idx_job_steps_state'] as $n) {
            $this->assertContains($n, $idx);
        }
        $cols = $this->pdo->query('SHOW COLUMNS FROM jobs')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('started_at', $cols);
        $this->assertContains('finished_at', $cols);

        $engines = $this->pdo->query('SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['InnoDB'], $engines);
    }

    public function testInvalidStateRejectedByCheckConstraint(): void
    {
        $this->expectException(PDOException::class);
        $this->pdo->exec("INSERT INTO jobs (id, created_at, updated_at, state, owner_token, expires_at) VALUES ('x',1,1,'bogus','t',2)");
    }

    public function testInvalidActionAndProgressRejectedByCheckConstraint(): void
    {
        $this->pdo->exec("INSERT INTO jobs (id, created_at, updated_at, state, owner_token, expires_at) VALUES ('j',1,1,'draft','t',2)");
        try {
            $this->pdo->exec("UPDATE jobs SET action = 'bogus' WHERE id = 'j'");
            $this->fail('action tidak valid harus ditolak');
        } catch (PDOException) {
        }
        $this->pdo->exec("INSERT INTO job_files (id, job_id, original_name, stored_name, source_format) VALUES ('f','j','a','b','png')");
        $this->expectException(PDOException::class);
        $this->pdo->exec("UPDATE job_files SET progress = 101 WHERE id = 'f'");
    }

    public function testForeignKeyRejectsOrphanAndCascades(): void
    {
        try {
            $this->pdo->exec("INSERT INTO job_files (id, job_id, original_name, stored_name, source_format) VALUES ('f0','nojob','a','b','png')");
            $this->fail('FK harus menolak yatim');
        } catch (PDOException) {
        }

        $this->pdo->exec("INSERT INTO jobs (id, created_at, updated_at, state, owner_token, expires_at) VALUES ('j',1,1,'draft','t',2)");
        $this->pdo->exec("INSERT INTO job_files (id, job_id, original_name, stored_name, source_format) VALUES ('f','j','a','b','png')");
        $this->pdo->exec("INSERT INTO job_steps (id, job_file_id, step_order, converter_id, from_format, to_format) VALUES ('s','f',1,'c','png','jpg')");
        $this->pdo->exec("DELETE FROM jobs WHERE id = 'j'");

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM job_files')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM job_steps')->fetchColumn());
    }

    public function testDropStatementsRemoveTablesInFkOrder(): void
    {
        foreach (Schema::dropStatements() as $sql) {
            $this->pdo->exec($sql);
        }
        $this->assertSame([], $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    }
}
