<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Livewire;

use Digitalku\Core\UI\Table\Action;
use Digitalku\Core\UI\Table\Column;
use Digitalku\Core\UI\Table\DataTable;
use Digitalku\Core\UI\Table\Filter;
use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\PaymentRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;

/** Payment transactions (Transaksi pembayaran): search by order id, filter status/type/date. */
class TransactionsTable extends DataTable
{
    protected function query(): Builder
    {
        Gate::authorize('payment.transactions.view');

        return Transaction::query();
    }

    protected function tableKey(): string
    {
        return 'payment.transactions';
    }

    protected function defaultOrder(Builder $query): void
    {
        $query->orderByDesc('id');
    }

    protected function columns(): array
    {
        $t = fn (string $k) => __('payment::payment.'.$k);
        $registry = app(PaymentRegistry::class);
        $colors = collect(Transaction::STATUSES)->mapWithKeys(fn ($s) => [$t('statuses.'.$s) => (new Transaction(['status' => $s, 'fraud_status' => null]))->statusVariant()])->all();

        return [
            Column::make('created_at')->label($t('columns.time'))->dateTime()->sortable()->notToggleable(),
            Column::make('order_id')->label($t('columns.order_id'))->searchable(),
            Column::make('type')->label($t('columns.type'))->priority(2)->format(fn ($v) => $registry->label((string) $v)),
            Column::make('payable_id')->label($t('columns.payable'))->searchable()->priority(3),
            Column::make('description')->label($t('columns.description'))->searchable()->priority(2),
            Column::make('amount')->label($t('columns.amount'))->sortable()->alignEnd()
                ->format(fn ($v) => Number::currency((int) $v, 'IDR', app()->getLocale() === 'id' ? 'id' : 'en', 0)),
            Column::make('status')->label($t('columns.status'))->badge($colors)
                ->format(fn ($v, Model $r) => [$t('statuses.'.$v).($v === Transaction::CAPTURE && $r->getAttribute('fraud_status') === 'challenge' ? ' ('.$t('challenge').')' : '')]),
            Column::make('payment_type')->label($t('columns.method'))->priority(3)->format(fn ($v) => $v !== null ? str_replace('_', ' ', (string) $v) : '—'),
            Column::make('paid_at')->label($t('columns.paid_at'))->dateTime()->sortable()->priority(2),
        ];
    }

    protected function filters(): array
    {
        $t = fn (string $k) => __('payment::payment.'.$k);

        return [
            Filter::select('status')->label($t('columns.status'))
                ->options(collect(Transaction::STATUSES)->mapWithKeys(fn ($s) => [$s => $t('statuses.'.$s)])->all()),
            Filter::select('type')->label($t('columns.type'))
                ->options(fn () => Transaction::query()->distinct()->orderBy('type')->pluck('type')
                    ->mapWithKeys(fn ($type) => [$type => app(PaymentRegistry::class)->label((string) $type)])->all()),
            Filter::date('from')->label($t('columns.from'))->advanced()
                ->query(fn (Builder $q, string $v) => $q->whereDate('created_at', '>=', $v)),
            Filter::date('until')->label($t('columns.until'))->advanced()
                ->query(fn (Builder $q, string $v) => $q->whereDate('created_at', '<=', $v)),
        ];
    }

    protected function actions(): array
    {
        $t = fn (string $k) => __('payment::payment.'.$k);

        return [
            Action::drawer('view', 'payment-transaction')->label($t('detail'))->icon('eye'),
            Action::make('recheck')->label($t('recheck'))->icon('refresh-cw')->can('payment.transactions.view')
                ->visible(fn (Model $r) => $r instanceof Transaction && ! $r->isPaid() && ! $r->isRefunded())
                ->handle(function (Model $record) {
                    /** @var Transaction $record */
                    $this->dispatch('dk-toast', ...TransactionDetail::recheckTransaction($record));

                    return null;
                }),
        ];
    }

    protected function emptyMessage(): string
    {
        return __('payment::payment.empty');
    }
}
