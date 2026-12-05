<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment;

use Digitalku\Modules\Payment\Contracts\HandlesFailedPayments;
use Digitalku\Modules\Payment\Contracts\HandlesRefunds;
use Digitalku\Modules\Payment\Events\PaymentSettled;
use Digitalku\Modules\Payment\Models\Transaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Starts payments for the payables apps register and keeps transactions in
 * line with Midtrans. Every status change comes from Midtrans' status API
 * (never from a notification body), is applied under a row lock, and the
 * app's paid() callback runs exactly once per transaction.
 */
class Payment
{
    public const string PROVIDER = 'midtrans';

    public function __construct(
        private readonly PaymentRegistry $registry,
        private readonly MidtransClient $midtrans,
    ) {}

    /** Online payment switched on in Settings → Payment and a server key is set. */
    public function enabled(): bool
    {
        try {
            return (bool) setting('payment.midtrans.enabled', false) && $this->midtrans->configured();
        } catch (Throwable) {
            return false; // not installed yet
        }
    }

    /**
     * Start (or continue) paying a payable: asks the app's resolver what to
     * charge, reuses a still-valid pending transaction for the same amount, or
     * creates a new one at Midtrans Snap. Redirect the payer to ->redirect_url.
     *
     * @throws PaymentException disabled, unknown type, refused by the app, or a Midtrans error
     */
    public function start(string $type, string $payableId, ?Authenticatable $user = null): Transaction
    {
        if (! $this->enabled()) {
            throw new PaymentException(__('payment::payment.errors.disabled'));
        }
        $payable = $this->registry->resolver($type)->resolve($payableId, $user);
        if ($payable === null) {
            throw new PaymentException(__('payment::payment.errors.refused'), refused: true);
        }
        $payable->validate();

        if ($reusable = $this->reusable($type, $payableId, $payable->amount)) {
            return $reusable;
        }

        $hours = max(1, min(720, (int) setting('payment.midtrans.expiry_hours', 24)));
        $minutes = $hours * 60;
        if ($payable->expiresAt !== null) {
            $minutes = max(1, min($minutes, intdiv($payable->expiresAt->getTimestamp() - time(), 60)));
        }
        $trx = Transaction::query()->create([
            'order_id' => 'DK-'.Str::ulid(),
            'type' => $type,
            'payable_id' => $payableId,
            'amount' => $payable->amount,
            'currency' => 'IDR',
            'status' => Transaction::PENDING,
            'provider' => self::PROVIDER,
            'return_url' => $payable->returnUrl,
            'description' => mb_substr($payable->description, 0, 255),
            'customer' => array_filter(['name' => $payable->customerName, 'email' => $payable->customerEmail, 'phone' => $payable->customerPhone]),
            'items' => array_map(fn (PayableItem $i) => ['id' => $i->id, 'name' => $i->name, 'price' => $i->price, 'quantity' => $i->quantity], $payable->lines()),
            'user_id' => $user?->getAuthIdentifier(),
            'expires_at' => now()->addMinutes($minutes),
        ]);

        try {
            $snap = $this->midtrans->snap($this->snapPayload($trx, $payable, $minutes));
        } catch (PaymentException $e) {
            $trx->update(['status' => Transaction::FAILURE, 'note' => 'start_failed']);
            $this->event($trx, 'start', 'start_failed', ['message' => $e->getMessage()]);

            throw $e;
        }

        $trx->update(['snap_token' => $snap['token'], 'redirect_url' => $snap['redirect_url']]);
        $this->event($trx, 'start');

        return $trx;
    }

    /**
     * Ask Midtrans for the current status and apply it.
     *
     * @throws PaymentException when Midtrans cannot be asked
     */
    public function check(Transaction $transaction, string $source = 'check'): Transaction
    {
        return $this->apply($transaction, $this->midtrans->status($transaction->order_id), $source);
    }

