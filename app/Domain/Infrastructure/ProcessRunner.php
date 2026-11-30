<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use InvalidArgumentException;
use RuntimeException;

/**
 * Menjalankan proses eksternal tanpa shell (proc_open dengan array argumen).
 * Linux: dijalankan lewat setsid (process group sendiri) dan di-kill per group.
 * Windows: output ke file sementara (pipe tidak bisa non-blocking), kill via taskkill /T /F.
 */
class ProcessRunner
{
    private const READ_CHUNK = 8192;

    /**
     * @param list<string> $command
     * @param array<string,string> $env Tambahan variabel lingkungan (digabung dengan env saat ini)
     * @param (callable(): bool)|null $isCanceled
     */
    public function run(
        array $command,
        ?string $cwd = null,
        int $timeoutSeconds = 60,
        ?callable $isCanceled = null,
        int $maxOutputBytes = 1048576,
        array $env = [],
    ): ProcessResult {
        if ($command === []) {
            throw new InvalidArgumentException('Command tidak boleh kosong.');
        }

        foreach ($command as $arg) {
            if (! is_string($arg) || str_contains($arg, "\0")) {
                throw new InvalidArgumentException('Semua elemen command harus string tanpa byte NUL.');
            }
        }

        $command = array_values($command);

        if ($command[0] === '') {
            throw new InvalidArgumentException('Program (elemen pertama) tidak boleh kosong.');
        }

        $maxOutputBytes = max(0, $maxOutputBytes);
        $isWindows      = DIRECTORY_SEPARATOR === '\\';
        $useGroup       = false;

        if (! $isWindows) {
            $setsid = self::findSetsid();
            if ($setsid !== null) {
                array_unshift($command, $setsid);
                $useGroup = true;
            }
        }

        $envArg = null;
        if ($env !== []) {
            $envArg = array_map('strval', (getenv() ?: []));
            foreach ($env as $k => $v) {
                $envArg[(string) $k] = (string) $v;
            }
        }

        $tmpOut = $tmpErr = null;
        if ($isWindows) {
            $tmpOut = self::tempFile();
            $tmpErr = self::tempFile();
            $spec   = [0 => ['pipe', 'r'], 1 => ['file', $tmpOut, 'w'], 2 => ['file', $tmpErr, 'w']];
        } else {
            $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        }

        $start = hrtime(true);
        $proc  = @proc_open($command, $spec, $pipes, $cwd, $envArg, ['bypass_shell' => true]);

        if (! is_resource($proc)) {
            self::cleanup($tmpOut, $tmpErr);

            throw new RuntimeException('Gagal menjalankan proses: ' . $command[0]);
        }

        fclose($pipes[0]);

        $out = $err = '';
        $bufs = [1 => '', 2 => ''];
        $streams = [];
        if (! $isWindows) {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $streams = [1 => $pipes[1], 2 => $pipes[2]];
        }

        $timedOut = $canceled = false;
        $exitCode = -1;
        $deadline = $start + max(0, $timeoutSeconds) * 1_000_000_000;
        $exited   = false;

        try {
            while (true) {
                $status = proc_get_status($proc);
                if (! $status['running']) {
                    $exitCode = self::exitCodeOf($status);
                    $exited   = true;
                    break;
                }

                if ($isCanceled !== null && $isCanceled()) {
                    $canceled = true;
                    break;
                }

                if (hrtime(true) >= $deadline) {
                    $timedOut = true;
                    break;
                }

                if ($streams !== []) {
                    $read = $streams;
                    $w    = $e = null;
                    if (@stream_select($read, $w, $e, 0, 50000) > 0) {
                        foreach ($read as $s) {
                            $this->pump($s, $streams, $bufs[$s === $pipes[1] ? 1 : 2], $maxOutputBytes);
                        }
                    }
                } else {
                    usleep(30000);
                }
            }

            if (! $exited) {
                $this->kill($proc, (int) $status['pid'], $useGroup, $isWindows);
                // tunggu singkat sampai benar-benar mati
                for ($i = 0; $i < 100; $i++) {
                    $st = proc_get_status($proc);
                    if (! $st['running']) {
                        break;
                    }
                    usleep(20000);
                }
            }
        } finally {
            // Jaga-jaga bila callback melempar exception: jangan tinggalkan proses.
            if (! $exited && ! $timedOut && ! $canceled) {
                $st = proc_get_status($proc);
                if ($st['running']) {
                    $this->kill($proc, (int) $st['pid'], $useGroup, $isWindows);
                }
            }
        }

        // Drain sisa output
        if ($isWindows) {
            proc_close($proc);
            $out = (string) @file_get_contents($tmpOut, false, null, 0, $maxOutputBytes);
            $err = (string) @file_get_contents($tmpErr, false, null, 0, $maxOutputBytes);
            self::cleanup($tmpOut, $tmpErr);
        } else {
            foreach ($streams as $s) {
                $guard = 0;
                while ($guard++ < 10000 && $this->pump($s, $streams, $bufs[$s === $pipes[1] ? 1 : 2], $maxOutputBytes)) {
                }
            }
            foreach ([1, 2] as $i) {
                if (is_resource($pipes[$i])) {
                    fclose($pipes[$i]);
                }
            }
            proc_close($proc);
            [$out, $err] = [$bufs[1], $bufs[2]];
        }

        return new ProcessResult(
            $exitCode,
            $out,
            $err,
            $timedOut,
            $canceled,
            (int) ((hrtime(true) - $start) / 1_000_000),
        );
    }

