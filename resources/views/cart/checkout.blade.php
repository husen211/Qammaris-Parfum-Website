@extends('layouts.app')
@section('title', 'Checkout - Qammaris Perfumes')
@section('robots', 'noindex,nofollow')
{{-- ORD-30: a task page: the brand and "Pesanan Saya" on top, no site menu or footer. --}}
@section('minimal_chrome', '1')
@push('meta')
    <meta name="referrer" content="no-referrer">
@endpush

@php
    $fieldClass = 'mt-2 min-h-12 w-full border border-gray-300 bg-white px-3 py-3 text-base text-brand-black focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black aria-[invalid=true]:border-red-700';
    $choiceClass = 'flex min-h-14 cursor-pointer items-start gap-3 border border-gray-300 bg-white p-4 [touch-action:manipulation] [-webkit-tap-highlight-color:transparent] active:bg-gray-50 has-[:checked]:border-brand-black has-[:checked]:bg-[#FAF8F3] has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-brand-black';
    $delivery = old('delivery');
    $isDelivery = in_array($delivery, ['local_delivery', 'intercity'], true);
    $canSubmit = $whatsappAvailable || $savesOrder;
    // PAPERBAG-01: a member's paperbag can be free; the page asks for the typed number.
    $asksPaperbagBenefit = $savesOrder && \App\Actions\Orders\MemberBenefits::enabled();
    // Only shown without checkout pricing; with it the courier options come from cart._shipping.
    $deliveries = config('orders.checkout_deliveries');
    $deliveries['intercity']['logos'] = ['jnt'];
    // ORD-13: more than one piece of a product needs a stock check before paying (Owner 2026-11-11), unless the cart
    // already checked it against App stock (STOCK-02, Owner 2026-12-18).
    $needsStockCheck = collect($items)->contains(fn ($item) => $item['quantity'] > 1 && ! ($item['stock_checked'] ?? false));
    // ORD-32: two steps on one page. Step 2 opens again after a refused "Bayar" that was right about step 1, and for the form
    // kept while the customer was in WhatsApp (MEMBER-03, `checkout_step`), as long as the courier is still offered.
    $memberError = $errors->first('member') ?: $errors->first('points') ?: $errors->first('vouchers') ?: $errors->first('vouchers.*');
    $stepOneErrors = collect($errors->keys())->reject(fn ($key) => \Illuminate\Support\Str::is(['payment_preference', 'member', 'points', 'vouchers*'], $key));
    $courierKept = $delivery === 'pickup' || $shippingSelected || old('shipping_option') === 'manual';
    $startStep = $twoSteps && $stepOneErrors->isEmpty() && $courierKept && ($errors->any() || (int) old('checkout_step') === 2) ? 2 : 1;
    $memberPoints = $twoSteps ? ($memberPoints ?? null) : null;
    $alert = session('error') ?? match (true) {
        ! $errors->any() => null,
        $startStep === 1 => 'Periksa data yang ditandai di bawah.',
        $errors->has('payment_preference') => 'Pilih metode pembayaran di bawah.',
        // The card says it, where the points are.
        $memberPoints !== null => null,
        default => $memberError,
    };
    $submitLabel = match (true) {
        $twoSteps => $startStep === 1 ? 'Pilih pembayaran' : ($needsStockCheck ? 'Pesan & minta cek stok' : 'Bayar'),
        $autoShipping => $needsStockCheck ? 'Pesan & minta cek stok' : 'Lanjut ke pembayaran',
        $savesOrder && $whatsappAvailable => 'Pesan & lanjut ke WhatsApp',
        $savesOrder => 'Pesan sekarang',
        $whatsappAvailable => 'Lanjut ke WhatsApp',
        default => 'Kontak belum tersedia',
    };
    // UI-FIT-01: in the phone's bottom bar the button sits beside "Total tagihan"; long labels get a short form there so
    // neither the total nor the button breaks onto two lines. The full label stays from lg (the summary's own button).
    $shortLabels = [
        'Pesan & minta cek stok' => 'Pesan',
        'Pesan & minta cek ongkir' => 'Pesan',
        'Pesan & lanjut ke WhatsApp' => 'Pesan',
        'Lanjut ke pembayaran' => 'Lanjut',
        'Menyimpan pesanan…' => 'Menyimpan…',
    ];
@endphp

