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

    /** Jeda minimum antar panggilan isCanceled (nanodetik): 100 ms. */
    private const CANCEL_POLL_NS = 100_000_000;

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
            try {
                $tmpErr = self::tempFile();
            } catch (RuntimeException $e) {
                self::cleanup($tmpOut);

                throw $e;
            }
            $spec   = [0 => ['pipe', 'r'], 1 => ['file', $tmpOut, 'w'], 2 => ['file', $tmpErr, 'w']];
        } else {
            $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        }

        $start = hrtime(true);
        $pipes = [];
        $proc  = @proc_open($command, $spec, $pipes, $cwd, $envArg, ['bypass_shell' => true]);

        if (! is_resource($proc)) {
            self::cleanup($tmpOut, $tmpErr);

            throw new RuntimeException('Gagal menjalankan proses: ' . $command[0]);
        }

        fclose($pipes[0]);

        $bufs    = [1 => '', 2 => ''];
        $streams = [];
        if (! $isWindows) {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $streams = [1 => $pipes[1], 2 => $pipes[2]];
        }

        $timedOut = $canceled = $overflow = false;
        $exitCode = -1;
        $deadline = $start + max(0, $timeoutSeconds) * 1_000_000_000;
        $exited   = false;
        $pid      = (int) (proc_get_status($proc)['pid'] ?? 0);
        $lastCancelCheck = 0;
        // Windows: file output tidak bisa dipotong saat proses menulis; hentikan proses bila tumbuh tak wajar.
        $hardCap = max($maxOutputBytes * 8, 8 * 1024 * 1024);

        try {
            while (true) {
                $status = proc_get_status($proc);
                if (! $status['running']) {
                    $exitCode = self::exitCodeOf($status);
                    $exited   = true;
                    break;
                }

                $now = hrtime(true);

                if ($isCanceled !== null && ($lastCancelCheck === 0 || $now - $lastCancelCheck >= self::CANCEL_POLL_NS)) {
                    $lastCancelCheck = $now;
                    if ($isCanceled()) {
                        $canceled = true;
                        break;
                    }
                }

                if ($now >= $deadline) {
                    $timedOut = true;
                    break;
                }

                if ($isWindows) {
                    clearstatcache(false, $tmpOut);
                    clearstatcache(false, $tmpErr);
                    if ((int) @filesize($tmpOut) > $hardCap || (int) @filesize($tmpErr) > $hardCap) {
                        $overflow = true;
                        break;
                    }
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
                $this->kill($proc, $pid, $useGroup, $isWindows);
                // tunggu sampai benar-benar mati (maks ~2 detik)
                for ($i = 0; $i < 100; $i++) {
                    if (! proc_get_status($proc)['running']) {
                        break;
                    }
                    usleep(20000);
                }
            } elseif ($useGroup) {
                // Proses utama selesai: pastikan sisa anggota group (mis. soffice.bin) ikut mati.
                $this->killGroup($pid);
            }

            if ($isWindows) {
                proc_close($proc);
                $proc = null;
                $out  = (string) @file_get_contents($tmpOut, false, null, 0, $maxOutputBytes);
                $err  = (string) @file_get_contents($tmpErr, false, null, 0, $maxOutputBytes);
            } else {
                foreach ($streams as $s) {
                    $guard = 0;
                    while ($guard++ < 10000 && $this->pump($s, $streams, $bufs[$s === $pipes[1] ? 1 : 2], $maxOutputBytes)) {
                    }
                }
                [$out, $err] = [$bufs[1], $bufs[2]];
            }
        } finally {
            // Berlaku juga bila callback melempar exception: jangan tinggalkan proses, pipa, atau file temp.
            if (is_resource($proc)) {
                if (proc_get_status($proc)['running']) {
                    $this->kill($proc, $pid, $useGroup, $isWindows);
                }
                foreach ([1, 2] as $i) {
                    if (isset($pipes[$i]) && is_resource($pipes[$i])) {
                        fclose($pipes[$i]);
                    }
                }
                proc_close($proc);
            }
            self::cleanup($tmpOut, $tmpErr);
        }

        if ($overflow) {
            $exitCode = -1;
            $err      = trim($err . ' [output melebihi batas, proses dihentikan]');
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
        } elseif ($useGroup) {
            $this->killGroup($pid);
        }

        // Cadangan: matikan proses utama langsung.
        @proc_terminate($proc, 9);
    }

    /** setsid => pid == pgid; SIGKILL seluruh group. Aman dipanggil bila group sudah kosong. */
    private function killGroup(int $pid): void
    {
        if ($pid <= 1) {
            return;
        }

        if (function_exists('posix_kill')) {
            @posix_kill(-$pid, 9);

            return;
        }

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
            // Windows: handle bisa masih dipegang proses yang baru dimatikan; coba ulang sebentar.
            for ($i = 0; $i < 20 && $f !== null && is_file($f); $i++) {
                if (@unlink($f)) {
                    break;
                }
                usleep(50000);
            }
        }
    }
}
