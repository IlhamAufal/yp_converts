<?php

declare(strict_types=1);

namespace Tests\Domain\Core;

use App\Domain\Core\JobQueue;
use App\Domain\Core\Ulid;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Domain\Support\FlakyPdo;
use Tests\Domain\Support\MysqlTestDatabase;

final class JobQueueTest extends TestCase
{
    private MysqlTestDatabase $db;
    private int $now = 1_000_000;
    private PDO $pdo;
    private JobQueue $q;

    protected function setUp(): void
    {
        $this->db  = MysqlTestDatabase::createOrSkip();
        $this->pdo = $this->db->connect();
        $this->q   = new JobQueue($this->pdo, fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        unset($this->q);
        unset($this->pdo);
        if (isset($this->db)) {
            $this->db->drop();
        }
    }

    /** @return array{0:string,1:list<string>} */
    private function draftWithFiles(string $owner = 'tok', int $files = 1, int $ttl = 3600): array
    {
        $job = $this->q->createDraft($owner, $ttl);
        $ids = [];
        for ($i = 0; $i < $files; $i++) {
            $ids[] = $this->q->addFile($job, "a$i.png", "rnd$i", 'png', 100 + $i, $i);
        }

        return [$job, $ids];
    }

    private function steps(array $fileIds, int $n = 2): array
    {
        $out = [];
        foreach ($fileIds as $fid) {
            $list = [];
            for ($i = 0; $i < $n; $i++) {
                $list[] = ['converterId' => 'im' . $i, 'from' => 'a' . $i, 'to' => 'a' . ($i + 1)];
            }
            $out[$fid] = $list;
        }

        return $out;
    }

    private function queued(string $owner = 'tok', int $files = 1): array
    {
        [$job, $ids] = $this->draftWithFiles($owner, $files);
        $this->q->enqueue($job, 'convert', 'jpg', ['x' => 1], $this->steps($ids));

        return [$job, $ids];
    }

    public function testUlidFormat(): void
    {
        $u = Ulid::generate();
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $u);
        $this->assertNotSame($u, Ulid::generate());
        $this->assertLessThan(Ulid::generate(2_000_000_000_000), Ulid::generate(1_000_000_000_000));
    }

    public function testFullLifecycle(): void
    {
        [$job, $ids] = $this->draftWithFiles('tok', 2);
        $this->assertSame($job, $this->q->findDraft('tok'));

        $this->q->enqueue($job, 'convert', 'jpg', ['k' => 'v'], $this->steps($ids));
        $this->assertNull($this->q->findDraft('tok'));
        $j = $this->q->getJob($job);
        $this->assertSame('queued', $j['state']);
        $this->assertSame('convert', $j['action']);
        $this->assertSame('jpg', $j['target_format']);
        $this->assertSame(['k' => 'v'], json_decode($j['options_json'], true));
        $this->assertSame('queued', $j['files'][0]['state']);
        $this->assertSame([1, 2], array_column($j['files'][0]['steps'], 'step_order'));
        $this->assertSame('pending', $j['files'][0]['steps'][0]['state']);

        $this->now += 5;
        $claimed = $this->q->claimNext();
        $this->assertSame($job, $claimed['id']);
        $this->assertSame('running', $claimed['state']);
        $this->assertSame($this->now, $claimed['started_at']);
        $this->assertNull($this->q->claimNext());

        foreach ($claimed['files'] as $file) {
            foreach ($file['steps'] as $s) {
                $this->assertTrue($this->q->startStep($s['id'], 0));
                $this->q->finishStep($s['id'], true, 12);
            }
            $this->q->setFileProgress($file['id'], 150);
            $this->assertSame(100, $this->q->getJob($job)['files'][0]['progress']);
            $this->q->completeFile($file['id'], 'out.jpg', 77);
        }

        $this->now += 3;
        $this->assertSame('done', $this->q->finishJob($job));
        $j = $this->q->getJob($job);
        $this->assertSame('done', $j['state']);
        $this->assertSame($this->now, $j['finished_at']);
        $this->assertSame('out.jpg', $j['files'][0]['output_name']);
        $this->assertSame(77, $j['files'][0]['output_size']);
        $this->assertSame(12, $j['files'][0]['steps'][0]['duration_ms']);
        $this->assertSame('done', $j['files'][0]['steps'][0]['state']);
    }