    /**
     * A notification whose signature was verified: the body is only a hint,
     * the status applied comes from the status API. Null for an unknown order.
     *
     * @param  array<string, mixed>  $notification
     *
     * @throws PaymentException when Midtrans cannot be asked (answer non-2xx so Midtrans retries)
     */
    public function handleNotification(array $notification): ?Transaction
    {
        $trx = Transaction::query()->where('order_id', (string) ($notification['order_id'] ?? ''))->first();
        if ($trx === null) {
            return null;
        }
        try {
            $status = $this->midtrans->status($trx->order_id);
        } catch (PaymentException $e) {
            $this->event($trx, 'notification', 'check_failed', $notification);

            throw $e;
        }

        return $this->apply($trx, $status, 'notification', $notification);
    }

    /**
     * Run the app's paid() callback if the transaction is paid and the app was
     * not told yet. Exactly once: row lock + fulfilled_at, in one DB transaction
     * with the callback (a failing callback rolls back and is retried later).
     */
    public function fulfill(Transaction $transaction): bool
    {
        return DB::transaction(function () use ($transaction) {
            $row = Transaction::query()->whereKey($transaction->getKey())->lockForUpdate()->first();
            if ($row === null || ! $row->isPaid() || $row->fulfilled_at !== null) {
                return false;
            }
            $this->registry->resolver($row->type)->paid($row->payable_id, $row);
            $row->forceFill(['fulfilled_at' => now()])->save();
            event(new PaymentSettled($row));

            return true;
        });
    }

    /** Latest transaction of a payable (e.g. to show "waiting for payment"). */
    public function latest(string $type, string $payableId): ?Transaction
    {
        return Transaction::query()->where('type', $type)->where('payable_id', $payableId)->latest('id')->first();
    }

    /** Mark a pending transaction expired locally (Midtrans never saw it, or it is long past). */
    public function expire(Transaction $transaction, string $source = 'schedule'): Transaction
    {
        return $this->apply($transaction, ['status_code' => '404', 'expire' => true], $source);
    }

    /**
     * @param  array<string, mixed>  $data  status API answer
     * @param  array<string, mixed>|null  $notification
     */
    private function apply(Transaction $transaction, array $data, string $source, ?array $notification = null): Transaction
    {
        $effects = DB::transaction(function () use ($transaction, $data, $source, $notification) {
            $row = Transaction::query()->whereKey($transaction->getKey())->lockForUpdate()->firstOrFail();
            $row->checked_at = now();
            if ($notification !== null) {
                $row->notification = $notification;
            }
            $was = ['failed' => $row->isFailed(), 'refunded' => $row->isRefunded()];

            if ((string) ($data['status_code'] ?? '') === '404') {
                $expire = $row->isPending() && ($row->isExpired() || ($data['expire'] ?? false) === true);
                if ($expire) {
                    $row->status = Transaction::EXPIRE;
                }
                $row->save();
                $this->event($row, $source, $expire ? null : 'not_found', $notification);

                return ['failed' => $expire && ! $was['failed'], 'refunded' => false];
            }

            if ($problem = $this->problem($row, $data)) {
                $row->note = $problem;
                $row->save();
                $this->event($row, $source, $problem, $data);
                report(new PaymentException("Payment {$row->order_id}: {$problem} (status API answer not applied)"));

                return ['failed' => false, 'refunded' => false];
            }

            $status = (string) $data['transaction_status'];
            $fraud = is_string($data['fraud_status'] ?? null) ? $data['fraud_status'] : null;
            if ($status === 'authorize') {
                $status = Transaction::PENDING; // card pre-authorisation, not captured yet
            }
            if (! in_array($status, Transaction::STATUSES, true)
                || ($row->isPaid() && ! Transaction::paidStatus($status, $fraud) && ! in_array($status, Transaction::REFUNDED, true))
                || ($row->isRefunded() && ! in_array($status, Transaction::REFUNDED, true))) {
                $row->save(); // unknown status or a step backwards: keep what we have
                $this->event($row, $source, 'ignored', $data);

                return ['failed' => false, 'refunded' => false];
            }

            $row->fill([
                'status' => $status,
                'fraud_status' => $fraud,
                'payment_type' => is_string($data['payment_type'] ?? null) ? $data['payment_type'] : $row->payment_type,
                'provider_transaction_id' => is_string($data['transaction_id'] ?? null) ? $data['transaction_id'] : $row->provider_transaction_id,
                'note' => null,
            ]);
            if ($row->isPaid() && $row->paid_at === null) {
                $row->paid_at = now();
            }
            $row->save();
            $this->event($row, $source, null, $data);

            return ['failed' => $row->isFailed() && ! $was['failed'], 'refunded' => $row->isRefunded() && ! $was['refunded']];
        });

        $row = $transaction->refresh();
        if ($row->isPaid()) {
            $this->safely(fn () => $this->fulfill($row));
        }
        if ($effects['failed'] || $effects['refunded']) {
            $this->safely(function () use ($row, $effects) {
                $resolver = $this->registry->resolver($row->type);
                if ($effects['failed'] && $resolver instanceof HandlesFailedPayments) {
                    $resolver->failed($row->payable_id, $row);
                }
                if ($effects['refunded'] && $resolver instanceof HandlesRefunds) {
                    $resolver->refunded($row->payable_id, $row);
                }
            });
        }

        return $row->refresh();
    }

