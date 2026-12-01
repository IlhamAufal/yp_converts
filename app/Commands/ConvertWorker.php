<?php

declare(strict_types=1);

namespace App\Commands;

use App\Domain\Core\JobRunner;
use App\Domain\Core\OutputPathResolver;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;
use Throwable;

/** Worker antrean: mengambil job queued dan menjalankannya. */
class ConvertWorker extends BaseCommand
{
    private const STALE_CHECK_INTERVAL = 60;

    protected $group       = 'convert';
    protected $name        = 'convert:worker';
    protected $description = 'Menjalankan worker antrean konversi.';
    protected $usage       = 'convert:worker [--once] [--max-jobs N] [--sleep S] [--stale S] [--max-memory MB]';
    protected $options     = [
        '--once'       => 'Proses sampai antrean kosong lalu keluar.',
        '--max-jobs'   => 'Keluar setelah memproses N job.',
        '--sleep'      => 'Detik tidur bila antrean kosong. Default 1.',
        '--stale'      => 'Job running lebih lama dari S detik dianggap macet dan dipulihkan. Default 600.',
        '--max-memory' => 'Keluar bersih bila memori melewati MB ini. Default 256.',
    ];

    private bool $stop = false;

    public function run(array $params)
    {
        $once      = CLI::getOption('once') !== null;
        $maxJobs   = $this->intOption('max-jobs', 0);
        $sleep     = max(0.1, (float) ($this->intOption('sleep', 1)));
        $stale     = max(1, $this->intOption('stale', 600));
        $maxMemory = max(16, $this->intOption('max-memory', 256)) * 1024 * 1024;

        $this->installSignals();

        $queue  = Services::jobQueue();
        $runner = new JobRunner(
            $queue,
            Services::converters(),
            Services::storageManager(),
            new OutputPathResolver(),
            null,
            static function (string $m): void {
                CLI::write(date('H:i:s') . ' ' . $m);
            },
            300,
            0.5,
            Services::pdfMergeTool(),
            Services::archiveTool(),
        );

        $this->recover($queue, $stale);
        $lastCheck = time();
        $count     = 0;

        while (! $this->stop) {
            if (time() - $lastCheck >= self::STALE_CHECK_INTERVAL) {
                $this->recover($queue, $stale);
                $lastCheck = time();
            }

            try {
                $job = $queue->claimNext();
            } catch (Throwable $e) {
                CLI::error('Gagal mengambil job: ' . $e->getMessage());
                if ($once) {
                    return 1;
                }
                usleep((int) ($sleep * 1_000_000));
                continue;
            }

            if ($job === null) {
                if ($once) {
                    break;
                }
                usleep((int) ($sleep * 1_000_000));
                continue;
            }

            $id = (string) $job['id'];
            CLI::write(date('H:i:s') . " Memproses job {$id}");
            try {
                $state = $runner->run($job);
                CLI::write(date('H:i:s') . " Job {$id} selesai: {$state}");
            } catch (Throwable $e) {
                CLI::error("Job {$id} error: " . $e->getMessage());
            }

            unset($job);
            gc_collect_cycles();
            $count++;

            if ($maxJobs > 0 && $count >= $maxJobs) {
                break;
            }
            if (memory_get_usage(true) > $maxMemory) {
                CLI::write('Batas memori tercapai, worker keluar untuk di-restart.', 'yellow');
                break;
            }
        }

        CLI::write("Worker berhenti. Job diproses: {$count}");

        return 0;
    }

    private function recover(object $queue, int $stale): void
    {
        try {
            $n = $queue->recoverStale($stale);
            if ($n > 0) {
                CLI::write("Dipulihkan: {$n} job macet.", 'yellow');
            }
        } catch (Throwable $e) {
            CLI::error('Gagal memulihkan job macet: ' . $e->getMessage());
        }
    }

    private function intOption(string $name, int $default): int
    {
        $v = CLI::getOption($name);

        return is_string($v) && ctype_digit($v) ? (int) $v : $default;
    }

    private function installSignals(): void
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal') || ! defined('SIGTERM')) {
            return;
        }
        pcntl_async_signals(true);
        $handler = function (): void {
            $this->stop = true;
        };
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGINT, $handler);
    }
}
