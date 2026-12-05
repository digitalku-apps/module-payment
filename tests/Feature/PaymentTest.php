<?php

use Digitalku\Core\Settings\SettingsRegistry;
use Digitalku\Modules\Payment\Events\PaymentSettled;
use Digitalku\Modules\Payment\Livewire\TransactionDetail;
use Digitalku\Modules\Payment\Livewire\TransactionsTable;
use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\Payment;
use Digitalku\Modules\Payment\PaymentException;
use Digitalku\Modules\Payment\PaymentRegistry;
use Digitalku\Modules\Payment\Tests\Fixtures\FakePayable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

const SNAP_URL = 'https://app.sandbox.midtrans.com/snap/v1/transactions';

beforeEach(function () {
    FakePayable::reset();
    app(PaymentRegistry::class)->payable('test.bill', FakePayable::class, ['id' => 'Tagihan uji', 'en' => 'Test bill']);
});

/**
 * Fake Midtrans: Snap creates tokens; the status API answers from $status (order_id => answer).
 *
 * @param  array<string, array<string, mixed>>  $status
 */
function fakeMidtrans(array &$status = []): void
{
    Http::fake(function (Request $request) use (&$status) {
        if ($request->url() === SNAP_URL || $request->url() === 'https://app.midtrans.com/snap/v1/transactions') {
            $n = count(Http::recorded()) + 1;

            return Http::response(['token' => 'snap-token-'.$n, 'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-'.$n], 201);
        }
        if (preg_match('#^https://api(\.sandbox)?\.midtrans\.com/v2/([^/]+)/status$#', $request->url(), $m)) {
            $answer = $status[urldecode($m[2])] ?? ['status_code' => '404', 'status_message' => "Transaction doesn't exist."];

            return $answer === 'down' ? Http::response(['status_code' => '500', 'status_message' => 'Internal'], 500) : Http::response($answer);
        }

        return Http::response(['error_messages' => ['unexpected']], 500);
    });
}

/** @return array<string, mixed> */
function midtransStatus(Transaction $trx, string $status, array $extra = []): array
{
    return array_merge([
        'status_code' => $status === 'settlement' || $status === 'capture' ? '200' : ($status === 'pending' ? '201' : '202'),
        'transaction_id' => 'mt-'.$trx->id,
        'order_id' => $trx->order_id,
        'gross_amount' => number_format($trx->amount, 2, '.', ''),
        'currency' => 'IDR',
        'payment_type' => 'bank_transfer',
        'transaction_status' => $status,
        'fraud_status' => 'accept',
    ], $extra);
}

it('caps the payment window at the payable deadline and refuses a past one', function () {
    paymentConfigure();
    fakeMidtrans();
    FakePayable::$deadlines['B2'] = now()->addMinutes(90);

    $trx = startPayment('B2');

    expect($trx->expires_at->diffInMinutes(now(), true))->toBeGreaterThan(88)->toBeLessThan(91);
    Http::assertSent(fn (Request $r) => $r->url() === SNAP_URL && $r['expiry']['unit'] === 'minute'
        && $r['expiry']['duration'] >= 89 && $r['expiry']['duration'] <= 90);

    FakePayable::$deadlines['A1'] = now()->subMinute();
    expect(fn () => startPayment('A1'))->toThrow(PaymentException::class);
    expect(Transaction::query()->where('payable_id', 'A1')->exists())->toBeFalse();
});

function startPayment(string $id = 'A1'): Transaction
{
    return app(Payment::class)->start('test.bill', $id, null);
}

