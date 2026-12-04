{{--
    "Pay online" button for apps. Renders nothing while online payment is off.
      <x-payment::pay-button type="siakad.tagihan" :id="$tagihan->id" />
      <x-payment::pay-button type="pmb.formulir" :id="$daftar->id" label="Bayar sekarang" button-class="btn btn-primary" />
    POSTs to dk.payment.start, which redirects to the Midtrans payment page.
    button-class: plain <button> with your classes (themes without the admin UI kit).
--}}
@props(['type', 'id', 'label' => null, 'variant' => 'primary', 'size' => 'md', 'buttonClass' => null])
@if (app(\Digitalku\Modules\Payment\Payment::class)->enabled())
    <form method="POST" action="{{ route('dk.payment.start') }}" {{ $attributes->merge(['class' => 'inline-block']) }} data-payment-pay>
        @csrf
        <input type="hidden" name="type" value="{{ $type }}">
        <input type="hidden" name="id" value="{{ $id }}">
        @if ($buttonClass !== null)
            <button type="submit" class="{{ $buttonClass }}">{{ $label ?? __('payment::payment.pay_online') }}</button>
        @else
            <x-dk::button type="submit" :variant="$variant" :size="$size" icon="credit-card">{{ $label ?? __('payment::payment.pay_online') }}</x-dk::button>
        @endif
    </form>
@endif
