<?php

declare(strict_types=1);

namespace Tests\Domain\Core;

use App\Domain\Core\ConversionStep;
use App\Domain\Core\JobQueue;
use App\Domain\Core\JobRunner;
use App\Domain\Core\OutputPathResolver;
use App\Domain\Infrastructure\StorageManager;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Domain\Core\Support\CallbackConverter;
use Tests\Domain\Support\MysqlTestDatabase;

final class JobRunnerTest extends TestCase
{
    private const JOB = '01HZ0000000000000000000001';

    private string $tmp;
    private MysqlTestDatabase $db;
    private PDO $pdo;
    private JobQueue $queue;
    private StorageManager $storage;

    /** @var list<float> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        $this->db  = MysqlTestDatabase::createOrSkip();
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jobrunner_' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0700, true);
        $this->pdo = $this->db->connect();
        $this->queue   = new JobQueue($this->pdo);
        $this->storage = new StorageManager($this->tmp . DIRECTORY_SEPARATOR . 'storage');
        $this->sleeps  = [];
    }

    protected function tearDown(): void
    {
        unset($this->queue);
        unset($this->pdo);
        if (isset($this->db)) {
            $this->db->drop();
        }
        if (isset($this->tmp)) {
            $this->rrmdir($this->tmp);
        }
    }

    public function testSingleFileSucceeds(): void
    {
        $this->addFile('f1', 'Report.a', 'hello', [['c1', 'a', 'b']]);
        $conv = new CallbackConverter('c1');

        $state = $this->runJob([$conv]);

        $this->assertSame('done', $state);
        $this->assertSame('done', $this->fileRow('f1')['state']);
        $this->assertSame('Report.b', $this->fileRow('f1')['output_name']);
        $this->assertSame(100, (int) $this->fileRow('f1')['progress']);
        $this->assertSame('hello', file_get_contents($this->storage->outDir(self::JOB) . '/Report.b'));
        $this->assertSame('hello', file_get_contents($this->storage->uploadDir(self::JOB) . '/stored_f1'));
        $this->assertSame('done', $this->stepRow('s_f1_1')['state']);
        $this->assertNotNull($this->stepRow('s_f1_1')['duration_ms']);
        $this->assertWorkCleaned();
    }

    public function testMultiStepChainsOutputs(): void
    {
        $this->addFile('f1', 'doc.a', 'x', [['c1', 'a', 'b'], ['c2', 'b', 'c']]);
        $seen = [];
        $c1   = new CallbackConverter('c1', 0, function (ConversionStep $s) use (&$seen): array {
            $seen[] = $s->inputPath;
            $out    = $s->outputDir . '/o.b';
            file_put_contents($out, file_get_contents($s->inputPath) . '+1');

            return [$out];
        });
        $c2 = new CallbackConverter('c2', 0, function (ConversionStep $s) use (&$seen): array {
            $seen[] = $s->inputPath;
            $out    = $s->outputDir . '/o.c';
            file_put_contents($out, file_get_contents($s->inputPath) . '+2');

            return [$out];
        });

        $this->assertSame('done', $this->runJob([$c1, $c2]));

        $this->assertSame('x+1+2', file_get_contents($this->storage->outDir(self::JOB) . '/doc.c'));
        $this->assertStringContainsString('stored_f1', $seen[0]);
        $this->assertStringContainsString('step1', $seen[1]);
        $this->assertWorkCleaned();
    }

    public function testOneFileFailsOtherSucceeds(): void
    {
        $this->addFile('f1', 'bad.a', 'x', [['c1', 'a', 'b']], 0);
        $this->addFile('f2', 'good.a', 'y', [['c1', 'a', 'b']], 1);
        $conv = new CallbackConverter('c1', 0, function (ConversionStep $s): array {
            if (str_ends_with($s->inputPath, 'stored_f1')) {
                throw new \RuntimeException('boom di ' . $s->inputPath);
            }
            $out = $s->outputDir . '/o.b';
            copy($s->inputPath, $out);

            return [$out];
        });

        $this->runJob([$conv]);

        $f1 = $this->fileRow('f1');
        $this->assertSame('failed', $f1['state']);
        $this->assertStringNotContainsString($this->tmp, (string) $f1['error']);
        $this->assertStringNotContainsString('boom', (string) $f1['error']);
        $this->assertSame('failed', $this->stepRow('s_f1_1')['state']);
        $this->assertSame('done', $this->fileRow('f2')['state']);
        $this->assertFileExists($this->storage->outDir(self::JOB) . '/good.b');
        $this->assertWorkCleaned();
    }

    public function testCancelMidwayCleansUpAndKeepsCanceledState(): void
    {
        $this->addFile('f1', 'one.a', 'x', [['c1', 'a', 'b']], 0);
        $this->addFile('f2', 'two.a', 'y', [['c1', 'a', 'b']], 1);
        $this->addFile('f3', 'three.a', 'z', [['c1', 'a', 'b']], 2);
        $pdo  = $this->pdo;
        $conv = new CallbackConverter('c1', 0, function (ConversionStep $s) use ($pdo): array {
            $out = $s->outputDir . '/o.b';
            copy($s->inputPath, $out);
            if (str_ends_with($s->inputPath, 'stored_f2')) {
                $pdo->exec("UPDATE jobs SET state='canceled' WHERE id='" . self::JOB . "'");
            }

            return [$out];
        });

        $state = $this->runJob([$conv]);

        $this->assertSame('canceled', $state);
        $this->assertSame('canceled', $this->pdo->query("SELECT state FROM jobs WHERE id='" . self::JOB . "'")->fetchColumn());
        $this->assertSame(2, $conv->calls, 'file ketiga tidak boleh dijalankan');
        $this->assertSame([], glob($this->storage->outDir(self::JOB) . '/*') ?: []);
        $this->assertWorkCleaned();
        $this->assertSame('x', file_get_contents($this->storage->uploadDir(self::JOB) . '/stored_f1'));
    }

    public function testWaitsForParallelismSlot(): void
    {
        $this->addFile('f1', 'a.a', 'x', [['c1', 'a', 'b']]);
        // Langkah lain (job lain) sedang memakai satu-satunya slot c1.
        $this->pdo->exec("INSERT INTO jobs (id, created_at, updated_at, state, action, owner_token, expires_at)
            VALUES ('OTHERJOB0001', 1, 1, 'running', 'convert', 't', 9999999999)");
        $this->pdo->exec("INSERT INTO job_files (id, job_id, original_name, stored_name, source_format, state)
            VALUES ('fo', 'OTHERJOB0001', 'o.a', 'so', 'a', 'running')");
        $this->pdo->exec("INSERT INTO job_steps (id, job_file_id, step_order, converter_id, from_format, to_format, state)
            VALUES ('so1', 'fo', 1, 'c1', 'a', 'b', 'running')");

        $pdo  = $this->pdo;
        $conv = new CallbackConverter('c1', 1);

        $state = $this->runJob([$conv], function (float $s) use ($pdo): void {
            $this->sleeps[] = $s;
            if (count($this->sleeps) === 3) {
                $pdo->exec("UPDATE job_steps SET state='done' WHERE id='so1'");
            }
        });

        $this->assertSame('done', $state);
        $this->assertCount(3, $this->sleeps);
        $this->assertSame(1, $conv->calls);
    }

    public function testWaitTimeoutFailsFileWithClearMessage(): void
    {
        $this->addFile('f1', 'a.a', 'x', [['c1', 'a', 'b']]);
        $this->pdo->exec("INSERT INTO jobs (id, created_at, updated_at, state, action, owner_token, expires_at)
            VALUES ('OTHERJOB0001', 1, 1, 'running', 'convert', 't', 9999999999)");
        $this->pdo->exec("INSERT INTO job_files (id, job_id, original_name, stored_name, source_format, state)
            VALUES ('fo', 'OTHERJOB0001', 'o.a', 'so', 'a', 'running')");
        $this->pdo->exec("INSERT INTO job_steps (id, job_file_id, step_order, converter_id, from_format, to_format, state)
            VALUES ('so1', 'fo', 1, 'c1', 'a', 'b', 'running')");
        $conv = new CallbackConverter('c1', 1);

        $this->runJob([$conv], null, 3, 1.0);

        $this->assertSame(0, $conv->calls);
        $this->assertSame('failed', $this->fileRow('f1')['state']);
        $this->assertStringContainsString('Waktu tunggu', (string) $this->fileRow('f1')['error']);
    }

    public function testOutputNameCollisionGetsSuffix(): void
    {
        $this->addFile('f1', 'same.a', 'x', [['c1', 'a', 'b']], 0);
        $this->addFile('f2', 'same.a', 'y', [['c1', 'a', 'b']], 1);

        $this->assertSame('done', $this->runJob([new CallbackConverter('c1')]));

        $this->assertSame('same.b', $this->fileRow('f1')['output_name']);
        $this->assertSame('same (2).b', $this->fileRow('f2')['output_name']);
        $this->assertSame('y', file_get_contents($this->storage->outDir(self::JOB) . '/same (2).b'));
    }

    public function testMergePdfActionFailsFriendly(): void
    {
        $this->addFile('f1', 'a.pdf', 'x', [], 0, 'merge_pdf');
        $conv = new CallbackConverter('c1');

        $this->runJob([$conv]);

        $this->assertSame(0, $conv->calls);
        $this->assertSame('failed', $this->fileRow('f1')['state']);
        $this->assertStringContainsString('Aksi belum didukung', (string) $this->fileRow('f1')['error']);
        $this->assertWorkCleaned();
    }

    // ---- helpers ----

    /**
     * @param list<CallbackConverter> $converters
     */
    private function runJob(array $converters, ?callable $sleep = null, int $maxWait = 300, float $poll = 1.0): string
    {
        $job = $this->queue->claimNext();
        $this->assertNotNull($job, 'claimNext harus mengembalikan job');

        $runner = new JobRunner(
            $this->queue,
            $converters,
            $this->storage,
            new OutputPathResolver(),
            $sleep ?? function (float $s): void {
                $this->sleeps[] = $s;
            },
            null,
            $maxWait,
            $poll,
        );

        return $runner->run($job);
    }

