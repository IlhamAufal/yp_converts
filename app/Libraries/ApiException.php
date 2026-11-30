<?php

declare(strict_types=1);

namespace App\Libraries;

use RuntimeException;

/** Kesalahan yang dipetakan langsung ke respons JSON error kontrak API. */
final class ApiException extends RuntimeException
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
