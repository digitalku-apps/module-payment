<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Events;

use Digitalku\Modules\Payment\Models\Transaction;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A transaction was paid and the app's paid() callback ran. Dispatched once, after commit. */
class PaymentSettled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Transaction $transaction) {}
}
