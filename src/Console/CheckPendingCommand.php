<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Console;

use Digitalku\Modules\Payment\MidtransClient;
use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\Payment;
use Digitalku\Modules\Payment\PaymentException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Safety net for late or lost notifications (scheduled every 10 minutes):
 * re-checks pending transactions at Midtrans, expires stale ones, and retries
 * the app's paid() callback for paid transactions it failed on.
 */
class CheckPendingCommand extends Command
{
    protected $signature = 'dk:payment:check-pending {--minutes= : Only transactions at least this many minutes old (default from config)}';

    /** @var list<string> */
    protected $aliases = ['payment:check-pending'];

    protected $description = 'Re-check pending payment transactions at the provider and expire stale ones';

    public function handle(Payment $payment, MidtransClient $midtrans): int
    {
        $minutes = (int) ($this->option('minutes') ?? config('dk-payment.check_after_minutes', 5));
        $giveUp = now()->subDays((int) config('dk-payment.check_max_days', 7));
        $counts = ['checked' => 0, 'paid' => 0, 'expired' => 0, 'errors' => 0, 'fulfilled' => 0];

        $pending = fn (Builder $q) => $q->where('status', Transaction::PENDING)
            ->orWhere(fn (Builder $q) => $q->where('status', Transaction::CAPTURE)->where('fraud_status', 'challenge'));

        Transaction::query()->where($pending)->where('created_at', '<=', now()->subMinutes($minutes))
            ->orderBy('id')->each(function (Transaction $trx) use ($payment, $midtrans, $giveUp, &$counts) {
                try {
                    if (($trx->expires_at !== null && $trx->expires_at->lt($giveUp)) || ! $midtrans->configured()) {
                        if ($trx->isExpired()) {
                            $payment->expire($trx);
                            $counts['expired']++;
                        }

                        return;
                    }
                    $trx = $payment->check($trx, 'schedule');
                    $counts['checked']++;
                    $counts['paid'] += (int) $trx->isPaid();
                    $counts['expired'] += (int) ($trx->status === Transaction::EXPIRE);
                } catch (PaymentException) {
                    $counts['errors']++; // reported by the client
                }
            });

        // Paid but the app was not told (its callback failed earlier).
        Transaction::query()->whereIn('status', [Transaction::SETTLEMENT, Transaction::CAPTURE])->whereNotNull('paid_at')
            ->whereNull('fulfilled_at')->orderBy('id')->each(function (Transaction $trx) use ($payment, &$counts) {
                try {
                    $counts['fulfilled'] += (int) $payment->fulfill($trx);
                } catch (Throwable $e) {
                    report($e);
                    $counts['errors']++;
                }
            });

        $this->info(__('payment::payment.command.done', $counts));

        return $counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
