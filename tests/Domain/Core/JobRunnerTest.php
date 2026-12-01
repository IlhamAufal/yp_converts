<?php

declare(strict_types=1);

namespace Tests\Domain\Core;

use App\Domain\Core\ConversionCanceled;
use App\Domain\Core\ConversionStep;
use App\Domain\Core\JobQueue;
use App\Domain\Core\JobRunner;
use App\Domain\Core\OutputPathResolver;
use App\Domain\Engines\ArchiveTool;
use App\Domain\Engines\PdfMergeTool;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessRunner;
use App\Domain\Infrastructure\StorageManager;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Domain\Core\Support\CallbackConverter;
use Tests\Domain\Core\Support\FakeArchiveTool;
use Tests\Domain\Core\Support\FakeMergeTool;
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
        // Tanpa PdfMergeTool terpasang: gagal ramah, tanpa bocor path.
        $this->addFile('f1', 'a.pdf', 'x', [], 0, 'merge_pdf', 'pdf', null, 'pdf');
        $conv = new CallbackConverter('c1');

        $this->assertSame('failed', $this->runJob([$conv]));

        $this->assertSame(0, $conv->calls);
        $this->assertSame('failed', $this->fileRow('f1')['state']);
        $this->assertStringContainsString('belum tersedia', (string) $this->fileRow('f1')['error']);
        $this->assertStringNotContainsString($this->tmp, (string) $this->fileRow('f1')['error']);
        $this->assertWorkCleaned();
    }

    public function testMergePdfFollowsOptionsOrderAndWritesOneOutput(): void
    {
        $this->addGroup('merge_pdf', 'pdf', ['f1' => 'A', 'f2' => 'B', 'f3' => 'C'], '{"order":["f3","f1","f2"]}');
        $merge = new FakeMergeTool();

        $this->assertSame('done', $this->runJob([], merge: $merge));

        $this->assertSame('CAB', file_get_contents($this->storage->outDir(self::JOB) . '/gabungan.pdf'));
        $this->assertNotNull($merge->isCanceled, 'isCanceled harus disuntik ke tool');
        // Konvensi: file pertama (sort_order) membawa output; yang lain selesai tanpa output.
        $this->assertSame(['done', 'gabungan.pdf', 3], [$this->fileRow('f1')['state'], $this->fileRow('f1')['output_name'], (int) $this->fileRow('f1')['output_size']]);
        foreach (['f2', 'f3'] as $id) {
            $this->assertSame('done', $this->fileRow($id)['state']);
            $this->assertNull($this->fileRow($id)['output_name']);
            $this->assertSame(100, (int) $this->fileRow($id)['progress']);
        }
        $this->assertSame(['gabungan.pdf'], array_map('basename', glob($this->storage->outDir(self::JOB) . '/*') ?: []));
        $this->assertWorkCleaned();
    }

    public function testMergePdfDefaultsToSortOrder(): void
    {
        $this->addGroup('merge_pdf', 'pdf', ['f1' => 'A', 'f2' => 'B', 'f3' => 'C']);

        $this->assertSame('done', $this->runJob([], merge: new FakeMergeTool()));
        $this->assertSame('ABC', file_get_contents($this->storage->outDir(self::JOB) . '/gabungan.pdf'));
    }

    public function testMergePdfRejectsInvalidOrderAndNonPdf(): void
    {
        $this->addGroup('merge_pdf', 'pdf', ['f1' => 'A', 'f2' => 'B'], '{"order":["f1","f1"]}');
        $merge = new FakeMergeTool();

        $this->assertSame('failed', $this->runJob([], merge: $merge));
        $this->assertSame(0, $merge->calls);
        $this->assertSame('failed', $this->fileRow('f1')['state']);
        $this->assertStringContainsString('Urutan', (string) $this->fileRow('f1')['error']);
        $this->assertSame([], glob($this->storage->outDir(self::JOB) . '/*') ?: []);
    }

    public function testMergePdfRejectsNonPdfSource(): void
    {
        $this->addGroup('merge_pdf', 'pdf', ['f1' => 'A', 'f2' => 'B']);
        $this->pdo->exec("UPDATE job_files SET source_format='png' WHERE id='f2'");
        $merge = new FakeMergeTool();

        $this->assertSame('failed', $this->runJob([], merge: $merge));
        $this->assertSame(0, $merge->calls);
        $this->assertStringContainsString('PDF', (string) $this->fileRow('f2')['error']);
    }

    public function testMergeFailureIsFriendlyWithoutPathAndRemovesPartial(): void
    {
        $this->addGroup('merge_pdf', 'pdf', ['f1' => 'A', 'f2' => 'B']);
        $merge = new FakeMergeTool(function (array $in, string $out): void {
            file_put_contents($out, 'parsial');
            throw new \RuntimeException('gs gagal di ' . $out);
        });

        $this->assertSame('failed', $this->runJob([], merge: $merge));

        $err = (string) $this->fileRow('f1')['error'];
        $this->assertStringContainsString('Penggabungan PDF gagal', $err);
        $this->assertStringNotContainsString($this->tmp, $err);
        $this->assertSame([], glob($this->storage->outDir(self::JOB) . '/*') ?: []);
        $this->assertWorkCleaned();
    }

    public function testMergeCanceledViaExceptionIsNotFailure(): void
    {
        $this->addGroup('merge_pdf', 'pdf', ['f1' => 'A', 'f2' => 'B']);
        $pdo   = $this->pdo;
        $merge = new FakeMergeTool(function (array $in, string $out) use ($pdo): void {
            file_put_contents($out, 'parsial');
            $pdo->exec("UPDATE jobs SET state='canceled' WHERE id='" . self::JOB . "'");
            throw new ConversionCanceled();
        });

        $this->assertSame('canceled', $this->runJob([], merge: $merge));

        $this->assertSame('canceled', $this->pdo->query("SELECT state FROM jobs WHERE id='" . self::JOB . "'")->fetchColumn());
        $this->assertNull($this->pdo->query("SELECT error FROM jobs WHERE id='" . self::JOB . "'")->fetchColumn() ?: null);
        foreach (['f1', 'f2'] as $id) {
            $this->assertNotSame('failed', $this->fileRow($id)['state']);
            $this->assertNull($this->fileRow($id)['error']);
        }
        $this->assertSame([], glob($this->storage->outDir(self::JOB) . '/*') ?: [], 'output parsial dibersihkan');
        $this->assertWorkCleaned();
    }

    public function testArchiveZipCreatesSingleZipWithSafeUniqueNames(): void
    {
        $this->addGroup('archive', 'zip', ['f1' => 'isi-1', 'f2' => 'isi-2'], '{}', ['f1' => 'laporan.txt', 'f2' => 'laporan.txt']);

        $this->assertSame('done', $this->runJob([], archive: $this->realArchive()));

        $zipPath = $this->storage->outDir(self::JOB) . '/arsip.zip';
        $this->assertFileExists($zipPath);
        $this->assertSame(['arsip.zip'], array_map('basename', glob($this->storage->outDir(self::JOB) . '/*') ?: []));
        $this->assertSame(['laporan (2).txt' => 'isi-2', 'laporan.txt' => 'isi-1'], $this->zipContents($zipPath));
        $this->assertSame(['done', 'arsip.zip'], [$this->fileRow('f1')['state'], $this->fileRow('f1')['output_name']]);
        $this->assertSame(filesize($zipPath), (int) $this->fileRow('f1')['output_size']);
        $this->assertNull($this->fileRow('f2')['output_name']);
        $this->assertWorkCleaned();
    }

    public function testArchiveFormatFromOptionsWhenTargetMissing(): void
    {
        $this->addGroup('archive', 'zip', ['f1' => 'x'], '{"format":"7z"}');
        $this->pdo->exec("UPDATE jobs SET target_format=NULL WHERE id='" . self::JOB . "'");
        $archive = new FakeArchiveTool();

        $this->assertSame('done', $this->runJob([], archive: $archive));
        $this->assertSame('7z', $archive->format);
        $this->assertSame('arsip.7z', $this->fileRow('f1')['output_name']);
        $this->assertNotNull($archive->isCanceled);
    }

    public function testArchiveRejectsUnknownFormat(): void
    {
        $this->addGroup('archive', 'rar', ['f1' => 'x']);

        $this->assertSame('failed', $this->runJob([], archive: $this->realArchive()));
        $this->assertStringContainsString('Format arsip', (string) $this->fileRow('f1')['error']);
    }

    public function testMultiOutputStepIsPackedIntoZip(): void
    {
        $this->addFile('f1', 'Dokumen.a', 'x', [['c1', 'a', 'b']]);
        $conv = new CallbackConverter('c1', 0, function (ConversionStep $s): array {
            $this->assertNotNull($s->isCanceled, 'isCanceled harus disuntik ke ConversionStep');
            $out = [];
            foreach ([1, 2, 3] as $i) {
                $out[] = $p = $s->outputDir . "/page-$i.png";
                file_put_contents($p, "halaman $i");
            }

            return $out;
        });

        $this->assertSame('done', $this->runJob([$conv], archive: $this->realArchive()));

        $this->assertSame('Dokumen.zip', $this->fileRow('f1')['output_name']);
        $zipPath = $this->storage->outDir(self::JOB) . '/Dokumen.zip';
        $this->assertSame(
            ['Dokumen-001.png' => 'halaman 1', 'Dokumen-002.png' => 'halaman 2', 'Dokumen-003.png' => 'halaman 3'],
            $this->zipContents($zipPath),
        );
        $this->assertSame(['Dokumen.zip'], array_map('basename', glob($this->storage->outDir(self::JOB) . '/*') ?: []));
        $this->assertWorkCleaned();
    }

    public function testMultiOutputWithoutArchiveToolFailsFriendly(): void
    {
        $this->addFile('f1', 'Dokumen.a', 'x', [['c1', 'a', 'b']]);
        $conv = new CallbackConverter('c1', 0, function (ConversionStep $s): array {
            $out = [];
            foreach ([1, 2] as $i) {
                $out[] = $p = $s->outputDir . "/p$i.png";
                file_put_contents($p, 'x');
            }

            return $out;
        });

        $this->assertSame('failed', $this->runJob([$conv]));
        $this->assertSame('failed', $this->fileRow('f1')['state']);
        $this->assertStringNotContainsString($this->tmp, (string) $this->fileRow('f1')['error']);
    }

    public function testConversionCanceledExceptionIsCancelNotFailure(): void
    {
        $this->addFile('f1', 'one.a', 'x', [['c1', 'a', 'b']], 0);
        $this->addFile('f2', 'two.a', 'y', [['c1', 'a', 'b']], 1);
        $pdo  = $this->pdo;
        $conv = new CallbackConverter('c1', 0, function (ConversionStep $s) use ($pdo): array {
            $pdo->exec("UPDATE jobs SET state='canceled' WHERE id='" . self::JOB . "'");
            file_put_contents($s->outputDir . '/parsial.b', 'p');

            throw new ConversionCanceled();
        });

        $this->assertSame('canceled', $this->runJob([$conv]));

        $this->assertSame(1, $conv->calls, 'file kedua tidak boleh dijalankan');
        $this->assertSame('canceled', $this->pdo->query("SELECT state FROM jobs WHERE id='" . self::JOB . "'")->fetchColumn());
        foreach (['f1', 'f2'] as $id) {
            $this->assertNotSame('failed', $this->fileRow($id)['state']);
            $this->assertNull($this->fileRow($id)['error']);
        }
        $this->assertSame([], glob($this->storage->outDir(self::JOB) . '/*') ?: []);
        $this->assertWorkCleaned();
    }

    public function testIsCanceledClosureReflectsQueueState(): void
    {
        $this->addFile('f1', 'one.a', 'x', [['c1', 'a', 'b']]);
        $pdo  = $this->pdo;
        $seen = [];
        $conv = new CallbackConverter('c1', 0, function (ConversionStep $s) use ($pdo, &$seen): array {
            $seen[] = ($s->isCanceled)();
            $pdo->exec("UPDATE jobs SET state='canceled' WHERE id='" . self::JOB . "'");
            $seen[] = ($s->isCanceled)();
            $out = $s->outputDir . '/o.b';
            copy($s->inputPath, $out);

            return [$out];
        });

        $this->assertSame('canceled', $this->runJob([$conv]));
        $this->assertSame([false, true], $seen);
        $this->assertSame([], glob($this->storage->outDir(self::JOB) . '/*') ?: []);
    }

    // ---- helpers ----

    /**
     * @param list<CallbackConverter> $converters
     */
    private function runJob(array $converters, ?callable $sleep = null, int $maxWait = 300, float $poll = 1.0, ?PdfMergeTool $merge = null, ?ArchiveTool $archive = null): string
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
            $merge,
            $archive,
            0.0,
        );

        return $runner->run($job);
    }

    /** @param list<array{0:string,1:string,2:string}> $steps [converter, from, to] */
    private function addFile(string $id, string $name, string $content, array $steps, int $order = 0, string $action = 'convert', string $source = 'a', ?string $optionsJson = null, string $target = 'b'): void
    {
        $exists = $this->pdo->query("SELECT COUNT(*) FROM jobs WHERE id='" . self::JOB . "'")->fetchColumn();
        if ((int) $exists === 0) {
            $stmt = $this->pdo->prepare("INSERT INTO jobs (id, created_at, updated_at, queued_at, state, action, target_format, options_json, owner_token, expires_at)
                VALUES (?, 1, 1, 1, 'queued', ?, ?, ?, 'tok', 9999999999)");
            $stmt->execute([self::JOB, $action, $target, $optionsJson]);
        }
        $stmt = $this->pdo->prepare("INSERT INTO job_files (id, job_id, original_name, stored_name, source_format, size, sort_order, state)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'queued')");
        $stmt->execute([$id, self::JOB, $name, 'stored_' . $id, $source, strlen($content), $order]);
        file_put_contents($this->storage->uploadDir(self::JOB) . '/stored_' . $id, $content);

        foreach ($steps as $n => [$conv, $from, $to]) {
            $stmt = $this->pdo->prepare("INSERT INTO job_steps (id, job_file_id, step_order, converter_id, from_format, to_format)
                VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute(['s_' . $id . '_' . ($n + 1), $id, $n + 1, $conv, $from, $to]);
        }
    }

    /**
     * Job aksi gabungan (tanpa job_steps).
     *
     * @param array<string, string> $contents fileId => isi (urutan = sort_order)
     * @param array<string, string> $names    fileId => nama asli (default "<id>.pdf")
     */
    private function addGroup(string $action, string $target, array $contents, ?string $optionsJson = null, array $names = []): void
    {
        $i = 0;
        foreach ($contents as $id => $content) {
            $this->addFile((string) $id, $names[$id] ?? ($id . '.pdf'), $content, [], $i++, $action, $action === 'merge_pdf' ? 'pdf' : 'txt', $optionsJson, $target);
        }
    }

    private function realArchive(): ArchiveTool
    {
        if (! extension_loaded('zip')) {
            $this->markTestSkipped('Ekstensi zip tidak terpasang.');
        }
        $runner = new ProcessRunner();

        return new ArchiveTool(new EngineEnvironment([], $runner), $runner);
    }

    /** @return array<string, string> nama entri => isi, diurutkan menurut nama */
    private function zipContents(string $path): array
    {
        $za = new \ZipArchive();
        $this->assertTrue($za->open($path));
        $out = [];
        for ($i = 0; $i < $za->numFiles; $i++) {
            $out[(string) $za->getNameIndex($i)] = (string) $za->getFromIndex($i);
        }
        $za->close();
        ksort($out);

        return $out;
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
