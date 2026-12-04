<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Contracts;

use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\Payable;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Implemented by an app for each kind of thing that can be paid online
 * (e.g. a student bill). Register it with PaymentRegistry::payable().
 *
 * Authorization is the app's job: resolve() returns null when the payable does
 * not exist, does not belong to $user, or must not be paid (already paid, ...).
 */
interface PayableResolver
{
    /** What to charge for this payable, or null to refuse. Called when a payment starts. */
    public function resolve(string $payableId, ?Authenticatable $user): ?Payable;

    /**
     * The payment settled (money received). Called exactly once per transaction,
     * inside a database transaction: throw to roll back and have it retried later.
     */
    public function paid(string $payableId, Transaction $transaction): void;
}