    public function testFinishJobFailedAndUnfinished(): void
    {
        [$job, $ids] = $this->queued('tok', 2);
        $this->q->claimNext();
        $this->q->completeFile($ids[0], 'o', 1);

        try {
            $this->q->finishJob($job);
            $this->fail('Seharusnya melempar');
        } catch (RuntimeException) {
            $this->assertSame('running', $this->q->getJob($job)['state']);
        }

        $this->q->failFile($ids[1], 'boom');
        $this->assertSame('failed', $this->q->finishJob($job));
        $this->assertStringContainsString('boom', $this->q->getJob($job)['error']);
    }

    public function testSetFileProgressClampsLow(): void
    {
        [$job, $ids] = $this->queued();
        $this->q->claimNext();
        $this->q->setFileProgress($ids[0], -5);
        $f = $this->q->getJob($job)['files'][0];
        $this->assertSame(0, $f['progress']);
        $this->assertSame('running', $f['state']);
    }

    public function testEnqueueOnlyFromDraftAndValidatesAction(): void
    {
        [$job, $ids] = $this->draftWithFiles();
        try {
            $this->q->enqueue($job, 'bogus', 'jpg', [], $this->steps($ids));
            $this->fail();
        } catch (InvalidArgumentException) {
        }
        $this->assertSame('draft', $this->q->getJob($job)['state']);

        $this->q->enqueue($job, 'archive', null, [], $this->steps($ids));
        $this->expectException(RuntimeException::class);
        $this->q->enqueue($job, 'convert', 'jpg', [], $this->steps($ids));
    }

    public function testEnqueueIsAtomicOnBadFileId(): void
    {
        [$job, $ids] = $this->draftWithFiles();
        $steps = $this->steps($ids) + ['NOPE' => [['converterId' => 'c', 'from' => 'a', 'to' => 'b']]];
        try {
            $this->q->enqueue($job, 'convert', 'jpg', [], $steps);
            $this->fail();
        } catch (InvalidArgumentException) {
        }
        $this->assertSame('draft', $this->q->getJob($job)['state']);
        $this->assertSame([], $this->q->getJob($job)['files'][0]['steps']);
    }

    public function testAddAndRemoveFileOnlyForDraft(): void
    {
        [$job, $ids] = $this->draftWithFiles('tok', 2);
        $this->q->removeFile($job, $ids[0]);
        $this->assertCount(1, $this->q->getJob($job)['files']);

        $this->q->enqueue($job, 'convert', 'jpg', [], $this->steps([$ids[1]]));
        try {
            $this->q->addFile($job, 'x', 'y', 'png', 1);
            $this->fail();
        } catch (RuntimeException) {
        }
        $this->expectException(RuntimeException::class);
        $this->q->removeFile($job, $ids[1]);
    }

    public function testOwnerIsolation(): void
    {
        [$job] = $this->draftWithFiles('alice');
        $this->assertNotNull($this->q->getJobForOwner($job, 'alice'));
        $this->assertNull($this->q->getJobForOwner($job, 'bob'));
        $this->assertNull($this->q->findDraft('bob'));
        $this->assertFalse($this->q->cancel($job, 'bob'));
        $this->assertSame('draft', $this->q->getJob($job)['state']);
        $this->assertNull($this->q->getJob('missing'));
    }

    public function testFindDraftIgnoresExpired(): void
    {
        $job = $this->q->createDraft('tok', 100);
        $this->assertSame($job, $this->q->findDraft('tok'));
        $this->now += 100;
        $this->assertNull($this->q->findDraft('tok'));
    }

    public function testCancel(): void
    {
        [$job] = $this->queued();
        $this->assertFalse($this->q->isCanceled($job));
        $this->assertTrue($this->q->cancel($job, 'tok'));
        $this->assertTrue($this->q->isCanceled($job));
        $this->assertFalse($this->q->cancel($job, 'tok'));
        $this->assertNull($this->q->claimNext());
    }

