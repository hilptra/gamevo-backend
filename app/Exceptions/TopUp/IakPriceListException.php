<?php

namespace App\Exceptions\TopUp;

use Throwable;

class IakPriceListException extends TopUpProviderException
{
    public const CATEGORY_CONFIGURATION_ERROR = 'configuration_error';

    public const CATEGORY_TRANSPORT_FAILURE = 'transport_failure';

    public const CATEGORY_API_REJECTION = 'api_rejection';

    public const CATEGORY_INVALID_RESPONSE = 'invalid_response';

    /**
     * @param  array<string, mixed>|null  $context
     */
    public function __construct(
        string $message,
        public readonly string $category,
        ?string $providerCode = null,
        ?array $context = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $providerCode, $context, $code, $previous);
    }
}
