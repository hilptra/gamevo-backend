<?php

namespace App\Exceptions\TopUp;

/**
 * Transient failure while querying transaction status from the provider; must not mark the transaction failed.
 */
class TopUpInquiryException extends TopUpProviderException {}
