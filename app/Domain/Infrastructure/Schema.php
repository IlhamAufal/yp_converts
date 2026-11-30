<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use PDO;

/**
 * Satu-satunya sumber skema database converter (MySQL 8.0.16+ / InnoDB / utf8mb4).
 * Waktu disimpan sebagai BIGINT epoch detik UTC. ID = ULID (CHAR(26), ascii_bin
 * agar perbandingan case-sensitive dan urut leksikografis = urut waktu).
 * Indeks didefinisikan inline karena MySQL tidak punya CREATE INDEX IF NOT EXISTS.
 */
final class Schema
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    private const ID   = 'CHAR(26) CHARACTER SET ascii COLLATE ascii_bin';

    /** @return list<string> */
    public static function statements(): array
    {
        $id = self::ID;

        return [
            "CREATE TABLE IF NOT EXISTS jobs (
                id            $id NOT NULL,
                created_at    BIGINT NOT NULL,
                updated_at    BIGINT NOT NULL,
                queued_at     BIGINT NULL,
                started_at    BIGINT NULL,
                finished_at   BIGINT NULL,
                state         VARCHAR(16) NOT NULL DEFAULT 'draft',
                action        VARCHAR(16) NULL,
                target_format VARCHAR(32) NULL,
                options_json  TEXT NULL,
                owner_token   VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                expires_at    BIGINT NOT NULL,
                error         TEXT NULL,
                PRIMARY KEY (id),
                KEY idx_jobs_owner_token (owner_token),
                KEY idx_jobs_expires_at (expires_at),
                KEY idx_jobs_state (state, queued_at),
                CONSTRAINT chk_jobs_state CHECK (state IN ('draft','queued','running','done','failed','canceled')),
                CONSTRAINT chk_jobs_action CHECK (action IS NULL OR action IN ('convert','merge_pdf','archive'))
            ) " . self::OPTS,

            "CREATE TABLE IF NOT EXISTS job_files (
                id            $id NOT NULL,
                job_id        $id NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                stored_name   VARCHAR(255) NOT NULL,
                source_format VARCHAR(32) NOT NULL,
                size          BIGINT NOT NULL DEFAULT 0,
                sort_order    INT NOT NULL DEFAULT 0,
                state         VARCHAR(16) NOT NULL DEFAULT 'uploaded',
                output_name   VARCHAR(255) NULL,
                output_size   BIGINT NULL,
                progress      TINYINT UNSIGNED NOT NULL DEFAULT 0,
                error         TEXT NULL,
                PRIMARY KEY (id),
                KEY idx_job_files_job_id (job_id),
                KEY idx_job_files_state (state),
                CONSTRAINT fk_job_files_job FOREIGN KEY (job_id) REFERENCES jobs (id) ON DELETE CASCADE,
                CONSTRAINT chk_job_files_state CHECK (state IN ('uploaded','queued','running','done','failed')),
                CONSTRAINT chk_job_files_progress CHECK (progress BETWEEN 0 AND 100)
            ) " . self::OPTS,

            "CREATE TABLE IF NOT EXISTS job_steps (
                id            $id NOT NULL,
                job_file_id   $id NOT NULL,
                step_order    INT NOT NULL,
                converter_id  VARCHAR(64) NOT NULL,
                from_format   VARCHAR(32) NOT NULL,
                to_format     VARCHAR(32) NOT NULL,
                state         VARCHAR(16) NOT NULL DEFAULT 'pending',
                duration_ms   BIGINT NULL,
                PRIMARY KEY (id),
                KEY idx_job_steps_job_file_id (job_file_id, step_order),
                KEY idx_job_steps_state (state, converter_id),
                CONSTRAINT fk_job_steps_file FOREIGN KEY (job_file_id) REFERENCES job_files (id) ON DELETE CASCADE,
                CONSTRAINT chk_job_steps_state CHECK (state IN ('pending','running','done','failed'))
            ) " . self::OPTS,
        ];
    }

    /** Urutan sesuai FK: anak dulu. @return list<string> */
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
