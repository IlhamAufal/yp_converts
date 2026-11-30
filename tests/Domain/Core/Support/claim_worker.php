<?php

declare(strict_types=1);

// Dipakai JobQueueTest: klaim job sampai antrean kosong, cetak id yang diklaim (satu per baris).
// Kredensial/DB diterima lewat env YP_TEST_DB_* (lihat MysqlTestDatabase::childEnv()).
require dirname(__DIR__, 4) . '/vendor/autoload.php';

use App\Domain\Core\JobQueue;
use Tests\Domain\Support\MysqlTestDatabase;

$queue = new JobQueue(MysqlTestDatabase::fromEnv()->connect());
while (($job = $queue->claimNext()) !== null) {
    echo $job['id'], "\n";
}