@section('content')
<section class="bg-white px-4 pb-40 pt-6 md:pt-10 lg:pb-16" aria-labelledby="checkout-title">
    <div class="mx-auto max-w-5xl">
        <a href="{{ route('cart.index') }}" class="inline-flex min-h-11 items-center gap-2 text-sm text-gray-600 hover:text-brand-black focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">← Kembali ke keranjang</a>
        <h1 id="checkout-title" class="mt-4 font-mayluxa text-3xl text-brand-black md:text-4xl">Checkout</h1>
        @unless ($savesOrder)
            <p class="mt-3 max-w-xl text-sm leading-6 text-gray-600">Lengkapi data penerima. Rincian produk dan alamat akan disiapkan untuk dikirim ke WhatsApp Qammaris.</p>
        @endunless
        @if ($twoSteps)
            {{-- ORD-32: 1 Pengiriman · 2 Pembayaran (kliketc.com style); the order is made on step 2. --}}
            <ol class="mt-4 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm" aria-label="Langkah checkout" data-step-indicator>
                @foreach ([1 => 'Pengiriman', 2 => 'Pembayaran'] as $number => $label)
                    <li data-step-mark="{{ $number }}" data-active="{{ $startStep === $number ? 'true' : 'false' }}" @if ($startStep === $number) aria-current="step" @endif class="flex items-center gap-2 text-gray-500 data-[active=true]:font-semibold data-[active=true]:text-brand-black {{ $number > 1 ? "before:text-gray-400 before:content-['·']" : '' }}">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full border border-current text-xs tabular-nums" aria-hidden="true">{{ $number }}</span>{{ $label }}
                    </li>
                @endforeach
            </ol>
        @endif
        @if ($alert)
            <div role="alert" class="mt-6 border border-red-200 bg-red-50 p-4 text-sm text-red-800">{{ $alert }}</div>
        @endif
        <form action="{{ route('cart.checkout') }}" method="POST" data-order-checkout @if ($autoShipping) data-auto-shipping @endif @if ($twoSteps) data-checkout-step="{{ $startStep }}" @endif class="mt-6 grid items-start gap-8 lg:grid-cols-[minmax(0,1fr)_22rem] lg:gap-12">
            @csrf
            <input type="hidden" name="checkout_quote" value="{{ $checkoutQuote }}">
            @if ($savesOrder)
                <input type="hidden" name="checkout_key" value="{{ $checkoutKey }}">
            @endif
            {{-- ORD-30 (Owner 2026-12-07): with checkout pricing the page starts at "Alamat pengiriman" (name and phone
                 included); there is no separate contact section. --}}
            <div class="min-w-0">
            <section @unless ($savesOrder && $autoShipping) aria-labelledby="recipient-title" @endunless @if ($twoSteps) data-step-panel="1" @if ($startStep !== 1) hidden @endif @endif class="min-w-0">
                @unless ($savesOrder && $autoShipping)
                    <h2 id="recipient-title" class="font-mayluxa text-2xl text-brand-black">Data penerima</h2>
                    <p class="mt-2 text-xs text-gray-500">{{ $savesOrder ? 'Nama dan nomor HP wajib diisi. Alamat hanya untuk pengiriman.' : 'Nama, nomor HP, dan alamat wajib diisi.' }}</p>
                @endunless
                <div class="@unless ($savesOrder && $autoShipping) mt-6 @endunless space-y-5">
                    @if ($savesOrder && $autoShipping)
                        @include('cart._shipping', ['contactFields' => true])
                    @else
                        @include('cart._recipient_fields')
                    @endif

                    @if ($savesOrder && $autoShipping)
                    @elseif ($savesOrder)
                        <fieldset @if ($errors->has('delivery')) aria-describedby="delivery-error" @endif>
                            <legend class="text-sm font-medium text-brand-black">Cara pengiriman <span aria-hidden="true">*</span></legend>
                            <div class="mt-3 space-y-3">
                                @foreach ($deliveries as $value => $option)
                                    <label class="{{ $choiceClass }}">
                                        <input type="radio" name="delivery" value="{{ $value }}" @checked($delivery === $value) required class="mt-1 h-5 w-5 shrink-0 accent-brand-black" data-delivery>
                                        <span class="min-w-0 flex-1">
                                            {{-- ORD-15: the courier logos next to the name (Owner 2026-11-11). --}}
                                            <span class="flex flex-wrap items-center gap-x-3 gap-y-1"><span class="text-base font-medium text-brand-black">{{ $option['label'] }}</span>@foreach ($option['logos'] ?? [] as $logo)<x-partner-logo :name="$logo" class="h-4" />@endforeach</span>
                                            <span class="mt-0.5 block text-sm leading-5 text-gray-600">{{ $option['help'] }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            @error('delivery') <p id="delivery-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                        </fieldset>
                    @endif

                    {{-- ORD-16: with checkout pricing the address lives in the shipping partial (address before options). --}}
                    @unless ($autoShipping)
                    <div @if ($savesOrder) data-delivery-only @if (! $isDelivery) hidden @endif @endif class="space-y-5">
                        <div>
                            <label for="customer_address" class="block text-sm font-medium text-brand-black">Alamat lengkap <span aria-hidden="true">*</span></label>
                            <textarea id="customer_address" name="customer_address" rows="4" @if (! $savesOrder || $isDelivery) required @endif minlength="{{ $savesOrder ? 10 : 15 }}" maxlength="500" autocomplete="street-address" aria-describedby="address-help{{ $errors->has('customer_address') ? ' customer_address-error' : '' }}" aria-invalid="{{ $errors->has('customer_address') ? 'true' : 'false' }}" class="mt-2 w-full resize-y border border-gray-300 px-3 py-3 text-base leading-6 focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black">{{ old('customer_address') }}</textarea>
                            <p id="address-help" class="mt-2 text-xs leading-5 text-gray-500">{{ match (true) { $autoShipping => 'Isi jalan, nomor rumah, dan patokan supaya kurir mudah menemukan alamat.', $savesOrder => 'Isi jalan, nomor rumah, dan patokan. Untuk pengiriman dalam kota, kirim juga Sharelok di WhatsApp.', default => 'Isi jalan, nomor rumah, kelurahan, kecamatan, kota/kabupaten, dan provinsi.' } }}</p>
                            @error('customer_address') <p id="customer_address-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                        </div>
                        @if ($savesOrder && ! $autoShipping)
                            <div class="grid gap-5 sm:grid-cols-2">
                                @foreach (['subdistrict' => ['Kelurahan', 'address-level4'], 'district' => ['Kecamatan', 'address-level3']] as $field => [$label, $autocomplete])
                                    <div>
                                        <label for="{{ $field }}" class="block text-sm font-medium text-brand-black">{{ $label }} <span class="font-normal text-gray-500">(opsional)</span></label>
                                        <input id="{{ $field }}" name="{{ $field }}" value="{{ old($field) }}" maxlength="80" autocomplete="{{ $autocomplete }}" aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}" @error($field) aria-describedby="{{ $field }}-error" @enderror class="{{ $fieldClass }}">
                                        @error($field) <p id="{{ $field }}-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                                    </div>
                                @endforeach
                            </div>
                        @endif
                        {{-- ORD-13: the pin or the J&T destination already says where; no second kecamatan/postcode question. --}}
                        <div @if ($autoShipping) hidden @endif>
                            <label for="customer_postcode" class="block text-sm font-medium text-brand-black">Kode pos <span class="font-normal text-gray-500">(opsional)</span></label>
                            <input id="customer_postcode" name="customer_postcode" value="{{ old('customer_postcode') }}" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" autocomplete="postal-code" aria-invalid="{{ $errors->has('customer_postcode') ? 'true' : 'false' }}" @error('customer_postcode') aria-describedby="customer_postcode-error" @enderror class="mt-2 min-h-12 w-full border border-gray-300 px-3 py-3 text-base focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black sm:max-w-40">
                            @error('customer_postcode') <p id="customer_postcode-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    @endunless

                    @if ($savesOrder)
                        <fieldset @if ($errors->has('packaging')) aria-describedby="packaging-error" @endif>
                            <legend class="text-sm font-medium text-brand-black">Paperbag <span aria-hidden="true">*</span></legend>
                            <div class="mt-3 grid grid-cols-2 gap-3">
                                @foreach (\App\Models\OnlineOrder::PACKAGING as $value => $title)
                                    <label class="{{ $choiceClass }} items-center">
                                        <input type="radio" name="packaging" value="{{ $value }}" @checked(old('packaging') === $value) required class="h-5 w-5 shrink-0 accent-brand-black" data-packaging>
                                        <span class="text-base text-brand-black">{{ $title }}
                                            @if ($value === 'paperbag')
                                                <span class="block text-sm text-gray-600" data-paperbag-price>+ {{ format_rupiah($paperbagFee) }}</span>
                                                <span class="mt-1 block text-xs font-semibold text-[#8A6A2E]" data-paperbag-benefit hidden></span>
                                            @else
                                                <span class="block text-sm text-gray-600">Rp 0</span>
                                            @endif
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            @error('packaging') <p id="packaging-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                        </fieldset>
{{-- ORD-13: with checkout pricing, transfer or QRIS is chosen on the payment page after ordering. --}}
                        @unless ($autoShipping)
                        <fieldset aria-describedby="payment-help{{ $errors->has('payment_preference') ? ' payment_preference-error' : '' }}">
                            <legend class="text-sm font-medium text-brand-black">Pembayaran <span aria-hidden="true">*</span></legend>
                            <div class="mt-3 grid grid-cols-2 gap-3">
                                @foreach (config('orders.payment_preferences') as $value => $title)
                                    <label class="{{ $choiceClass }} items-center">
                                        <input type="radio" name="payment_preference" value="{{ $value }}" @checked(old('payment_preference') === $value) required class="h-5 w-5 shrink-0 accent-brand-black">
                                        <span class="text-base text-brand-black">{{ $title }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p id="payment-help" class="mt-2 text-xs leading-5 text-gray-500">{{ $autoShipping ? 'Bayar setelah admin mengonfirmasi stok di WhatsApp.' : 'Bayar setelah admin mengonfirmasi total dan ongkir di WhatsApp.' }}</p>
                            @error('payment_preference') <p id="payment_preference-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                        </fieldset>
                        @endunless
                        {{-- ORD-10: only a local courier can be paid on arrival; J&T ongkir is always part of the payment. --}}
                        <fieldset data-local-only @if ($delivery !== 'local_delivery' || ($autoShipping && old('shipping_option') !== 'manual')) hidden @endif aria-describedby="shipping-payment-help{{ $errors->has('shipping_payment') ? ' shipping_payment-error' : '' }}">
                            <legend class="text-sm font-medium text-brand-black">Metode pembayaran ongkir <span aria-hidden="true">*</span></legend>
                            <div class="mt-3 grid grid-cols-2 gap-3">
                                @foreach (\App\Models\OnlineOrder::CUSTOMER_SHIPPING_PAYMENTS as $value => $title)
                                    <label class="{{ $choiceClass }} items-center">
                                        <input type="radio" name="shipping_payment" value="{{ $value }}" @checked(old('shipping_payment') === $value) @if ($delivery === 'local_delivery' && (! $autoShipping || old('shipping_option') === 'manual')) required @endif class="h-5 w-5 shrink-0 accent-brand-black" data-shipping-payment>
                                        <span class="text-base text-brand-black">{{ $title }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p id="shipping-payment-help" class="mt-2 text-xs leading-5 text-gray-500">Bayar langsung ke driver: ongkir dibayar saat pesanan tiba dan tidak masuk total pembayaran.</p>
                            @error('shipping_payment') <p id="shipping_payment-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                        </fieldset>
                    @endif

                    <div>
                        <label for="customer_note" class="block text-sm font-medium text-brand-black">Catatan pesanan <span class="font-normal text-gray-500">(opsional)</span></label>
                        <textarea id="customer_note" name="customer_note" rows="2" maxlength="300" aria-invalid="{{ $errors->has('customer_note') ? 'true' : 'false' }}" @error('customer_note') aria-describedby="customer_note-error" @enderror class="mt-2 w-full resize-y border border-gray-300 px-3 py-3 text-base focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black">{{ old('customer_note') }}</textarea>
                        @error('customer_note') <p id="customer_note-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                    </div>
                </div>
            </section>
            @if ($twoSteps)
                {{-- ORD-32 step 2: the recap with "Ubah", a member's points and vouchers, then the ways to pay (none chosen); "Bayar"
                     makes the order. --}}
                <section data-step-panel="2" @if ($startStep !== 2) hidden @endif aria-labelledby="payment-step-title" class="min-w-0">
                    <h2 id="payment-step-title" tabindex="-1" data-step-heading class="font-mayluxa text-2xl text-brand-black focus:outline-none">Pembayaran</h2>
                    <div class="mt-4 flex items-start gap-3 border border-gray-200 p-4" data-step-recap>
                        <dl class="min-w-0 flex-1 space-y-3 text-sm leading-6">
                            <div data-recap-row hidden><dt class="text-gray-500">Pemesan</dt><dd class="break-words text-brand-black" data-recap="buyer"></dd></div>
                            <div data-recap-row><dt class="text-gray-500">Penerima</dt><dd class="break-words text-brand-black" data-recap="recipient"></dd></div>
                            <div data-recap-row><dt class="text-gray-500">Alamat</dt><dd class="break-words text-brand-black" data-recap="address"></dd></div>
                            <div data-recap-row><dt class="text-gray-500">Pengiriman</dt><dd class="break-words text-brand-black" data-recap="shipping"></dd></div>
                        </dl>
                        <button type="button" data-step-back class="flex min-h-11 shrink-0 items-center px-2 text-sm font-semibold text-brand-black underline underline-offset-4 [touch-action:manipulation] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">Ubah</button>
                    </div>
                    @if ($memberPoints) @include('cart._member_points') @endif
                    <fieldset class="mt-6" aria-describedby="payment-error" data-payment-methods @if ($errors->has('payment_preference')) data-asked @endif>
                        <legend class="text-sm font-medium text-brand-black">Metode pembayaran <span aria-hidden="true">*</span></legend>
                        <div class="mt-3 space-y-3">
                            @foreach ($payMethods as $method)
                                <label class="{{ $choiceClass }} items-center">
                                    <input type="radio" name="payment_preference" value="{{ $method }}" @checked(old('payment_preference') === $method) class="h-5 w-5 shrink-0 accent-brand-black" data-payment-choice>
                                    <span class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-x-3 gap-y-1">
                                        <span class="text-base font-medium text-brand-black">{{ $method === 'transfer' ? $transferLabel : \App\Support\PaymentMethods::label($method) }}</span>
                                        <span class="flex items-center gap-2">@include('orders._payment_method_mark', ['method' => $method, 'accounts' => $paymentAccounts])</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        <p id="payment-error" data-payment-error role="alert" class="mt-2 text-sm text-red-700" @unless ($errors->has('payment_preference')) hidden @endunless>{{ $errors->first('payment_preference') ?: 'Pilih metode pembayaran.' }}</p>
                        <p class="mt-3 text-xs leading-5 text-gray-500">{{ $needsStockCheck ? 'Stok dicek admin dulu. Setelah itu QRIS atau rekening muncul di halaman pesanan.' : 'QRIS atau nomor rekening muncul di halaman pesanan.' }}</p>
                    </fieldset>
                </section>
                @vite('resources/js/checkout-steps.js')
            @endif
            </div>
            <aside class="min-w-0 border border-gray-200 bg-[#FAF8F3] p-5 lg:sticky lg:top-6 lg:p-6" aria-labelledby="order-summary-title">
                <h2 id="order-summary-title" class="font-mayluxa text-2xl text-brand-black">Pesanan Anda</h2>
                <div class="mt-5 divide-y divide-gray-200">
                    @foreach ($items as $item)
                        <article class="flex gap-3 py-4 first:pt-0">
                            <img src="{{ $item['image'] }}" alt="" width="64" height="80" class="h-20 w-16 shrink-0 bg-white object-contain" loading="lazy" decoding="async">
                            <div class="min-w-0 flex-1">
                                <p class="break-words text-sm font-medium leading-5 text-brand-black">{{ $item['product_name'] }}</p>
                                <p class="mt-1 text-xs text-gray-600">{{ $item['volume'] }} ml · {{ $item['quantity'] }} × {{ $item['formatted_unit_price'] }}</p>
                                <p class="mt-1 text-xs text-emerald-700">{{ $item['availability_label'] }}</p>
                                <p class="mt-2 text-sm font-semibold">{{ $item['formatted_price'] }}</p>
                            </div>
                        </article>
                    @endforeach
                </div>
                <div class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-5">
                    <span class="text-sm text-gray-600">Subtotal produk</span><strong class="text-xl tabular-nums">{{ format_rupiah($subtotal) }}</strong>
                </div>
                @if ($savesOrder)
                    {{-- ORD-04: paperbag Rp4.000 per order; the server snapshots the same amount on the order. PAPERBAG-01:
                         checkout-paperbag.js asks whether the typed number's member tier makes it free. --}}
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-3 text-sm text-gray-700" data-paperbag-summary data-fee="{{ (int) $paperbagFee }}" data-subtotal="{{ (int) \App\Support\Rupiah::minorUnits($subtotal) / 100 }}" @if ($asksPaperbagBenefit) data-benefit-url="{{ route('cart.checkout.paperbag') }}" @endif>
                        <span>Paperbag</span><span class="tabular-nums" data-paperbag-amount>{{ old('packaging') === 'paperbag' ? format_rupiah($paperbagFee) : 'Belum dipilih' }}</span>
                    </div>
                    <div class="mt-2 flex items-start justify-between gap-3 text-sm text-gray-700">
                        <span class="min-w-0">Ongkir<span class="block text-xs font-semibold text-[#8A6A2E]" data-ongkir-discount hidden></span></span><span class="shrink-0 text-right tabular-nums"><s class="mr-1 text-xs text-gray-400" data-ongkir-price hidden></s><span data-ongkir-summary>{{ $delivery === 'local_delivery' && old('shipping_payment') === 'cash_to_driver' ? 'Dibayar langsung ke driver' : 'Menunggu konfirmasi staf' }}</span></span>
                    </div>
                    @if ($memberPoints)
                        <div hidden class="mt-2 flex items-center justify-between gap-3 text-sm text-gray-700">
                            <span class="min-w-0">Poin &amp; voucher member</span><span class="shrink-0 tabular-nums" data-member-discount></span>
                        </div>
                    @endif
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-3">
                        <span class="text-sm text-gray-600" data-total-label>Total</span><strong class="text-lg tabular-nums" data-running-total>{{ format_rupiah(\App\Support\Rupiah::decimal(\App\Support\Rupiah::minorUnits($subtotal) + (old('packaging') === 'paperbag' ? $paperbagFee * 100 : 0))) }}</strong>
                    </div>
                @else
                    <p class="mt-3 text-xs leading-5 text-gray-600">Ongkir dan pembayaran dilanjutkan di WhatsApp.</p>
                @endif
                {{-- ORD-30: on phones the submit button sits in a bar fixed to the bottom of the screen, beside "Total
                     tagihan" (tap: the breakdown opens above it); from lg on it is the summary's own button again. --}}
                <div data-checkout-bar class="fixed inset-x-0 bottom-0 z-40 border-t border-gray-200 bg-white px-4 pb-[max(0.75rem,env(safe-area-inset-bottom))] pt-3 shadow-[0_-6px_16px_rgba(0,0,0,0.06)] lg:static lg:z-auto lg:mt-6 lg:border-0 lg:bg-transparent lg:p-0 lg:shadow-none">
                    @if ($savesOrder)
                        <dl id="checkout-breakdown" data-bar-breakdown hidden class="mx-auto mb-3 max-w-5xl space-y-1.5 border-b border-gray-100 pb-3 text-sm text-gray-700 lg:hidden">
                            <div class="flex justify-between gap-3"><dt>Subtotal produk</dt><dd class="tabular-nums">{{ format_rupiah($subtotal) }}</dd></div>
                            <div class="flex justify-between gap-3"><dt>Paperbag</dt><dd class="tabular-nums" data-bar-paperbag>{{ old('packaging') === 'paperbag' ? format_rupiah($paperbagFee) : 'Belum dipilih' }}</dd></div>
                            <div class="flex justify-between gap-3"><dt>Ongkir</dt><dd class="text-right tabular-nums" data-bar-ongkir></dd></div>
                            @if ($memberPoints)
                                <div hidden class="flex justify-between gap-3"><dt>Poin &amp; voucher member</dt><dd class="shrink-0 tabular-nums" data-bar-member></dd></div>
                            @endif
                        </dl>
                    @endif
                    <div class="mx-auto flex max-w-5xl items-center gap-3 lg:block">
                        @if ($savesOrder)
                            <button type="button" data-bar-toggle aria-expanded="false" aria-controls="checkout-breakdown" class="flex min-h-12 min-w-0 flex-1 flex-col items-start justify-center text-left [touch-action:manipulation] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black lg:hidden">
                                <span class="text-xs text-gray-600">Total tagihan</span>
                                <span class="flex items-center gap-1 text-lg font-semibold leading-6 text-brand-black"><span class="whitespace-nowrap tabular-nums" data-bar-total>{{ format_rupiah(\App\Support\Rupiah::decimal(\App\Support\Rupiah::minorUnits($subtotal) + (old('packaging') === 'paperbag' ? $paperbagFee * 100 : 0))) }}</span><svg aria-hidden="true" data-bar-chevron class="h-4 w-4 shrink-0 rotate-180 text-gray-600 transition-transform motion-reduce:transition-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg></span>
                                <span class="sr-only">Lihat rincian</span>
                            </button>
                        @endif
                        <button type="submit" @disabled(! $canSubmit) class="flex min-h-12 items-center justify-center bg-brand-black px-4 text-xs font-semibold uppercase text-white [touch-action:manipulation] hover:bg-gray-800 active:bg-gray-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-600 gap-3 lg:min-h-14 lg:w-full {{ $savesOrder ? 'shrink-0 whitespace-nowrap text-center tracking-wider lg:tracking-widest' : 'w-full tracking-widest' }}" @if ($autoShipping) data-label-check="{{ $needsStockCheck ? 'Pesan & minta cek stok' : 'Pesan & minta cek ongkir' }}" data-label-pay="{{ $twoSteps ? 'Bayar' : $submitLabel }}" data-needs-check="{{ $needsStockCheck ? '1' : '0' }}" @if ($twoSteps) data-label-step="Pilih pembayaran" @endif @endif>@if ($whatsappAvailable && ! $autoShipping)<x-icon name="whatsapp" class="text-[1.2rem]" />@endif @if ($savesOrder)<span class="hidden lg:inline"><span data-submit-label>{{ $submitLabel }}</span></span><span class="lg:hidden" data-submit-label-short>{{ $shortLabels[$submitLabel] ?? $submitLabel }}</span>@else<span data-submit-label>{{ $submitLabel }}</span>@endif</button>
                    </div>
                    <p data-order-feedback role="status" aria-live="polite" class="mx-auto mt-1 max-w-5xl text-xs text-gray-600 empty:hidden lg:mt-2 lg:min-h-5"></p>
                </div>
                @if ($autoShipping)
                    <p class="mt-3 text-xs leading-5 text-gray-600" data-next-hint @if ($startStep !== 1) hidden @endif>{{ $needsStockCheck
                        ? 'Stok dicek admin dulu, lalu pesanan bisa dibayar.'
                        : 'Pilih QRIS atau transfer di langkah berikutnya.' }}</p>
                @elseif ($savesOrder)
                    <p class="mt-3 text-xs leading-5 text-gray-600">Pesanan diproses setelah admin mengonfirmasi lewat WhatsApp. Data penerima disimpan hanya untuk mengurus pesanan ini dan hanya dapat dilihat tim Qammaris.</p>
                @else
                    <p class="mt-3 text-xs leading-5 text-gray-600">Data penerima diteruskan ke WhatsApp. Setelah terbuka, tekan Kirim untuk mengirim pesanan.</p>
                @endif
            </aside>
        </form>
    </div>
</section>
@endsection
@push('scripts')
@if ($asksPaperbagBenefit) @vite('resources/js/checkout-paperbag.js') @endif
<script>
const orderForm = document.querySelector('[data-order-checkout]');
const orderSubmit = orderForm?.querySelector('button[type="submit"]');
const orderFeedback = document.querySelector('[data-order-feedback]');
const orderLabel = orderSubmit?.querySelector('[data-submit-label]') ?? orderSubmit;
const initialOrderLabel = orderLabel?.textContent;
// UI-FIT-01: the phone bar's short label follows every change of the full one.
const shortOrderLabels = @json($shortLabels);
const orderLabelShort = orderSubmit?.querySelector('[data-submit-label-short]');
let orderSending = false;
let orderRetryTimer;
// MEMBER-03: "Kirim ke orang lain" asks for the customer's own number; only that one has to be on WhatsApp then.
const otherBuyer = orderForm?.querySelector('[data-other-buyer]');
const syncBuyer = () => {
    if (!otherBuyer) return;
    const field = orderForm.querySelector('[data-buyer-number]');
    field.hidden = !otherBuyer.checked;
    field.querySelector('input').required = otherBuyer.checked;
    orderForm.querySelector('[data-recipient-orders]').hidden = otherBuyer.checked;
    orderForm.querySelector('[data-recipient-apart]').hidden = !otherBuyer.checked;
};
otherBuyer?.addEventListener('change', syncBuyer);
// ORD-04: the address block belongs to delivery only; pickup sends no address.
const deliveryOnly = orderForm?.querySelector('[data-delivery-only]');
const autoShipping = orderForm?.hasAttribute('data-auto-shipping');
const rupiah = (value) => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);
// ORD-16: with checkout pricing the delivery type is a hidden field the shipping script keeps in step.
const deliveryChoice = () => orderForm.querySelector('[data-delivery-value]')?.value ?? orderForm.querySelector('[data-delivery]:checked')?.value ?? '';
// ORD-26: with checkout pricing "Ambil di toko" is one of the shipping choices; nothing chosen yet still needs one.
const wantsDelivery = () => autoShipping
    ? orderForm.querySelector('[data-shipping-choice]:checked:not(:disabled)')?.dataset.kind !== 'pickup'
    : ['local_delivery', 'intercity'].includes(deliveryChoice());
// ORD-13: the courier option the customer picked (radios of hidden panels are disabled by the shipping script).
const shippingChoice = () => orderForm.querySelector('[data-shipping-choice]:checked:not(:disabled)');
const syncDelivery = () => {
    const choice = deliveryChoice();
    if (deliveryOnly) {
        const delivers = choice === 'local_delivery' || choice === 'intercity';
        deliveryOnly.hidden = !delivers;
        orderForm.querySelector('#customer_address').required = delivers;
    }
    // ORD-10: "Metode pembayaran ongkir" is asked for the local courier only, and with ORD-13 only when staff price it.
    const localOnly = orderForm?.querySelector('[data-local-only]');
    if (localOnly) {
        const asks = choice === 'local_delivery' && (!autoShipping || shippingChoice()?.value === 'manual');
        localOnly.hidden = !asks;
        orderForm.querySelectorAll('[data-shipping-payment]').forEach((input) => { input.required = asks; });
    }
    syncOrder();
};
// Everything that changes the price or the button ends here: the ongkir, then the total, the ways to pay and the button.
const syncOrder = () => {
    const shown = orderShown();
    const total = syncTotal(syncOngkir());
    // Ongkir confirmed by staff, or a stock check, comes before paying (ORD-13). A way to pay stays needed then, at any total, and
    // when the server has just asked for one.
    const staffFirst = orderSubmit?.dataset.needsCheck === '1' || (deliveryChoice() !== 'pickup' && shippingChoice()?.value === 'manual');
    const ways = orderForm?.querySelector('[data-payment-methods]');
    const nothingToPay = total === 0 && !staffFirst && ways?.dataset.asked === undefined;
    // Back from WhatsApp or with points: only the answer tells how much is left to pay, and how much room the card takes.
    const asking = memberCard?.matches('[data-started][data-state="loading"]:not([hidden])') ?? false;
    if (ways) ways.hidden = ways.disabled = nothingToPay || asking;
    syncButton({ staffFirst, nothingToPay, asking });
    // A tap just before this change was meant for what stood there (checkout-steps.js).
    if (shown !== orderShown()) orderForm?.dispatchEvent(new CustomEvent('checkout-total'));
};
const orderShown = () => `${orderLabel?.textContent} ${document.querySelector('[data-running-total]')?.textContent}`;
// The ongkir line; returns the amount for the total, null while it is not known.
const syncOngkir = () => {
    const summary = document.querySelector('[data-ongkir-summary]');
    if (!summary) return null;
    const choice = deliveryChoice();
    const toDriver = choice === 'local_delivery' && orderForm.querySelector('[data-shipping-payment]:checked')?.value === 'cash_to_driver'
        && !orderForm.querySelector('[data-local-only]').hidden;
    const option = autoShipping && choice !== 'pickup' ? shippingChoice() : null;
    const charged = option?.dataset.charged ? Number(option.dataset.charged) : null;
    const price = option?.dataset.price ? Number(option.dataset.price) : null;
    const discount = option?.closest('[data-option]')?.querySelector('[data-option-discount]');
    summary.textContent = choice === 'pickup' ? 'Tidak ada' : toDriver ? 'Dibayar langsung ke driver'
        : charged !== null ? (charged === 0 ? 'Gratis' : rupiah(charged)) : autoShipping && !option ? 'Pilih pengiriman dulu' : 'Menunggu konfirmasi staf';
    const struck = document.querySelector('[data-ongkir-price]');
    const note = document.querySelector('[data-ongkir-discount]');
    struck.hidden = !(charged !== null && price > charged);
    struck.textContent = struck.hidden ? '' : rupiah(price);
    note.hidden = !(charged !== null && discount && !discount.hidden);
    note.textContent = note.hidden ? '' : discount.textContent;

    return choice === 'pickup' ? 0 : charged;
};
// MEMBER-03: a member's points and vouchers (checkout-member.js): what they take off the goods, and how far the card is. While
// points are on offer the card has its place from the start, so nothing moves when that script begins; it goes when the script
// did not come.
const memberCard = orderForm?.querySelector('[data-member-card]');
if (memberCard) {
    memberCard.hidden = !('offered' in memberCard.dataset);
    window.addEventListener('load', () => {
        if ('running' in memberCard.dataset) return;
        memberCard.hidden = true;
        syncOrder();
    });
}
// The one place that decides the button's words and whether it can be pressed. ORD-32: step 1's only moves on.
const syncButton = ({ staffFirst, nothingToPay, asking }) => {
    if (!orderSubmit) return;
    const { labelPay, labelCheck, labelStep } = orderSubmit.dataset;
    const stepOne = orderForm.dataset.checkoutStep === '1';
    // Not certain yet: no answer about the points, or the picked courier is priced again.
    const counting = !stepOne && (asking || Boolean(orderForm.querySelector('[data-shipping-group][aria-busy="true"] [data-shipping-choice]:checked')));
    // WhatsApp is open and no number is proven yet, so this order goes without points.
    const withoutPoints = memberCard?.dataset.state === 'waiting';
    const words = orderSending ? @json($savesOrder ? ($twoSteps ? 'Memproses…' : 'Menyimpan pesanan…') : 'Membuka WhatsApp…')
        : !labelPay ? initialOrderLabel
        : stepOne ? labelStep
        : counting ? 'Menghitung…'
        : staffFirst ? (withoutPoints ? 'Pesan tanpa poin' : labelCheck)
        : nothingToPay ? 'Pesan sekarang'
        : withoutPoints ? 'Bayar tanpa poin' : labelPay;
    orderLabel.textContent = words;
    if (orderLabelShort) orderLabelShort.textContent = shortOrderLabels[words] ?? words;
    // On a phone too narrow for these words the total keeps its room.
    const toggle = bar?.querySelector('[data-bar-toggle]');
    if (words.endsWith('tanpa poin') && toggle?.scrollWidth > toggle?.clientWidth) orderLabelShort.textContent = 'Tanpa poin';
    orderSubmit.disabled = {{ $canSubmit ? 'false' : 'true' }} || orderSending || counting;
};
// ORD-04: show the paperbag charge and running total for the chosen option (display only; the server computes).
const paperbagSummary = document.querySelector('[data-paperbag-summary]');
const syncTotal = (ongkir) => {
    if (!paperbagSummary) return null;
    const choice = orderForm.querySelector('[data-packaging]:checked')?.value;
    // PAPERBAG-01: a member's benefit makes it free (checkout-paperbag.js).
    const free = choice === 'paperbag' && Boolean(paperbagSummary.dataset.benefit);
    const fee = choice === 'paperbag' && !free ? Number(paperbagSummary.dataset.fee) : 0;
    paperbagSummary.querySelector('[data-paperbag-amount]').textContent = choice ? (free ? 'Gratis' : rupiah(fee)) : 'Belum dipilih';
    // MEMBER-03: off the goods only, never off the ongkir or the paperbag.
    const discount = Number(memberCard?.dataset.discount ?? 0);
    document.querySelectorAll('[data-member-discount], [data-bar-member]').forEach((amount) => {
        amount.textContent = discount ? `-${rupiah(discount)}` : '';
        amount.parentElement.hidden = !discount;
    });
    const total = Number(paperbagSummary.dataset.subtotal) - discount + fee + (ongkir ?? 0);
    document.querySelector('[data-running-total]').textContent = rupiah(total);
    syncBar();

    return ongkir === null ? null : total;
};
// ORD-30: the phone's bottom bar repeats the summary's total and, when opened, its paperbag and ongkir lines.
const bar = document.querySelector('[data-checkout-bar]');
const syncBar = () => {
    if (!bar?.querySelector('[data-bar-total]')) return;
    bar.querySelector('[data-bar-total]').textContent = document.querySelector('[data-running-total]').textContent;
    bar.querySelector('[data-bar-paperbag]').textContent = document.querySelector('[data-paperbag-amount]').textContent;
    const struck = document.querySelector('[data-ongkir-price]');
    const note = document.querySelector('[data-ongkir-discount]');
    bar.querySelector('[data-bar-ongkir]').textContent = [struck && !struck.hidden ? `${struck.textContent} →` : '', document.querySelector('[data-ongkir-summary]').textContent, note && !note.hidden ? `(${note.textContent})` : ''].filter(Boolean).join(' ');
};
bar?.querySelector('[data-bar-toggle]')?.addEventListener('click', (event) => {
    const toggle = event.currentTarget;
    const open = toggle.getAttribute('aria-expanded') !== 'true';
    toggle.setAttribute('aria-expanded', String(open));
    bar.querySelector('[data-bar-breakdown]').hidden = !open;
    bar.querySelector('[data-bar-chevron]').classList.toggle('rotate-180', !open);
});
orderForm?.querySelectorAll('[data-shipping-payment]').forEach((input) => input.addEventListener('change', syncOrder));
orderForm?.querySelectorAll('[data-delivery]').forEach((input) => input.addEventListener('change', syncDelivery));
orderForm?.querySelectorAll('[data-packaging]').forEach((input) => input.addEventListener('change', syncOrder));
// Courier options are added by the shipping script; it announces each change on the form.
orderForm?.addEventListener('change', (event) => { if (event.target.matches?.('[data-shipping-choice]')) syncDelivery(); });
orderForm?.addEventListener('shipping-options', syncDelivery);
['paperbag-price', 'member-points', 'checkout-step'].forEach((name) => orderForm?.addEventListener(name, syncOrder));
// ORD-32 review: Forward to step 2 asks whether step 1 is still complete (a courier for a delivery).
orderForm?.addEventListener('checkout-step-check', (event) => { if (autoShipping && wantsDelivery() && !shippingChoice()) event.preventDefault(); });
syncDelivery();
orderForm?.addEventListener('submit', (event) => {
    // ORD-13: a delivery needs a priced courier (or "dikonfirmasi admin") before anything is sent. ORD-32 review:
    // step 1 opens first (a requote on step 2 can untick the courier), then the shipping script points at it.
    if (autoShipping && wantsDelivery() && !shippingChoice()) {
        event.preventDefault();
        orderForm.dispatchEvent(new CustomEvent('checkout-step-back'));
        orderForm.dispatchEvent(new CustomEvent('shipping-missing'));
        return;
    }
    // ORD-32: step 1 sends nothing; step 2 needs a way to pay before the order is made (checkout-steps.js). Only
    // once that script is running: without it the form posts and the server reopens on step 2.
    const steps = orderForm.dataset.stepsReady === 'true';
    if (steps && orderForm.dataset.checkoutStep === '1') {
        event.preventDefault();
        orderForm.dispatchEvent(new CustomEvent('checkout-step-next'));
        return;
    }
    if (steps && orderForm.dataset.checkoutStep === '2' && !orderForm.querySelector('[data-payment-choice]:checked, [data-payment-methods]:disabled')) {
        event.preventDefault();
        orderForm.dispatchEvent(new CustomEvent('payment-missing'));
        return;
    }
    // PWA-01: offline, nothing is sent or queued; the customer presses the button again once online.
    if (navigator.onLine === false) {
        event.preventDefault();
        orderFeedback.textContent = 'Tidak ada koneksi internet. Pesanan belum dikirim; sambungkan internet lalu tekan tombol lagi.';
        return;
    }
    // A repeated tap resends the same checkout key; the server answers with the same order.
    orderSending = true;
    syncOrder();
    orderFeedback.textContent = 'Menyiapkan rincian pesanan…';
    orderRetryTimer = window.setTimeout(() => {
        orderSending = false;
        syncOrder();
        orderFeedback.textContent = @json($savesOrder ? 'Belum ada balasan. Periksa koneksi, lalu coba lagi; pesanan tidak akan tercatat dua kali.' : 'WhatsApp belum terbuka? Periksa koneksi, lalu coba lagi.');
    }, 15000);
});
window.addEventListener('pageshow', () => {
    window.clearTimeout(orderRetryTimer);
    orderSending = false;
    syncBuyer();
    if (orderSubmit) {
        orderFeedback.textContent = '';
        syncDelivery();
    }
});
</script>
@endpush
