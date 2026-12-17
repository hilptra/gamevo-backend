<?php

namespace App\Exceptions\TopUp;

use RuntimeException;
use Throwable;

abstract class TopUpProviderException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $context
     */
    public function __construct(
        string $message,
        public readonly ?string $providerCode = null,
        public readonly ?array $context = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
