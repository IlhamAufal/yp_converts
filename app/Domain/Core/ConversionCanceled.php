<?php

declare(strict_types=1);

namespace App\Domain\Core;

use RuntimeException;

/**
 * Dilempar Converter saat proses engine dihentikan karena job dibatalkan.
 * Pemanggil (JobRunner) harus memperlakukannya sebagai pembatalan, bukan kegagalan file.
 */
final class ConversionCanceled extends RuntimeException
{
    public function __construct(string $message = 'Konversi dibatalkan.')
    {
        parent::__construct($message);
    }
}