    public function testCancelRunningJobKeepsCanceledOnFinish(): void
    {
        [$job, $ids] = $this->queued();
        $this->q->claimNext();
        $this->assertTrue($this->q->cancel($job, 'tok'));
        $this->assertTrue($this->q->isCanceled($job));
        $this->q->completeFile($ids[0], 'o', 1);
        $this->assertSame('canceled', $this->q->finishJob($job));
        $this->assertSame('canceled', $this->q->getJob($job)['state']);
    }

    public function testCancelFinalJobReturnsFalse(): void
    {
        [$job, $ids] = $this->queued();
        $this->q->claimNext();
        $this->q->completeFile($ids[0], 'o', 1);
        $this->q->finishJob($job);
        $this->assertFalse($this->q->cancel($job, 'tok'));
        $this->assertTrue($this->q->cancel($this->q->createDraft('tok', 10), 'tok'));
    }

    public function testClaimOldestFirstAcrossTwoConnections(): void
    {
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $this->now++;
            [$ids[]] = $this->queued("o$i");
        }
        $q2 = new JobQueue($this->db->connect(), fn (): int => $this->now);

        $claimed = [];
        for ($i = 0; $i < 6; $i++) {
            $job       = ($i % 2 === 0 ? $this->q : $q2)->claimNext();
            $claimed[] = $job['id'];
        }
        $this->assertSame($ids, $claimed);
        $this->assertNull($q2->claimNext());
        $this->assertNull($this->q->claimNext());
    }

    public function testClaimNextAtomicAcrossProcesses(): void
    {
        $total = 20;
        $ids   = [];
        for ($i = 0; $i < $total; $i++) {
            [$ids[]] = $this->queued("o$i");
        }

        $script = __DIR__ . DIRECTORY_SEPARATOR . 'Support' . DIRECTORY_SEPARATOR . 'claim_worker.php';
        $procs  = [];
        for ($i = 0; $i < 4; $i++) {
            $p = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $this->db->childEnv());
            if (! is_resource($p)) {
                $this->markTestSkipped('proc_open tidak tersedia.');
            }
            $procs[] = [$p, $pipes];
        }

        $claimed = [];
        foreach ($procs as [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), 'Proses anak gagal: ' . $err);
            foreach (array_filter(explode("\n", trim($out))) as $id) {
                $claimed[] = $id;
            }
        }

        $this->assertCount($total, $claimed);
        $this->assertSame($total, count(array_unique($claimed)));
        sort($claimed);
        sort($ids);
        $this->assertSame($ids, $claimed);
    }

    public function testStartStepRespectsMaxParallelism(): void
    {
        [$job, $ids] = $this->queued('tok', 2);
        $claimed = $this->q->claimNext();
        $s1 = $claimed['files'][0]['steps'][0]['id'];
        $s2 = $claimed['files'][1]['steps'][0]['id'];
        $this->assertSame('im0', $claimed['files'][1]['steps'][0]['converter_id']);

        $this->assertTrue($this->q->startStep($s1, 1));
        $this->assertFalse($this->q->startStep($s2, 1));
        $this->assertSame('pending', $this->q->getJob($job)['files'][1]['steps'][0]['state']);
        $this->assertFalse($this->q->startStep($s1, 0), 'step yang sudah running tidak boleh dimulai lagi');

        $this->assertTrue($this->q->startStep($s2, 0), 'tanpa batas selalu boleh');
        $this->q->finishStep($s1, true, 1);
        $this->q->finishStep($s2, false, 1);
        $this->assertSame('failed', $this->q->getJob($job)['files'][1]['steps'][0]['state']);

        $other = $claimed['files'][0]['steps'][1]['id']; // converter im1 berbeda
        $this->assertTrue($this->q->startStep($other, 1));
    }

    public function testRecoverStaleWithFakeClock(): void
    {
        [$job, $ids] = $this->queued();
        $claimed = $this->q->claimNext();
        $step = $claimed['files'][0]['steps'][0]['id'];
        $this->q->startStep($step, 1);
        $this->q->setFileProgress($ids[0], 40);

        $this->now += 100;
        $this->assertSame(0, $this->q->recoverStale(300));

        $this->now += 300;
        $this->assertSame(1, $this->q->recoverStale(300));
        $j = $this->q->getJob($job);
        $this->assertSame('queued', $j['state']);
        $this->assertSame('queued', $j['files'][0]['state']);
        $this->assertSame(0, $j['files'][0]['progress']);
        $this->assertSame('pending', $j['files'][0]['steps'][0]['state']);
        $this->assertSame($this->now, $j['updated_at']);

        $this->assertSame($job, $this->q->claimNext()['id']);
        $this->assertSame(0, $this->q->recoverStale(300), 'job yang baru diklaim tidak basi');
    }

    public function testWritesRefreshUpdatedAtSoActiveJobIsNotStale(): void
    {
        [$job, $ids] = $this->queued();
        $this->q->claimNext();
        $this->now += 250;
        $this->q->setFileProgress($ids[0], 10);
        $this->now += 250;
        $this->assertSame(0, $this->q->recoverStale(300));
    }

    public function testHeartbeatKeepsLongRunningStepAlive(): void
    {
        [$job] = $this->queued();
        $this->q->claimNext();
        // Langkah lambat tanpa laporan progres, hanya heartbeat dari cancel probe.
        for ($i = 0; $i < 4; $i++) {
            $this->now += 200;
            $this->q->heartbeat($job);
        }
        $this->assertSame(0, $this->q->recoverStale(300));
        $this->assertSame('running', $this->q->getJob($job)['state']);
    }

    public function testHeartbeatIgnoresJobThatIsNotRunning(): void
    {
        [$job] = $this->queued();
        $before = $this->q->getJob($job)['updated_at'];
        $this->now += 500;
        $this->q->heartbeat($job);
        $this->assertSame($before, $this->q->getJob($job)['updated_at'], 'hanya job running yang diperbarui');
    }

    public function testExpiredJobIdsAndDeleteCascade(): void
    {
        $draft = $this->q->createDraft('a', 50);
        [$job, $ids] = $this->queued('b');
        $this->assertSame([], $this->q->expiredJobIds());

        $this->now += 3600; // queued() memakai ttl 3600
        $expired = $this->q->expiredJobIds();
        $this->assertContains($draft, $expired);
        $this->assertContains($job, $expired);

        $this->q->deleteJob($job);
        $this->assertNull($this->q->getJob($job));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM job_files')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM job_steps')->fetchColumn());
        $this->assertNotContains($job, $this->q->expiredJobIds());
    }

    public function testCountByState(): void
    {
        $this->queued('a');
        $this->queued('b');
        $this->q->createDraft('c', 10);
        $this->q->claimNext();

        $c = $this->q->countByState();
        $this->assertSame(1, $c['draft']);
        $this->assertSame(1, $c['queued']);
        $this->assertSame(1, $c['running']);
        $this->assertSame(0, $c['done']);
        $this->assertSame(0, $c['failed']);
        $this->assertSame(0, $c['canceled']);
    }

    public function testIsCanceledForMissingJob(): void
    {
        $this->assertTrue($this->q->isCanceled('missing'));
    }

    public function testStartStepParallelismHoldsAcrossProcesses(): void
    {
        $files = 8;
        $limit = 3;
        [, $ids] = $this->queued('tok', $files);
        $claimed = $this->q->claimNext();
        $stepIds = [];
        foreach ($claimed['files'] as $f) {
            $stepIds[] = $f['steps'][0]['id']; // semua converter 'im0'
        }

        $script  = __DIR__ . DIRECTORY_SEPARATOR . 'Support' . DIRECTORY_SEPARATOR . 'step_worker.php';
        $startAt = microtime(true) + 2.5; // barrier: semua anak memanggil startStep bersamaan
        $procs   = [];
        foreach ($stepIds as $sid) {
            $p = proc_open([PHP_BINARY, $script, $sid, (string) $limit, (string) $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $this->db->childEnv());
            if (! is_resource($p)) {
                $this->markTestSkipped('proc_open tidak tersedia.');
            }
            $procs[] = [$p, $pipes];
        }

        $granted = 0;
        foreach ($procs as [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), 'Proses anak gagal: ' . $err);
            $granted += (int) $out;
        }

        $this->assertSame($limit, $granted);
        $running = (int) $this->pdo->query("SELECT COUNT(*) FROM job_steps WHERE state = 'running'")->fetchColumn();
        $this->assertSame($limit, $running);
        // kunci GET_LOCK harus sudah lepas: koneksi lain bisa mengambilnya langsung
        $this->assertSame(1, (int) $this->db->connect()->query("SELECT GET_LOCK('yp_step_" . md5('im0') . "', 0)")->fetchColumn());
    }

    public function testStartStepReleasesLockEvenWhenRejected(): void
    {
        [, $ids] = $this->queued('tok', 2);
        $claimed = $this->q->claimNext();
        $s1      = $claimed['files'][0]['steps'][0]['id'];
        $s2      = $claimed['files'][1]['steps'][0]['id'];
        $this->assertTrue($this->q->startStep($s1, 1));
        $this->assertFalse($this->q->startStep($s2, 1));

        $other = $this->db->connect();
        $this->assertSame(1, (int) $other->query("SELECT GET_LOCK('yp_step_" . md5('im0') . "', 0)")->fetchColumn());
    }

    public function testTransactionRetriesOnDeadlockThenSucceeds(): void
    {
        [$job] = $this->queued();
        [$q, $pdo] = $this->flakyQueue();

        $pdo->failures = 2; // 2 gagal (SQLSTATE 40001 / 1213), percobaan ke-3 berhasil
        $this->assertTrue($q->cancel($job, 'tok'));
        $this->assertSame(2, $pdo->attempts);
        $this->assertTrue($q->isCanceled($job));
    }

    public function testTransactionRetriesOnLockWaitTimeout(): void
    {
        [$job] = $this->queued();
        [$q, $pdo] = $this->flakyQueue();

        $pdo->sqlState    = 'HY000';
        $pdo->driverError = 1205;
        $pdo->failures    = 1;
        $this->assertTrue($q->cancel($job, 'tok'));
        $this->assertSame(1, $pdo->attempts);
    }

    public function testTransactionGivesUpAfterThreeAttemptsAndRollsBack(): void
    {
        [$job] = $this->queued();
        [$q, $pdo] = $this->flakyQueue();

        $pdo->failures = 5;
        try {
            $q->cancel($job, 'tok');
            $this->fail('Seharusnya melempar PDOException');
        } catch (\PDOException $e) {
            $this->assertSame(1213, $e->errorInfo[1]);
        }
        $this->assertSame(3, $pdo->attempts, 'maksimal 3 percobaan');
        $this->assertSame('queued', $this->q->getJob($job)['state']);

        // koneksi tidak tertinggal di tengah transaksi: operasi berikutnya normal
        $pdo->failures = 0;
        $this->assertTrue($q->cancel($job, 'tok'));
    }

    public function testNonRetryableErrorIsNotRetried(): void
    {
        [$job] = $this->queued();
        [$q, $pdo] = $this->flakyQueue();

        $pdo->sqlState    = '23000';
        $pdo->driverError = 1062;
        $pdo->failures    = 2;
        try {
            $q->cancel($job, 'tok');
            $this->fail('Seharusnya melempar PDOException');
        } catch (\PDOException) {
        }
        $this->assertSame(1, $pdo->attempts);
    }

    /** @return array{0:JobQueue, 1:FlakyPdo} */
    private function flakyQueue(): array
    {
        $cfg = $this->db->childEnv();
        $pdo = new FlakyPdo(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['YP_TEST_DB_HOST'], $cfg['YP_TEST_DB_PORT'], $cfg['YP_TEST_DB_NAME']),
            $cfg['YP_TEST_DB_USER'],
            $cfg['YP_TEST_DB_PASS'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
        );

        return [new JobQueue($pdo, fn (): int => $this->now), $pdo];
    }
}
