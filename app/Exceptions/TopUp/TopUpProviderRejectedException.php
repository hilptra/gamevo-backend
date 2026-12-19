<?php

namespace App\Exceptions\TopUp;

/**
 * Definitive rejection explicitly guaranteed by the external provider (transaction was not processed).
 */
class TopUpProviderRejectedException extends TopUpProviderException {}
