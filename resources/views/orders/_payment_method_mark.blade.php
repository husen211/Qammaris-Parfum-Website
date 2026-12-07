{{-- ORD-32: the real logo(s) beside a payment method's name (QRIS, or the banks of the transfer accounts), 20px high.
     Decorative: the name is always written next to it. Nothing is drawn when a logo file is missing. --}}
@php
    $logos = $method === 'qris' ? ['qris'] : collect($accounts ?? $paymentAccounts ?? [])->map(fn ($account) => \App\Support\PaymentMethods::bankLogo($account->bank_name))->filter()->unique()->values()->all();
@endphp
@foreach ($logos as $logo)
    <x-partner-logo :name="$logo" class="h-5" />
@endforeach
