<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Core\EngineStatus;
use InvalidArgumentException;

/** Pemeriksaan ketersediaan binary engine dari konfigurasi (tanpa pencarian lewat PATH). */
final class EngineEnvironment
{
    private const DEFAULT_TIMEOUT = 60;

    /** @var array<string,EngineStatus> */
    private array $cache = [];

    /** @param array<string,array<string,mixed>> $config */
    public function __construct(
        private readonly array $config,
        private readonly ProcessRunner $runner,
    ) {
    }

    public function status(string $engineKey): EngineStatus
    {
        return $this->cache[$engineKey] ??= $this->check($engineKey);
    }

    public function path(string $key): string
    {
        $path = $this->config[$key]['path'] ?? null;
        if (! is_string($path) || $path === '') {
            throw new InvalidArgumentException("Engine '{$key}' tidak dikonfigurasi.");
        }

        return $path;
    }

    public function timeout(string $key): int
    {
        if (! isset($this->config[$key])) {
            throw new InvalidArgumentException("Engine '{$key}' tidak dikonfigurasi.");
        }

        return (int) ($this->config[$key]['timeout'] ?? self::DEFAULT_TIMEOUT);
    }

    private function check(string $key): EngineStatus
    {
        $cfg  = $this->config[$key] ?? null;
        $path = is_array($cfg) ? ($cfg['path'] ?? null) : null;
        if (! is_string($path) || $path === '') {
            return EngineStatus::unavailable("Engine '{$key}' belum dikonfigurasi.");
        }
        if (! is_file($path)) {
            return EngineStatus::unavailable("Binary tidak ditemukan di {$path}");
        }
        if (! is_executable($path)) {
            return EngineStatus::unavailable("Binary tidak dapat dieksekusi: {$path}");
        }

        // versionArgs = null: jangan jalankan binary untuk cek versi (mis. soffice.exe di Windows
        // memunculkan dialog yang menggantung). Ketersediaan cukup dari keberadaan binary.
        if (array_key_exists('versionArgs', $cfg) && $cfg['versionArgs'] === null) {
            return EngineStatus::available(null);
        }

        $args = array_map('strval', (array) ($cfg['versionArgs'] ?? ['--version']));

        try {
            $res = $this->runner->run([$path, ...$args], null, min(self::DEFAULT_TIMEOUT, max(1, $this->timeout($key))));
        } catch (\Throwable $e) {
            return EngineStatus::unavailable('Gagal menjalankan binary: ' . $e->getMessage());
        }

        if ($res->timedOut) {
            return EngineStatus::unavailable("Pemeriksaan versi melewati batas waktu: {$path}");
        }
        if ($res->exitCode !== 0) {
            return EngineStatus::unavailable("Pemeriksaan versi gagal (exit code {$res->exitCode}): {$path}");
        }

        $version = null;
        if (preg_match('/\d+(?:\.\d+)+/', $res->stdout . "\n" . $res->stderr, $m) === 1) {
            $version = $m[0];
        }

        $min = $cfg['minVersion'] ?? null;
        if (is_string($min) && $min !== '') {
            if ($version === null) {
                return EngineStatus::unavailable("Versi tidak dapat dideteksi (minimal {$min}).");
            }
            if (version_compare($version, $min, '<')) {
                return EngineStatus::unavailable("Versi {$version} lebih rendah dari minimal {$min}.");
            }
        }

        return EngineStatus::available($version);
    }
}
