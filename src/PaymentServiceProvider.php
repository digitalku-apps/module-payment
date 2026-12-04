<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment;

use Digitalku\Core\Access\PermissionRegistry;
use Digitalku\Core\Menu\MenuRegistry;
use Digitalku\Core\Modules\ModuleServiceProvider;
use Digitalku\Core\Settings\Card;
use Digitalku\Core\Settings\SettingsRegistry;
use Digitalku\Modules\Payment\Console\CheckPendingCommand;
use Digitalku\Modules\Payment\Livewire\TransactionDetail;
use Digitalku\Modules\Payment\Livewire\TransactionsTable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Throwable;

/**
 * Online payment (first provider: Midtrans Snap, redirect flow). Apps register
 * payable types in PaymentRegistry; the module starts payments, verifies and
 * confirms notifications through the status API, and calls the app back once
 * when a payment settles. Server key stored encrypted (Settings → Payment).
 */
class PaymentServiceProvider extends ModuleServiceProvider
{
    public function name(): string
    {
        return 'payment';
    }

    public function register(): void
    {
        parent::register();
        $this->app->singleton(PaymentRegistry::class);
        $this->app->singleton(MidtransClient::class);
        $this->app->singleton(Payment::class);
    }

    public function boot(): void
    {
        parent::boot();
        Livewire::component('dk-payment-transactions-table', TransactionsTable::class);
        Livewire::component('dk-payment-transaction-detail', TransactionDetail::class);

        if ($this->app->runningInConsole()) {
            $this->commands([CheckPendingCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            try {
                $enabled = (bool) setting('payment.midtrans.enabled', false);
            } catch (Throwable) {
                return; // not installed yet
            }
            if ($enabled) {
                $schedule->command('dk:payment:check-pending')->everyTenMinutes()->withoutOverlapping();
            }
        });
    }

    protected function bootRoutes(): void
    {
        parent::bootRoutes();
        if ($this->app->routesAreCached()) {
            return;
        }
        // Called by Midtrans: no session, cookies or CSRF; only a rate limit.
        Route::middleware('throttle:'.max(10, (int) config('dk-payment.webhook_rate_limit', 120)).',1')
            ->name('dk.payment.')->group($this->modulePath('routes/webhook.php'));
    }

    public function permissions(PermissionRegistry $permissions): void
    {
        $permissions->group('payment', 'payment::payment.permissions.group')
            ->resource('transactions', ['view'], 'payment::payment.permissions.transactions')
            ->resource('settings', ['update'], 'payment::payment.permissions.settings');
        $permissions->grant(PermissionRegistry::ADMIN, 'payment.*');
    }

    public function menus(MenuRegistry $menu): void
    {
        $menu->item('payment')->label('payment::payment.menu')->route('dk.payment.admin.index')
            ->icon('credit-card')->can('payment.transactions.view')->group('main')->order(60);
    }

    public function settings(SettingsRegistry $settings): void
    {
        $l = fn (string $key) => "payment::payment.settings.{$key}";

        $settings->category('payment', $l('label'))->icon('credit-card')->order(55)->permission('payment.settings.update')
            ->card('midtrans', $l('midtrans.label'), function (Card $c) use ($l) {
                $c->description($l('midtrans.description'));
                $c->toggle('enabled')->label($l('midtrans.enabled'))->help($l('midtrans.enabled_help'))->default(false);
                $c->radio('mode')->label($l('midtrans.mode'))->default('sandbox')
                    ->options(fn () => ['sandbox' => __('payment::payment.settings.midtrans.modes.sandbox'), 'production' => __('payment::payment.settings.midtrans.modes.production')])
                    ->rules('required|in:sandbox,production');
                $c->text('merchant_id')->label($l('midtrans.merchant_id'))->rules('nullable|string|max:50');
                $c->text('client_key')->label($l('midtrans.client_key'))->rules('nullable|string|max:100');
                $c->secret('server_key')->label($l('midtrans.server_key'))->help($l('midtrans.server_key_help'))->rules('nullable|string|max:100');
                $c->number('expiry_hours')->label($l('midtrans.expiry_hours'))->help($l('midtrans.expiry_hours_help'))->default(24)->rules('required|integer|between:1,720');
                $c->text('enabled_payments')->label($l('midtrans.enabled_payments'))->help($l('midtrans.enabled_payments_help'))
                    ->rules(['nullable', 'string', 'max:500', 'regex:/^[a-z0-9_,\s]*$/']);
                $c->view('payment::settings.midtrans');
                $c->keywords(['midtrans', 'snap', 'payment gateway', 'pembayaran online', 'server key', 'webhook']);
            });
    }
}
