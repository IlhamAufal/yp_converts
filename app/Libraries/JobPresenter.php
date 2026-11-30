<?php

declare(strict_types=1);

namespace App\Libraries;

/** Mengubah baris job dari JobQueue menjadi JobSummary kontrak API. */
final class JobPresenter
{
    /**
     * @param array<string,mixed> $job hasil JobQueue::getJob
     *
     * @return array<string,mixed>
     */
    public static function summary(array $job): array
    {
        $files = [];
        foreach ((array) ($job['files'] ?? []) as $f) {
            $files[] = self::file($f);
        }

        $progress = 0;
        if ($files !== []) {
            $progress = (int) round(array_sum(array_column($files, 'progress')) / count($files));
        }

        return [
            'id'            => (string) $job['id'],
            'state'         => (string) $job['state'],
            'action'        => $job['action'] === null ? null : (string) $job['action'],
            'target_format' => $job['target_format'] === null ? null : (string) $job['target_format'],
            'progress'      => $progress,
            'error'         => self::scrub($job['error'] ?? null),
            'expires_at'    => (int) $job['expires_at'],
            'files'         => $files,
        ];
    }

    /**
     * Ringkasan untuk daftar (baris dari JobQueue::listByOwner).
     *
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    public static function listItem(array $row): array
    {
        return [
            'id'            => (string) $row['id'],
            'state'         => (string) $row['state'],
            'action'        => $row['action'] === null ? null : (string) $row['action'],
            'target_format' => $row['target_format'] === null ? null : (string) $row['target_format'],
            'progress'      => (int) round((float) $row['progress']),
            'expires_at'    => (int) $row['expires_at'],
            'files_count'   => (int) $row['files_count'],
        ];
    }

    /**
     * @param array<string,mixed> $f
     *
     * @return array<string,mixed>
     */
    private static function file(array $f): array
    {
        $done = $f['state'] === 'done';

        return [
            'id'            => (string) $f['id'],
            'name'          => (string) $f['original_name'],
            'source_format' => (string) $f['source_format'],
            'state'         => (string) $f['state'],
            'progress'      => (int) $f['progress'],
            'error'         => self::scrub($f['error'] ?? null),
            'output_name'   => $done && $f['output_name'] !== null ? (string) $f['output_name'] : null,
            'output_size'   => $done && $f['output_size'] !== null ? (int) $f['output_size'] : null,
            'step'          => self::currentStep((array) ($f['steps'] ?? [])),
        ];
    }

    /**
     * Langkah aktif = langkah pertama yang belum selesai; null bila semua selesai / tidak ada langkah.
     *
     * @param list<array<string,mixed>> $steps
     *
     * @return array{index:int,total:int,from:string,to:string}|null
     */
    private static function currentStep(array $steps): ?array
    {
        $total = count($steps);
        foreach (array_values($steps) as $i => $s) {
            if ($s['state'] !== 'done') {
                return ['index' => $i + 1, 'total' => $total, 'from' => (string) $s['from_format'], 'to' => (string) $s['to_format']];
            }
        }

        return null;
    }

    /** Pesan error disimpan JobRunner dalam bahasa ramah; sebagai jaring pengaman buang path server. */
    private static function scrub(mixed $msg): ?string
    {
        return is_string($msg) && $msg !== '' ? PublicText::scrub($msg) : null;
    }
}
