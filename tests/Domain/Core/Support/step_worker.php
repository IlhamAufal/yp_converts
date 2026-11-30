<?php

declare(strict_types=1);

// Dipakai JobQueueTest: argv[1]=stepId, argv[2]=maxParallelism, argv[3]=waktu mulai (microtime float, barrier).
// Mencetak "1" bila startStep berhasil, "0" bila ditolak.
require dirname(__DIR__, 4) . '/vendor/autoload.php';

use App\Domain\Core\JobQueue;
use Tests\Domain\Support\MysqlTestDatabase;

$queue = new JobQueue(MysqlTestDatabase::fromEnv()->connect());
$until = (float) $argv[3];
while (microtime(true) < $until) {
    usleep(500);
}
echo $queue->startStep($argv[1], (int) $argv[2]) ? '1' : '0';
