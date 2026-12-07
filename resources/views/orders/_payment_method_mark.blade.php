{{-- ORD-32: the real logo(s) beside a payment method's name (QRIS, or the banks of the transfer accounts), 20px high.
     Decorative: the name is always written next to it. Nothing is drawn when a logo file is missing. The official
     QRIS file (ASPI) is a white mark on transparent; it is shown unaltered on a dark tile of the same height. --}}
@php
    $logos = $method === 'qris' ? ['qris'] : collect($accounts ?? $paymentAccounts ?? [])->map(fn ($account) => \App\Support\PaymentMethods::bankLogo($account->bank_name))->filter()->unique()->values()->all();
@endphp
@foreach ($logos as $logo)
    @if ($logo === 'qris')
        @if (\App\Support\PartnerLogos::file('qris'))<span class="inline-flex h-5 shrink-0 items-center bg-brand-black px-1" data-qris-tile><x-partner-logo name="qris" class="h-3.5" /></span>@endif
    @else
        <x-partner-logo :name="$logo" class="h-5" />
    @endif
@endforeach