it('starts a Snap payment with the right payload and stores the token', function () {
    paymentConfigure();
    fakeMidtrans();
    settings()->set('payment.midtrans.enabled_payments', 'bca_va, qris');

    $trx = startPayment('A1');

    expect($trx->order_id)->toStartWith('DK-')->and(strlen($trx->order_id))->toBeLessThanOrEqual(50)
        ->and($trx->amount)->toBe(150000)->and($trx->status)->toBe('pending')->and($trx->snap_token)->toBe('snap-token-1')
        ->and($trx->redirect_url)->toContain('snap-token-1')->and($trx->expires_at->diffInHours(now(), true))->toBeGreaterThan(23.9);

    Http::assertSent(function (Request $r) use ($trx) {
        $items = $r['item_details'];
        $sum = array_sum(array_map(fn ($i) => $i['price'] * $i['quantity'], $items));

        return $r->url() === SNAP_URL && $r->method() === 'POST'
            && $r->header('Authorization')[0] === 'Basic '.base64_encode(PAYMENT_SERVER_KEY.':')
            && $r['transaction_details'] === ['order_id' => $trx->order_id, 'gross_amount' => 150000]
            && $sum === 150000 && count($items) === 2 && $items[0]['id'] === 'spp'
            && $r['customer_details'] === ['first_name' => 'Budi Mahasiswa', 'email' => 'budi@kampus.test', 'phone' => '08123456789']
            && $r['callbacks']['finish'] === route('dk.payment.return')
            && $r['expiry']['unit'] === 'hour' && $r['expiry']['duration'] === 24
            && $r['enabled_payments'] === ['bca_va', 'qris'];
    });

    // Without items: one line for the whole amount.
    $other = startPayment('B2');
    Http::assertSent(fn (Request $r) => $r->url() === SNAP_URL && $r['transaction_details']['order_id'] === $other->order_id
        && $r['item_details'] === [['id' => 'item-1', 'price' => 100000, 'quantity' => 1, 'name' => 'Tagihan B2']]);
});

it('uses the production endpoints in production mode', function () {
    paymentConfigure();
    settings()->set('payment.midtrans.mode', 'production');
    $status = [];
    fakeMidtrans($status);
    $trx = startPayment();
    app(Payment::class)->check($trx);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://app.midtrans.com/snap/v1/transactions');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.midtrans.com/v2/'.$trx->order_id.'/status');
});

it('reuses a still-valid pending transaction for the same payable and amount', function () {
    paymentConfigure();
    fakeMidtrans();
    $first = startPayment();
    $again = startPayment();
    expect($again->id)->toBe($first->id);
    Http::assertSentCount(1);

    // The amount changed: a new transaction.
    FakePayable::$bills['A1'] = 160000;
    expect(startPayment()->id)->not->toBe($first->id);

    // Close to expiry: not reused.
    FakePayable::$bills['A1'] = 150000;
    $first->update(['expires_at' => now()->addMinutes(3)]);
    expect(startPayment()->id)->not->toBe($first->id);
    Http::assertSentCount(3);
});

