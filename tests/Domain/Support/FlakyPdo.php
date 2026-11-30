<?php

declare(strict_types=1);

namespace Tests\Domain\Support;

use PDO;
use PDOException;

/**
 * PDO yang melempar error deadlock / lock-wait palsu pada N UPDATE pertama
 * (dipakai menguji retry transaksi JobQueue).
 */
final class FlakyPdo extends PDO
{
    public int $failures    = 0;
    public int $attempts    = 0;
    public string $sqlState = '40001';
    public int $driverError = 1213;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if ($this->failures > 0 && str_starts_with(ltrim($query), 'UPDATE')) {
            $this->failures--;
            $this->attempts++;
            $e            = new PDOException('Simulated lock error');
            $e->errorInfo = [$this->sqlState, $this->driverError, 'Simulated lock error'];

            throw $e;
        }

        return parent::prepare($query, $options);
    }
}
