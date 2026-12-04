<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment;

use RuntimeException;

/**
 * A payment could not be started or checked. The message is safe to show and
 * to log: it never contains the server key or request headers.
 * $refused = the app's resolver refused the payable (HTTP 403).
 */
class PaymentException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $refused = false)
    {
        parent::__construct($message);
    }
}
