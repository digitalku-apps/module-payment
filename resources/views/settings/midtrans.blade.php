{{-- Below the Midtrans fields: URLs to paste in the Midtrans dashboard (Settings → Payment → Notification URL / Finish URL). --}}
<div class="space-y-3 rounded-md bg-gray-50 p-4 text-sm dark:bg-gray-900" data-payment-urls>
    <div>
        <p class="font-medium">{{ __('payment::payment.settings.midtrans.notification_url') }}</p>
        <code class="mt-1 block overflow-x-auto whitespace-nowrap rounded bg-white px-3 py-2 text-xs dark:bg-gray-950" dir="ltr">{{ route('dk.payment.midtrans.notification') }}</code>
        <p class="mt-1 text-xs text-gray-500">{{ __('payment::payment.settings.midtrans.notification_url_help') }}</p>
    </div>
    <div>
        <p class="font-medium">{{ __('payment::payment.settings.midtrans.finish_url') }}</p>
        <code class="mt-1 block overflow-x-auto whitespace-nowrap rounded bg-white px-3 py-2 text-xs dark:bg-gray-950" dir="ltr">{{ route('dk.payment.return') }}</code>
        <p class="mt-1 text-xs text-gray-500">{{ __('payment::payment.settings.midtrans.finish_url_help') }}</p>
    </div>
</div>