    /** @param list<array{0:string,1:string,2:string}> $steps [converter, from, to] */
    private function addFile(string $id, string $name, string $content, array $steps, int $order = 0, string $action = 'convert'): void
    {
        $exists = $this->pdo->query("SELECT COUNT(*) FROM jobs WHERE id='" . self::JOB . "'")->fetchColumn();
        if ((int) $exists === 0) {
            $stmt = $this->pdo->prepare("INSERT INTO jobs (id, created_at, updated_at, queued_at, state, action, target_format, owner_token, expires_at)
                VALUES (?, 1, 1, 1, 'queued', ?, 'b', 'tok', 9999999999)");
            $stmt->execute([self::JOB, $action]);
        }
        $stmt = $this->pdo->prepare("INSERT INTO job_files (id, job_id, original_name, stored_name, source_format, size, sort_order, state)
            VALUES (?, ?, ?, ?, 'a', ?, ?, 'queued')");
        $stmt->execute([$id, self::JOB, $name, 'stored_' . $id, strlen($content), $order]);
        file_put_contents($this->storage->uploadDir(self::JOB) . '/stored_' . $id, $content);

        foreach ($steps as $n => [$conv, $from, $to]) {
            $stmt = $this->pdo->prepare("INSERT INTO job_steps (id, job_file_id, step_order, converter_id, from_format, to_format)
                VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute(['s_' . $id . '_' . ($n + 1), $id, $n + 1, $conv, $from, $to]);
        }
    }

    /** @return array<string, mixed> */
    private function fileRow(string $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM job_files WHERE id = ?');
        $stmt->execute([$id]);

        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    private function stepRow(string $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM job_steps WHERE id = ?');
        $stmt->execute([$id]);

        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function assertWorkCleaned(): void
    {
        $this->assertSame([], glob($this->storage->workDir(self::JOB) . '/*') ?: [], 'folder work harus kosong');
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $i) {
            if ($i === '.' || $i === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $i;
            is_dir($p) && ! is_link($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