    /** @param  array<string, mixed>  $data */
    private function problem(Transaction $row, array $data): ?string
    {
        if ((string) ($data['order_id'] ?? '') !== $row->order_id) {
            return 'order_mismatch';
        }
        if (! is_string($data['transaction_status'] ?? null)) {
            return 'invalid_answer';
        }
        $gross = $data['gross_amount'] ?? null;
        $currency = strtoupper((string) ($data['currency'] ?? $row->currency));
        if (! is_numeric($gross) || (int) round((float) $gross) !== $row->amount || $currency !== $row->currency) {
            return 'amount_mismatch';
        }

        return null;
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e); // retried by payment:check-pending (paid) / best effort (failed, refunded)
        }
    }

    private function reusable(string $type, string $payableId, int $amount): ?Transaction
    {
        return Transaction::query()
            ->where('type', $type)->where('payable_id', $payableId)->where('amount', $amount)
            ->where('status', Transaction::PENDING)->whereNotNull('snap_token')->whereNotNull('redirect_url')
            ->where('expires_at', '>', now()->addMinutes((int) config('dk-payment.reuse_margin_minutes', 10)))
            ->where('created_at', '>', now()->subHours(23)) // a Snap token lives 24 hours
            ->latest('id')->first();
    }

    /** @return array<string, mixed> */
    private function snapPayload(Transaction $trx, Payable $payable, int $minutes): array
    {
        $items = [];
        foreach ($payable->lines() as $n => $item) {
            $items[] = [
                'id' => mb_substr($item->id ?? 'item-'.($n + 1), 0, 50),
                'price' => $item->price,
                'quantity' => $item->quantity,
                'name' => mb_substr($item->name, 0, 50),
            ];
        }
        $customer = array_filter([
            'first_name' => $payable->customerName !== null ? mb_substr($payable->customerName, 0, 255) : null,
            'email' => $payable->customerEmail,
            'phone' => $payable->customerPhone,
        ], fn ($v) => $v !== null && $v !== '');
        $finish = route('dk.payment.return');
        $methods = array_values(array_filter(array_map('trim', explode(',', (string) setting('payment.midtrans.enabled_payments', '')))));

        return array_filter([
            'transaction_details' => ['order_id' => $trx->order_id, 'gross_amount' => $trx->amount],
            'item_details' => $items,
            'customer_details' => $customer !== [] ? $customer : null,
            'callbacks' => ['finish' => $finish],
            'expiry' => $minutes % 60 === 0
                ? ['start_time' => now()->format('Y-m-d H:i:s O'), 'unit' => 'hour', 'duration' => intdiv($minutes, 60)]
                : ['start_time' => now()->format('Y-m-d H:i:s O'), 'unit' => 'minute', 'duration' => $minutes],
            'enabled_payments' => $methods !== [] ? $methods : null,
        ], fn ($v) => $v !== null);
    }

    /** @param  array<string, mixed>|null  $payload */
    private function event(Transaction $trx, string $source, ?string $note = null, ?array $payload = null): void
    {
        $trx->events()->create(['source' => $source, 'status' => $trx->status, 'note' => $note, 'payload' => $payload, 'created_at' => now()]);
    }
}
