<x-dk::layouts.admin :title="__('payment::payment.title')" :description="__('payment::payment.description')"
                     :breadcrumbs="[__('payment::payment.title') => null]">
    @can('payment.settings.update')
        <x-slot:actions>
            <x-dk::button variant="outline" icon="settings" :href="route('dk.admin.settings', ['category' => 'payment'])" data-help="{{ __('payment::payment.help.settings') }}">{{ __('payment::payment.settings.label') }}</x-dk::button>
        </x-slot:actions>
    @endcan
    @unless (app(\Digitalku\Modules\Payment\Payment::class)->enabled())
        <x-dk::alert variant="warning" class="mb-4" data-payment-disabled>{{ __('payment::payment.disabled_note') }}</x-dk::alert>
    @endunless
    <div data-help="{{ __('payment::payment.help.table') }}">
        <livewire:dk-payment-transactions-table />
    </div>

    <x-slot:drawers>
        <livewire:dk-payment-transaction-detail />
    </x-slot:drawers>
</x-dk::layouts.admin>
