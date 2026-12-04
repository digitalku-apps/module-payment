@php
    $t = fn (string $k, array $r = []) => __('payment::payment.'.$k, $r);
    $json = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $money = fn (int $v) => \Illuminate\Support\Number::currency($v, 'IDR', app()->getLocale() === 'id' ? 'id' : 'en', 0);
    $when = fn ($d) => $d?->setTimezone((string) preference('general.regional.timezone', null, config('app.timezone')))->format((string) preference('general.regional.date_format', null, 'd/m/Y').' H:i:s');
@endphp
<div>
    <x-dk::drawer name="payment-transaction" :title="$t('detail')" size="lg" :confirm-dirty="false"
                  x-on:dk-drawer-open.window="if ($event.detail.name === name) $wire.open($event.detail.params ?? {})">
        @if ($trx)
            <div class="space-y-6" data-payment-detail="{{ $trx->order_id }}">
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    <div><dt class="text-gray-500">{{ $t('columns.order_id') }}</dt><dd class="font-mono font-medium" dir="ltr">{{ $trx->order_id }}</dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.status') }}</dt><dd><x-dk::badge :variant="$trx->statusVariant()">{{ $t('statuses.'.$trx->status) }}@if ($trx->fraud_status && $trx->fraud_status !== 'accept') ({{ $trx->fraud_status }})@endif</x-dk::badge></dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.type') }}</dt><dd class="font-medium">{{ $typeLabel }} <span class="text-xs text-gray-400">#{{ $trx->payable_id }}</span></dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.amount') }}</dt><dd class="font-medium tabular-nums">{{ $money($trx->amount) }}</dd></div>
                    <div class="sm:col-span-2"><dt class="text-gray-500">{{ $t('columns.description') }}</dt><dd class="font-medium">{{ $trx->description ?? '—' }}</dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.method') }}</dt><dd class="font-medium">{{ $trx->payment_type ? str_replace('_', ' ', $trx->payment_type) : '—' }}</dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.customer') }}</dt><dd class="font-medium">{{ collect($trx->customer ?? [])->filter()->implode(' · ') ?: '—' }}</dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.time') }}</dt><dd>{{ $when($trx->created_at) }}</dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.expires_at') }}</dt><dd>{{ $when($trx->expires_at) ?? '—' }}</dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.paid_at') }}</dt><dd>{{ $when($trx->paid_at) ?? '—' }}</dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.fulfilled_at') }}</dt><dd>{{ $when($trx->fulfilled_at) ?? '—' }}</dd></div>
                    <div><dt class="text-gray-500">{{ $t('columns.checked_at') }}</dt><dd>{{ $when($trx->checked_at) ?? '—' }}</dd></div>
                    @if ($trx->provider_transaction_id)
                        <div><dt class="text-gray-500">{{ $t('columns.provider_id') }}</dt><dd class="font-mono text-xs" dir="ltr">{{ $trx->provider_transaction_id }}</dd></div>
                    @endif
                </dl>

                @if ($trx->note)
                    <x-dk::alert variant="danger" data-payment-note>{{ $t('notes.'.$trx->note) }}</x-dk::alert>
                @endif

                @if (! $trx->isPaid() && ! $trx->isRefunded())
                    <x-dk::button variant="outline" icon="refresh-cw" wire:click="recheck" wire:loading.attr="disabled" data-payment-recheck data-help="{{ $t('help.recheck') }}">{{ $t('recheck') }}</x-dk::button>
                @endif

                @if ($trx->items)
                    <div>
                        <h3 class="mb-2 text-sm font-semibold">{{ $t('items') }}</h3>
                        <ul class="divide-y divide-gray-100 rounded-md border border-gray-200 text-sm dark:divide-gray-800 dark:border-gray-800">
                            @foreach ($trx->items as $item)
                                <li class="flex gap-3 px-3 py-2"><span class="flex-1">{{ $item['name'] ?? '' }}</span><span class="tabular-nums text-gray-500">{{ (int) ($item['quantity'] ?? 1) }} × {{ $money((int) ($item['price'] ?? 0)) }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div>
                    <h3 class="mb-2 text-sm font-semibold">{{ $t('history') }}</h3>
                    <ol class="space-y-2 text-sm" data-payment-history>
                        @forelse ($trx->events as $event)
                            <li class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-gray-500">{{ $when($event->created_at) }}</span>
                                    <x-dk::badge variant="gray">{{ $t('sources.'.$event->source) }}</x-dk::badge>
                                    @if ($event->status)<span class="font-medium">{{ $t('statuses.'.$event->status) }}</span>@endif
                                    @if ($event->note)<span class="text-xs text-danger-600">{{ $t('notes.'.$event->note) }}</span>@endif
                                </div>
                                @if ($event->payload)
                                    <details class="mt-2"><summary class="cursor-pointer text-xs text-gray-500">{{ $t('raw') }}</summary>
                                        <pre class="mt-1 overflow-x-auto rounded bg-gray-50 p-2 text-xs dark:bg-gray-900" dir="ltr">{{ $json($event->payload) }}</pre>
                                    </details>
                                @endif
                            </li>
                        @empty
                            <li class="text-gray-500">—</li>
                        @endforelse
                    </ol>
                </div>

                @if ($trx->notification)
                    <div>
                        <h3 class="mb-2 text-sm font-semibold">{{ $t('last_notification') }}</h3>
                        <pre class="overflow-x-auto rounded-md bg-gray-50 p-3 text-xs dark:bg-gray-900" dir="ltr" data-payment-notification>{{ $json($trx->notification) }}</pre>
                    </div>
                @endif
            </div>
        @else
            <x-dk::skeleton :lines="6" />
        @endif
    </x-dk::drawer>
</div>
