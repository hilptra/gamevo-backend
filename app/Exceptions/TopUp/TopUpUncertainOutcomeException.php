<?php

namespace App\Exceptions\TopUp;

/**
 * Uncertain provider outcome (e.g. network timeout, connection reset, invalid post-submit response, HTTP 5xx).
 */
class TopUpUncertainOutcomeException extends TopUpProviderException {}
