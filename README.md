# Module Payment

Online payment for Digitalku apps (Campus/School Siakad bills, e-commerce).
The first provider: **Midtrans Snap** (a redirect flow, no JS popup), through Laravel's HTTP client (no SDK).

> Tested against simulated Midtrans responses (`Http::fake`). Try it in the **sandbox** before production mode.

## Features

- **Settings → Payment → Midtrans** (`payment.settings.update`): enabled/disabled (default disabled),
  sandbox/production mode, merchant ID, client key, **server key (stored encrypted)**, payment time limit
  (hours, default 24), allowed methods (`enabled_payments`, comma-separated). The card shows the
  **notification URL** to paste into the Midtrans dashboard.
- **Payment transactions** (`payment.transactions.view`): a table with Order ID search, status, type
  and date filters; a detail drawer with the status history, the last notification (as is), and **Re-check status**.
- The Midtrans notification (`POST /payment/midtrans/notification`): no session/CSRF/login, rate-limited.
  The signature `sha512(order_id + status_code + gross_amount + server_key)` is checked with `hash_equals`
  (wrong → 403). The notification body is **not trusted**: the status is always taken from the status API
  (`GET /v2/{order_id}/status`), and the amount and currency are matched against the stored transaction.
  Unknown order → 200; status API failure → 503 (Midtrans retries).
- Returning from Midtrans (`GET /payment/return?order_id=…`): the status is checked directly then the user is redirected to the
  application's own return URL (only the stored URL; there is no open redirect). Flash: `dk.toast`,
  `payment.status`, `payment.order_id`.
- `php artisan dk:payment:check-pending` (alias `payment:check-pending`), scheduled every 10 minutes while active:
  re-checks pending transactions, marks them expired, and retries a `paid()` callback that failed.
- The server key is never written to logs or error messages; an API error becomes a `PaymentException` with
  a safe message (the HTTP code + Midtrans's error text) and is `report()`ed.

Statuses: `pending`, `capture`, `settlement`, `deny`, `cancel`, `expire`, `failure`, `refund`, `partial_refund`.
**Paid** = `settlement`, or `capture` with `fraud_status` `accept`. A paid status cannot go backwards
(except to refund).

## Contract for applications

### 1. A resolver per bill type

```php
use Digitalku\Modules\Payment\Contracts\PayableResolver;
use Digitalku\Modules\Payment\Contracts\HandlesFailedPayments; // optional
use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\Payable;
use Digitalku\Modules\Payment\PayableItem;
use Illuminate\Contracts\Auth\Authenticatable;

class TagihanPayable implements PayableResolver, HandlesFailedPayments
{
    /** Null = reject (does not exist, not the user's, already paid, ...). Authorization is the application's job. */
    public function resolve(string $payableId, ?Authenticatable $user): ?Payable
    {
        $tagihan = Tagihan::query()->whereKey($payableId)->where('mahasiswa_id', $user?->mahasiswa?->id)->first();
        if (! $tagihan || $tagihan->lunas()) {
            return null;
        }

        return new Payable(
            amount: $tagihan->sisa(),                 // whole rupiah (int)
            description: 'Tagihan '.$tagihan->nama,
            returnUrl: route('siakad.tagihan.show', $tagihan),
            customerName: $user->name,
            customerEmail: $user->email,
            customerPhone: $tagihan->mahasiswa->hp,
            items: [new PayableItem('SPP', $tagihan->sisa())], // optional; the total must = amount
            expiresAt: $tagihan->jatuh_tempo,                           // optional; the payment limit, the setting is the default
        );
    }

    /** Once per transaction, inside a DB transaction (throw an exception → rollback, retried later). */
    public function paid(string $payableId, Transaction $transaction): void
    {
        Tagihan::findOrFail($payableId)->catatPembayaran($transaction->amount, 'midtrans', $transaction->order_id);
    }

    public function failed(string $payableId, Transaction $transaction): void {} // deny/cancel/expire/failure
}
```

Optionally also: `HandlesRefunds::refunded(string $payableId, Transaction $transaction)`.
The event `Digitalku\Modules\Payment\Events\PaymentSettled` (dispatched once, after commit) can be listened to instead of/besides `paid()`.

### 2. Register it in the application's service provider

```php
use Digitalku\Modules\Payment\PaymentRegistry;

$this->callAfterResolving(PaymentRegistry::class, fn (PaymentRegistry $r) =>
    $r->payable('siakad.tagihan', TagihanPayable::class, 'siakad::keuangan.tagihan'));
```

`callAfterResolving` is safe when the payment module is not installed or is disabled.

### 3. The "Pay online" button

```blade
<x-payment::pay-button type="siakad.tagihan" :id="$tagihan->id" />
<x-payment::pay-button type="pmb.formulir" :id="$daftar->id" label="Pay now" button-class="btn btn-primary" />
```

It shows nothing when online payment is disabled (`Payment::enabled()`). The form POSTs to
`dk.payment.start` → `Payment::start()` → a redirect to the Midtrans payment page. Rejected by the resolver → 403.

### 4. API

```php
$payment = app(\Digitalku\Modules\Payment\Payment::class);
$payment->enabled();                                    // bool
$trx = $payment->start('siakad.tagihan', '12', $user);  // Transaction (reuses a pending transaction that is still valid)
$payment->check($trx);                                  // ask Midtrans for the status and apply it
$payment->latest('siakad.tagihan', '12');               // a bill's latest transaction
```

## Routes

| Name | Method & URL | Middleware |
|---|---|---|
| `dk.payment.start` | `POST /payment/start` (`type`, `id`) | web, throttle 20/minute |
| `dk.payment.return` | `GET /payment/return` | web, throttle 30/minute |
| `dk.payment.midtrans.notification` | `POST /payment/midtrans/notification` | throttle only |
| `dk.payment.admin.index` | `GET /admin/payment` | admin + `payment.transactions.view` |

## Tables

- `dk_payment_transactions`: one payment attempt per bill (`order_id` `DK-<ulid>`, type, bill id, amount,
  status, Snap token, redirect URL, last notification, `paid_at`, `fulfilled_at`, `expires_at`).
- `dk_payment_events`: the status history (created, notification, return, check, scheduled, manual) with the raw data.

## Development

```bash
composer install
vendor/bin/pest
vendor/bin/phpstan analyse
vendor/bin/pint --test
```

License: AGPL-3.0-only (see `LICENSE`).
