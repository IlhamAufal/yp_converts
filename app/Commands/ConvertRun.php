<?php

declare(strict_types=1);

namespace App\Commands;

use App\Domain\Core\ConversionStep;
use App\Domain\Core\OutputPathResolver;
use App\Domain\Core\RoutePlan;
use App\Domain\Infrastructure\FileSniffer;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Services;
use Throwable;

/** Mengonversi satu file lewat RoutePlanner (untuk uji manual tanpa antrean/web). */
class ConvertRun extends BaseCommand
{
    private const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    protected $group       = 'convert';
    protected $name        = 'convert:run';
    protected $description = 'Mengonversi satu file ke format tujuan.';
    protected $usage       = 'convert:run <file> --to <format> [--out <dir>] [--route-only]';
    protected $arguments   = [
        'file' => 'Jalur file input (tidak diubah).',
    ];
    protected $options = [
        '--to'         => 'Format tujuan (mis. pdf, png).',
        '--out'        => 'Folder hasil. Default: folder file input.',
        '--route-only' => 'Hanya tampilkan rute, tanpa eksekusi.',
    ];

    public function run(array $params)
    {
        $file = $params[0] ?? null;
        $to   = CLI::getOption('to');
        if (! is_string($file) || $file === '' || ! is_string($to) || $to === '') {
            CLI::error('Pemakaian: ' . $this->usage);

            return 1;
        }
        if (! is_file($file)) {
            CLI::error("File tidak ditemukan: {$file}");

            return 1;
        }

        $file  = (string) realpath($file);
        $to    = strtolower(ltrim($to, '.'));
        $out   = CLI::getOption('out');
        $outDir = is_string($out) && $out !== '' ? $out : dirname($file);
        if (! is_dir($outDir) && ! @mkdir($outDir, 0755, true) && ! is_dir($outDir)) {
            CLI::error("Folder hasil tidak dapat dibuat: {$outDir}");

            return 1;
        }
        $outDir = (string) realpath($outDir);

        try {
            $sniff = (new FileSniffer())->sniff($file, pathinfo($file, PATHINFO_EXTENSION));
        } catch (Throwable $e) {
            CLI::error($e->getMessage());

            return 1;
        }

        if ($sniff->dangerous) {
            CLI::error('File ditolak (berbahaya): ' . ($sniff->reason ?? $sniff->mime));

            return 1;
        }
        if ($sniff->format === null) {
            CLI::error("Tipe file tidak dikenali (mime: {$sniff->mime}).");

            return 1;
        }

        $from    = $sniff->format;
        $planner = Services::routePlanner();
        $plan    = $planner->plan($from, $to);
        if ($plan === null) {
            CLI::error("Tidak ada rute konversi dari {$from} ke {$to}.");

            return 1;
        }

        CLI::write("Terdeteksi: {$from} ({$sniff->mime})");
        CLI::write('Rute: ' . $this->describe($plan, $from));

        $reason = $planner->unavailableReason($plan);
        if (CLI::getOption('route-only') !== null) {
            if ($reason !== null) {
                CLI::write("Catatan: rute belum dapat dijalankan. {$reason}", 'yellow');
            }

            return 0;
        }
        if ($reason !== null) {
            CLI::error("Converter tidak tersedia. {$reason}");

            return 1;
        }

        return $this->execute($file, $from, $outDir, $plan);
    }

    private function execute(string $file, string $from, string $outDir, RoutePlan $plan): int
    {
        $storage = Services::storageManager();
        $jobId   = $this->newJobId();
        $byId    = [];
        foreach (Services::converters() as $converter) {
            $byId[$converter->id()] = $converter;
        }

        try {
            $workDir = $storage->workDir($jobId);
            $jobOut  = $storage->outDir($jobId);

            // Salin input agar file asli tidak pernah disentuh.
            $current = $workDir . DIRECTORY_SEPARATOR . $storage->newStoredName() . '.' . $from;
            if (! copy($file, $current)) {
                throw new \RuntimeException('Gagal menyalin file input ke folder kerja.');
            }

            $last  = $plan->stepCount() - 1;
            $files = [];
            foreach ($plan->edges as $i => $edge) {
                $stepOut = $i === $last ? $jobOut : $workDir . DIRECTORY_SEPARATOR . 'step' . ($i + 1);
                if (! is_dir($stepOut) && ! mkdir($stepOut, 0700, true) && ! is_dir($stepOut)) {
                    throw new \RuntimeException('Gagal membuat folder langkah: ' . $stepOut);
                }

                CLI::write(sprintf('Langkah %d/%d: %s -> %s (%s)', $i + 1, $plan->stepCount(), $edge->from, $edge->to, $edge->converterId));

                $step  = new ConversionStep($edge->converterId, $edge->from, $edge->to, $current, $stepOut, $workDir);
                $files = $byId[$edge->converterId]->convert($step, static function (int $pct): void {
                });
                if ($files === [] || ! is_file($files[0])) {
                    throw new \RuntimeException("Langkah {$edge->from} -> {$edge->to} tidak menghasilkan file.");
                }
                $current = $files[0];
            }

            $resolver = new OutputPathResolver();
            $taken    = [];
            $results  = [];
            foreach ($files as $produced) {
                if (! is_file($produced)) {
                    continue;
                }
                $name   = $resolver->resolve($outDir, basename($file), pathinfo($produced, PATHINFO_EXTENSION) ?: $plan->edges[$last]->to, $taken);
                $target = $outDir . DIRECTORY_SEPARATOR . $name;
                if (! copy($produced, $target)) {
                    throw new \RuntimeException("Gagal menulis hasil: {$target}");
                }
                $results[] = $target;
            }

            foreach ($results as $path) {
                CLI::write("Output: {$path}", 'green');
            }

            return 0;
        } catch (Throwable $e) {
            CLI::error('Konversi gagal: ' . $e->getMessage());

            return 1;
        } finally {
            try {
                $storage->deleteJob($jobId);
            } catch (Throwable $e) {
                CLI::error('Peringatan: gagal membersihkan folder kerja. ' . $e->getMessage());
            }
        }
    }

    private function describe(RoutePlan $plan, string $from): string
    {
        $parts = [$from];
        $via   = [];
        foreach ($plan->edges as $edge) {
            $parts[] = $edge->to;
            $via[]   = $edge->converterId;
        }

        return implode(' -> ', $parts) . ' via ' . implode(', ', $via) . " (biaya {$plan->totalCost})";
    }

    /** ID 26 karakter Crockford base32 (acak, bukan ULID berurutan waktu). */
    private function newJobId(): string
    {
        $id = '';
        for ($i = 0; $i < 26; $i++) {
            $id .= self::CROCKFORD[random_int(0, 31)];
        }

        return $id;
    }
}
