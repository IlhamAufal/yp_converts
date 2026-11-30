<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use PDO;

/**
 * Satu-satunya sumber skema database converter.
 * Waktu disimpan sebagai integer epoch detik UTC.
 */
final class Schema
{
    /** @return list<string> */
    public static function statements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS jobs (
                id            TEXT PRIMARY KEY,
                created_at    INTEGER NOT NULL,
                updated_at    INTEGER NOT NULL,
                queued_at     INTEGER NULL,
                started_at    INTEGER NULL,
                finished_at   INTEGER NULL,
                state         TEXT NOT NULL DEFAULT \'draft\'
                              CHECK (state IN (\'draft\',\'queued\',\'running\',\'done\',\'failed\',\'canceled\')),
                action        TEXT NULL
                              CHECK (action IS NULL OR action IN (\'convert\',\'merge_pdf\',\'archive\')),
                target_format TEXT NULL,
                options_json  TEXT NULL,
                owner_token   TEXT NOT NULL,
                expires_at    INTEGER NOT NULL,
                error         TEXT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_jobs_owner_token ON jobs (owner_token)',
            'CREATE INDEX IF NOT EXISTS idx_jobs_expires_at ON jobs (expires_at)',
            'CREATE INDEX IF NOT EXISTS idx_jobs_state ON jobs (state, queued_at)',

            'CREATE TABLE IF NOT EXISTS job_files (
                id            TEXT PRIMARY KEY,
                job_id        TEXT NOT NULL REFERENCES jobs (id) ON DELETE CASCADE,
                original_name TEXT NOT NULL,
                stored_name   TEXT NOT NULL,
                source_format TEXT NOT NULL,
                size          INTEGER NOT NULL DEFAULT 0,
                sort_order    INTEGER NOT NULL DEFAULT 0,
                state         TEXT NOT NULL DEFAULT \'uploaded\'
                              CHECK (state IN (\'uploaded\',\'queued\',\'running\',\'done\',\'failed\')),
                output_name   TEXT NULL,
                output_size   INTEGER NULL,
                progress      INTEGER NOT NULL DEFAULT 0 CHECK (progress BETWEEN 0 AND 100),
                error         TEXT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_job_files_job_id ON job_files (job_id)',
            'CREATE INDEX IF NOT EXISTS idx_job_files_state ON job_files (state)',

            'CREATE TABLE IF NOT EXISTS job_steps (
                id            TEXT PRIMARY KEY,
                job_file_id   TEXT NOT NULL REFERENCES job_files (id) ON DELETE CASCADE,
                step_order    INTEGER NOT NULL,
                converter_id  TEXT NOT NULL,
                from_format   TEXT NOT NULL,
                to_format     TEXT NOT NULL,
                state         TEXT NOT NULL DEFAULT \'pending\'
                              CHECK (state IN (\'pending\',\'running\',\'done\',\'failed\')),
                duration_ms   INTEGER NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_job_steps_job_file_id ON job_steps (job_file_id, step_order)',
            'CREATE INDEX IF NOT EXISTS idx_job_steps_state ON job_steps (state, converter_id)',
        ];
    }

    /** @return list<string> */
    public static function dropStatements(): array
    {
        return [
            'DROP TABLE IF EXISTS job_steps',
            'DROP TABLE IF EXISTS job_files',
            'DROP TABLE IF EXISTS jobs',
        ];
    }

    public static function apply(PDO $pdo): void
    {
        foreach (self::statements() as $sql) {
            $pdo->exec($sql);
        }
    }
}
