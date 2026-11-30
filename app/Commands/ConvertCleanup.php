<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\ConverterApp;
use Config\Services;
use Throwable;

/** Menghapus job kedaluwarsa beserta foldernya, dan folder yatim. */
class ConvertCleanup extends BaseCommand
{
    private const ORPHAN_MIN_AGE = 3600;

    protected $group       = 'convert';
    protected $name        = 'convert:cleanup';
    protected $description = 'Membersihkan job kedaluwarsa dan folder yatim.';
    protected $usage       = 'convert:cleanup [--dry-run]';
    protected $options     = [
        '--dry-run' => 'Hanya tampilkan yang akan dihapus.',
    ];

    public function run(array $params)
    {
        $dry     = CLI::getOption('dry-run') !== null;
        $queue   = Services::jobQueue();
        $storage = Services::storageManager();
        $pdo     = Services::jobDatabase();
        $prefix  = $dry ? '[dry-run] ' : '';

        $deleted = 0;
        $failed  = 0;

        try {
            $expired = $queue->expiredJobIds();
        } catch (Throwable $e) {
            CLI::error('Gagal membaca daftar job kedaluwarsa: ' . $e->getMessage());

            return 1;
        }

        foreach ($expired as $id) {
            $id = (string) $id;
            if ($dry) {
                CLI::write("{$prefix}Job kedaluwarsa: {$id}");
                $deleted++;
                continue;
            }
            try {
                $storage->deleteJob($id);
                $queue->deleteJob($id);
                $deleted++;
            } catch (Throwable $e) {
                $failed++;
                CLI::error("Gagal menghapus job {$id}: " . $e->getMessage());
            }
        }

        // Folder yatim: ada di storage tetapi tidak punya baris job, dan sudah lewat 1 jam.
        $orphans = 0;
        $base    = rtrim((string) config(ConverterApp::class)->storageBase, '/\\');
        $newest  = [];
        foreach (['upload', 'work', 'out'] as $kind) {
            $dir = $base . DIRECTORY_SEPARATOR . $kind;
            if (! is_dir($dir)) {
                continue;
            }
            foreach (scandir($dir) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $mtime         = (int) @filemtime($dir . DIRECTORY_SEPARATOR . $name);
                $newest[$name] = max($newest[$name] ?? 0, $mtime);
            }
        }

        $exists = $pdo->prepare('SELECT 1 FROM jobs WHERE id = ?');
        foreach ($newest as $name => $mtime) {
            $name = (string) $name;
            if (time() - $mtime < self::ORPHAN_MIN_AGE) {
                continue;
            }
            try {
                $storage->validateJobId($name);
                $exists->execute([$name]);
                if ($exists->fetchColumn() !== false) {
                    continue;
                }
                $exists->closeCursor();
                CLI::write("{$prefix}Folder yatim: {$name}");
                if (! $dry) {
                    $storage->deleteJob($name);
                }
                $orphans++;
            } catch (Throwable $e) {
                $failed++;
                CLI::error("Gagal memproses folder {$name}: " . $e->getMessage());
            }
        }

        $verb = $dry ? 'akan dihapus' : 'dihapus';
        CLI::write("Ringkasan: job {$verb}: {$deleted}, folder yatim {$verb}: {$orphans}, gagal: {$failed}");

        return $failed > 0 ? 1 : 0;
    }
}