    /** Prefiks "./" pada argumen relatif berawalan "-" agar tidak dibaca sebagai opsi. */
    public static function safeArg(string $path): string
    {
        if ($path !== '' && $path[0] === '-') {
            return './' . $path;
        }

        return $path;
    }

    /**
     * Baca data tersedia dari satu stream. Return true bila ada data terbaca.
     * Output melebihi batas dibuang (tetap dikuras agar proses tidak macet).
     *
     * @param array<int,resource> $streams
     */
    private function pump($stream, array &$streams, string &$buf, int $max): bool
    {
        $chunk = fread($stream, self::READ_CHUNK);
        if ($chunk === false || $chunk === '') {
            if (feof($stream)) {
                unset($streams[array_search($stream, $streams, true)]);
            }

            return false;
        }

        $room = $max - strlen($buf);
        if ($room > 0) {
            $buf .= strlen($chunk) > $room ? substr($chunk, 0, $room) : $chunk;
        }

        return true;
    }

    /** @param array<string,mixed> $status */
    private static function exitCodeOf(array $status): int
    {
        if (! empty($status['signaled'])) {
            return 128 + (int) $status['termsig'];
        }

        return (int) $status['exitcode'];
    }

    /** @param resource $proc */
    private function kill($proc, int $pid, bool $useGroup, bool $isWindows): void
    {
        if ($isWindows) {
            $tk = @proc_open(
                ['taskkill', '/T', '/F', '/PID', (string) $pid],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $p,
                null,
                null,
                ['bypass_shell' => true],
            );
            if (is_resource($tk)) {
                foreach ($p as $h) {
                    fclose($h);
                }
                proc_close($tk);
            }
        } elseif ($useGroup && $pid > 0) {
            // setsid => pid == pgid; kill seluruh group dengan SIGKILL
            if (function_exists('posix_kill')) {
                @posix_kill(-$pid, 9);
            } else {
                $k = @proc_open(
                    ['kill', '-KILL', '--', '-' . $pid],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $p,
                    null,
                    null,
                    ['bypass_shell' => true],
                );
                if (is_resource($k)) {
                    foreach ($p as $h) {
                        fclose($h);
                    }
                    proc_close($k);
                }
            }
        }

        // Cadangan: matikan proses utama langsung.
        @proc_terminate($proc, 9);
    }

    private static function findSetsid(): ?string
    {
        foreach (['/usr/bin/setsid', '/bin/setsid', '/usr/local/bin/setsid'] as $p) {
            if (is_file($p) && is_executable($p)) {
                return $p;
            }
        }

        return null;
    }

    private static function tempFile(): string
    {
        $f = tempnam(sys_get_temp_dir(), 'ypp');
        if ($f === false) {
            throw new RuntimeException('Gagal membuat file sementara.');
        }

        return $f;
    }

    private static function cleanup(?string ...$files): void
    {
        foreach ($files as $f) {
            if ($f !== null && is_file($f)) {
                @unlink($f);
            }
        }
    }
}