it('refuses to start while disabled, and the button renders nothing', function () {
    paymentConfigure(enabled: false);
    Http::fake();
    expect(app(Payment::class)->enabled())->toBeFalse();
    expect(fn () => startPayment())->toThrow(PaymentException::class, __('payment::payment.errors.disabled'));
    expect(trim(Blade::render('<x-payment::pay-button type="test.bill" id="A1" />')))->toBe('');

    $this->from('/tagihan/A1')->post(route('dk.payment.start'), ['type' => 'test.bill', 'id' => 'A1'])
        ->assertRedirect('/tagihan/A1')->assertSessionHas('payment.error');

    // Enabled without a server key is still off.
    settings()->set('payment.midtrans.enabled', true);
    settings()->set('payment.midtrans.server_key', '');
    expect(app(Payment::class)->enabled())->toBeFalse();
    expect(Transaction::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('starts from the button route, redirects to Snap, and returns 403 when the app refuses', function () {
    paymentConfigure();
    fakeMidtrans();
    $html = Blade::render('<x-payment::pay-button type="test.bill" id="A1" />');
    expect($html)->toContain(route('dk.payment.start'))->toContain('name="type" value="test.bill"')->toContain(__('payment::payment.pay_online'));

    $this->post(route('dk.payment.start'), ['type' => 'test.bill', 'id' => 'A1'])
        ->assertRedirect('https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-1');
    $this->post(route('dk.payment.start'), ['type' => 'test.bill', 'id' => 'refuse'])->assertForbidden();
    expect(fn () => app(Payment::class)->start('nope', '1'))->toThrow(PaymentException::class);
});

it('marks the transaction failed and reports a safe message when Snap rejects it', function () {
    paymentConfigure();
    Exceptions::fake();
    Http::fake([SNAP_URL => Http::response(['error_messages' => ['Access denied due to unauthorized transaction, please check client or server key']], 401)]);
    try {
        startPayment();
        $this->fail('expected an exception');
    } catch (PaymentException $e) {
        expect($e->getMessage())->toContain('401')->toContain('Access denied')->not->toContain(PAYMENT_SERVER_KEY)
            ->not->toContain(base64_encode(PAYMENT_SERVER_KEY.':'));
    }
    expect(Transaction::query()->sole())->status->toBe('failure')->note->toBe('start_failed');
    Exceptions::assertReported(fn (PaymentException $e) => ! str_contains($e->getMessage(), PAYMENT_SERVER_KEY));
});

it('rejects notifications with a bad signature', function () {
    paymentConfigure();
    fakeMidtrans();
    $trx = startPayment();
    $payload = paymentSign(['order_id' => $trx->order_id, 'status_code' => '200', 'gross_amount' => '150000.00', 'transaction_status' => 'settlement'], 'wrong-key');

    $this->postJson(route('dk.payment.midtrans.notification'), $payload)->assertForbidden();
    $this->postJson(route('dk.payment.midtrans.notification'), ['order_id' => $trx->order_id])->assertForbidden();
    Http::assertSentCount(1); // only Snap: no status check for a bad signature
    expect($trx->refresh()->status)->toBe('pending')->and(FakePayable::$paid)->toBe([]);
});

it('applies the status from the status API, not from the notification body, and calls paid() exactly once', function () {
    paymentConfigure();
    Event::fake([PaymentSettled::class]);
    $status = [];
    fakeMidtrans($status);
    $trx = startPayment();
    $notify = fn () => $this->postJson(route('dk.payment.midtrans.notification'),
        paymentSign(['order_id' => $trx->order_id, 'status_code' => '200', 'gross_amount' => '150000.00', 'transaction_status' => 'settlement']));

    // The body claims settlement but Midtrans says pending.
    $status[$trx->order_id] = midtransStatus($trx, 'pending');
    $notify()->assertOk();
    expect($trx->refresh()->status)->toBe('pending')->and($trx->notification['transaction_status'])->toBe('settlement')
        ->and(FakePayable::$paid)->toBe([]);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.sandbox.midtrans.com/v2/'.$trx->order_id.'/status' && $r->method() === 'GET');

    // Now Midtrans confirms; repeated notifications and checks do not call the app again.
    $status[$trx->order_id] = midtransStatus($trx, 'settlement');
    $notify()->assertOk();
    $notify()->assertOk();
    app(Payment::class)->check($trx);
    $this->artisan('dk:payment:check-pending', ['--minutes' => 0])->assertSuccessful();

    $trx->refresh();
    expect($trx->status)->toBe('settlement')->and($trx->isPaid())->toBeTrue()->and($trx->paid_at)->not->toBeNull()
        ->and($trx->fulfilled_at)->not->toBeNull()->and($trx->payment_type)->toBe('bank_transfer')
        ->and(FakePayable::$paid)->toBe(['A1']);
    Event::assertDispatchedTimes(PaymentSettled::class, 1);

    // A later "pending" answer cannot undo a payment.
    $status[$trx->order_id] = midtransStatus($trx, 'pending');
    expect(app(Payment::class)->check($trx)->status)->toBe('settlement');
    expect($trx->events()->where('note', 'ignored')->count())->toBe(1);
});

it('treats capture as paid only when the fraud check accepted it', function () {
    paymentConfigure();
    $status = [];
    fakeMidtrans($status);
    $trx = startPayment();
    $status[$trx->order_id] = midtransStatus($trx, 'capture', ['fraud_status' => 'challenge']);
    expect(app(Payment::class)->check($trx))->isPaid()->toBeFalse()->isPending()->toBeTrue();
    $status[$trx->order_id] = midtransStatus($trx, 'capture', ['fraud_status' => 'accept']);
    expect(app(Payment::class)->check($trx))->isPaid()->toBeTrue();
    expect(FakePayable::$paid)->toBe(['A1']);
});

it('rejects a status whose amount differs from the stored amount', function () {
    paymentConfigure();
    $status = [];
    fakeMidtrans($status);
    $trx = startPayment();
    $status[$trx->order_id] = midtransStatus($trx, 'settlement', ['gross_amount' => '1000.00']);

    $this->postJson(route('dk.payment.midtrans.notification'),
        paymentSign(['order_id' => $trx->order_id, 'status_code' => '200', 'gross_amount' => '1000.00', 'transaction_status' => 'settlement']))->assertOk();

    expect($trx->refresh())->status->toBe('pending')->note->toBe('amount_mismatch')->paid_at->toBeNull()
        ->and(FakePayable::$paid)->toBe([]);
});

it('answers 200 for unknown orders and 503 when the status API fails', function () {
    paymentConfigure();
    $status = [];
    fakeMidtrans($status);
    $this->postJson(route('dk.payment.midtrans.notification'),
        paymentSign(['order_id' => 'payment_notif_test_123', 'status_code' => '200', 'gross_amount' => '10000.00', 'transaction_status' => 'settlement']))
        ->assertOk()->assertJson(['message' => 'Unknown order']);

    $trx = startPayment();
    $status[$trx->order_id] = 'down';
    $this->postJson(route('dk.payment.midtrans.notification'),
        paymentSign(['order_id' => $trx->order_id, 'status_code' => '200', 'gross_amount' => '150000.00', 'transaction_status' => 'settlement']))
        ->assertStatus(503);
    expect($trx->refresh()->status)->toBe('pending')->and($trx->events()->where('note', 'check_failed')->count())->toBe(1);
});

it('re-checks on return and redirects to the app, never to a foreign URL', function () {
    paymentConfigure();
    $status = [];
    fakeMidtrans($status);
    $trx = startPayment();
    $status[$trx->order_id] = midtransStatus($trx, 'settlement');

    $this->get(route('dk.payment.return', ['order_id' => $trx->order_id, 'status_code' => '200', 'transaction_status' => 'settlement']))
        ->assertRedirect('http://localhost/tagihan/A1')->assertSessionHas('payment.status', 'settlement');
    expect(FakePayable::$paid)->toBe(['A1']);

    $this->get(route('dk.payment.return', ['order_id' => 'DK-unknown']))->assertRedirect(url('/'));
});

it('keeps the payment when the app callback fails and tells the app later', function () {
    paymentConfigure();
    $status = [];
    fakeMidtrans($status);
    $trx = startPayment();
    $status[$trx->order_id] = midtransStatus($trx, 'settlement');
    FakePayable::$throwOnPaid = true;

    app(Payment::class)->check($trx);
    expect($trx->refresh())->status->toBe('settlement')->fulfilled_at->toBeNull();

    FakePayable::$throwOnPaid = false;
    $this->artisan('dk:payment:check-pending')->assertSuccessful();
    expect($trx->refresh()->fulfilled_at)->not->toBeNull()->and(FakePayable::$paid)->toBe(['A1']);
});

it('runs the check-pending command: paid, expired and too-recent transactions', function () {
    paymentConfigure();
    $status = [];
    fakeMidtrans($status);
    FakePayable::$bills['C3'] = 5000;
    $paid = startPayment('A1');
    $stale = startPayment('B2');
    $fresh = startPayment('C3');
    Transaction::query()->whereKey([$paid->id, $stale->id])->update(['created_at' => now()->subMinutes(30)]);
    $stale->update(['expires_at' => now()->subMinute()]);
    $status[$paid->order_id] = midtransStatus($paid, 'settlement');

    $this->artisan('payment:check-pending')->assertSuccessful(); // alias of dk:payment:check-pending

    expect($paid->refresh()->status)->toBe('settlement')
        ->and($stale->refresh()->status)->toBe('expire')
        ->and($fresh->refresh()->status)->toBe('pending')->and($fresh->checked_at)->toBeNull()
        ->and(FakePayable::$paid)->toBe(['A1'])->and(FakePayable::$failed)->toBe(['B2:expire']);

    // Midtrans reports an expiry of a transaction the payer opened: failed() once.
    $status[$fresh->order_id] = midtransStatus($fresh, 'expire');
    app(Payment::class)->check($fresh);
    app(Payment::class)->check($fresh);
    expect(FakePayable::$failed)->toBe(['B2:expire', 'C3:expire']);

    // Refund of a paid transaction.
    $status[$paid->order_id] = midtransStatus($paid, 'refund');
    expect(app(Payment::class)->check($paid)->status)->toBe('refund')->and(FakePayable::$refunded)->toBe(['A1']);
});

it('schedules the check every ten minutes when enabled', function () {
    paymentConfigure();
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'dk:payment:check-pending'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('*/10 * * * *');
});

it('does not schedule the check while disabled', function () {
    paymentConfigure(enabled: false);
    expect(collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'dk:payment:check-pending')))->toBeNull();
});

it('serves the notification route without session or CSRF, rate limited', function () {
    $middleware = Route::getRoutes()->getByName('dk.payment.midtrans.notification')->gatherMiddleware();
    expect($middleware)->not->toContain('web')->and(collect($middleware)->contains(fn ($m) => str_starts_with((string) $m, 'throttle:')))->toBeTrue();
    expect(Route::getRoutes()->getByName('dk.payment.start')->gatherMiddleware())->toContain('web');
});

it('stores the server key encrypted and registers the settings card', function () {
    paymentConfigure();
    $raw = DB::table('dk_settings')->where('key', 'payment.midtrans.server_key')->first();
    expect($raw->value)->not->toContain(PAYMENT_SERVER_KEY)->and((bool) $raw->is_encrypted)->toBeTrue()
        ->and(setting('payment.midtrans.server_key'))->toBe(PAYMENT_SERVER_KEY);

    $category = app(SettingsRegistry::class)->getCategory('payment');
    $card = $category->cards()['midtrans'];
    expect($card->fields())->toHaveKeys(['enabled', 'mode', 'merchant_id', 'client_key', 'server_key', 'expiry_hours', 'enabled_payments'])
        ->and($card->fields()['server_key']->isSecret())->toBeTrue()
        ->and($card->fields()['enabled']->getDefault())->toBeFalse()
        ->and($card->fields()['mode']->getDefault())->toBe('sandbox');
    expect(view('payment::settings.midtrans')->render())->toContain(route('dk.payment.midtrans.notification'));
});

it('guards the admin page and the table with payment.transactions.view', function () {
    paymentConfigure();
    $status = [];
    fakeMidtrans($status);
    $trx = startPayment();
    $admin = paymentUser();
    $plain = paymentUser(['user']);

    expect($admin->can('payment.transactions.view'))->toBeTrue()->and($admin->can('payment.settings.update'))->toBeTrue();
    $this->actingAs($plain)->get(route('dk.payment.admin.index'))->assertForbidden();
    Livewire::actingAs($plain)->test(TransactionsTable::class)->assertForbidden();
    Livewire::actingAs($plain)->test(TransactionDetail::class)->call('open', ['id' => $trx->id])->assertForbidden();

    $this->actingAs($admin)->get(route('dk.payment.admin.index'))->assertOk()->assertSee(__('payment::payment.title'));
    Livewire::actingAs($admin)->test(TransactionsTable::class)->assertSee($trx->order_id)
        ->set('search', 'no-such-order')->assertDontSee($trx->order_id);

    $status[$trx->order_id] = midtransStatus($trx, 'settlement');
    Livewire::actingAs($admin)->test(TransactionDetail::class)->call('open', ['id' => $trx->id])
        ->assertSee($trx->order_id)->call('recheck')->assertDispatched('dk-toast');
    expect($trx->refresh()->isPaid())->toBeTrue();
});
