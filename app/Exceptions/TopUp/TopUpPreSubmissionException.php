<?php

namespace App\Exceptions\TopUp;

/**
 * Definitive failure that occurred locally before any external provider submission.
 */
class TopUpPreSubmissionException extends TopUpProviderException {}
