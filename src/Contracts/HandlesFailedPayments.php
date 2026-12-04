<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Contracts;

use Digitalku\Modules\Payment\Models\Transaction;

/**
 * Optional for a PayableResolver: told once when a transaction ends without
 * payment (deny, cancel, expire, failure; see $transaction->status).
 * Best effort: errors are reported, not retried.
 */
interface HandlesFailedPayments
{
    public function failed(string $payableId, Transaction $transaction): void;
}
