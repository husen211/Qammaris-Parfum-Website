@use('App\Support\DeliveryPin')
@use('App\Support\MapsLink')
{{--
    The delivery pin of an admin form: one field for what the customer sent (Sharelok, Google Maps link, coordinates)
    and the same map as the customer's (ORD-23/ORD-24). The point is kept as a Google Maps link with coordinates,
    which Biteship booking reads, and is saved with the surrounding form.

    Card #209 (Owner 2026-12-06): with Pengiriman Dalam Kota the pin is required, and what was read is shown at once
    ("Titik terbaca: ±6,2 km dari toko · sekitar Palu Selatan") so staff compare it with the written address before
    saving. States (data-pin-state): empty, needed, loading, error, ok.

    $urlInputId, $pinValue (the field's value), $strict (this form needs the pin for Dalam Kota), $localNow (Dalam
    Kota is chosen now), $fulfillmentControl (selector of the form's "cara menerima" control), $withMap,
    $customerCourier (Owner 2026-12-06: the customer books the courier, so the pin is optional and the field says why).
--}}
@php
    $value = trim((string) ($pinValue ?? ''));
    $point = MapsLink::fromText($value);
    $strict = (bool) ($strict ?? false);
    $needed = $strict && (bool) ($localNow ?? false);
    $customerCourier = (bool) ($customerCourier ?? false);
    $optionalByCustomer = $customerCourier && ! $needed && (bool) ($localNow ?? false);
    $withMap = (bool) ($withMap ?? true);
    $serverError = $errors->first('location_url');
    $texts = [
        'needed' => 'Belum ada titik antar. Tempel Sharelok dari customer di kolom ini, atau pasang titik di peta.',
        'empty' => 'Tempel Sharelok, link Google Maps, atau koordinat dari customer; atau pasang titik di peta.',
        'loading' => 'Membaca link Sharelok…',
        'wait' => 'Link Sharelok masih dibaca. Tunggu sampai titiknya terbaca, lalu simpan lagi.',
        'unreadable' => DeliveryPin::UNREADABLE,
        'notPoint' => 'Belum terbaca sebagai titik. Tempel Sharelok, link Google Maps, atau koordinat seperti -0.8951, 119.8561.',
        'outside' => 'Koordinat harus di Palu dan sekitarnya.',
        'store' => DeliveryPin::AT_STORE_STAFF,
        'failed' => 'Link belum bisa dibaca sekarang. Coba tempel lagi sebentar lagi, atau pasang titik di peta.',
        'ok' => 'Titik terbaca: ',
        'required' => '(wajib untuk Pengiriman Dalam Kota)',
        'optional' => '(opsional)',
        'optionalCustomer' => '(opsional, kurir dipesan customer)',
        'emptyCustomer' => 'Customer memesan kurir sendiri, jadi titik antar tidak wajib. Bila ada, tempel Sharelok atau koordinat dari customer, atau pasang titik di peta.',
    ];
    [$state, $statusText] = match (true) {
        $serverError !== '' => ['error', $serverError],
        $point !== null && DeliveryPin::atStore($point) => ['error', $texts['store']],
        $point !== null => ['ok', $texts['ok'].DeliveryPin::summary($point)],
        $value !== '' => ['error', MapsLink::isGoogleUrl($value) ? $texts['unreadable'] : $texts['notPoint']],
        $needed => ['needed', $texts['needed']],
        default => ['empty', $texts[$optionalByCustomer ? 'emptyCustomer' : 'empty']],
    };
    $showsPoint = $point !== null && $state === 'ok';
    $config = ['origin' => [config('orders.shipping_quotes.origin.latitude'), config('orders.shipping_quotes.origin.longitude')],
        'kecamatan' => config('orders.shipping_quotes.kecamatan'), 'serviceArea' => config('orders.shipping_quotes.service_area'),
        'pinReadUrl' => route('admin.orders.pin.read'), 'googleKey' => config('services.google_maps.browser_key') ?: null,
        'point' => $point ? [$point['latitude'], $point['longitude']] : null] + DeliveryPin::mapGuard(staff: true);
@endphp
<div class="group rounded-lg border border-gray-200 bg-gray-50 p-3 data-[pin-state=error]:border-red-300 data-[pin-state=error]:bg-red-50 data-[pin-state=needed]:border-amber-400 data-[pin-state=needed]:bg-amber-50"
    data-pin-field data-pin-state="{{ $state }}" data-pin-url="{{ $urlInputId }}" data-pin-strict="{{ $strict ? 1 : 0 }}" data-pin-customer-courier="{{ $customerCourier ? 1 : 0 }}" data-pin-fulfillment="{{ $fulfillmentControl ?? '' }}"
    data-pin-read-url="{{ route('admin.orders.pin.read') }}" data-pin-texts='@json($texts)' data-config='@json($config)'>
    <label for="{{ $urlInputId }}" class="block text-sm font-semibold text-gray-900">Titik antar <span class="font-normal text-gray-600" data-pin-mark>{{ $needed ? $texts['required'] : $texts[$optionalByCustomer ? 'optionalCustomer' : 'optional'] }}</span></label>
    <input id="{{ $urlInputId }}" name="location_url" type="text" inputmode="url" autocomplete="off" value="{{ $value }}" maxlength="500" placeholder="Tempel Sharelok, atau -0.8951, 119.8561"
        aria-describedby="{{ $urlInputId }}-status" @if ($needed) aria-required="true" @endif @if ($state === 'error') aria-invalid="true" @endif
        class="mt-1 min-h-12 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-base focus:border-black focus:outline-none focus:ring-2 focus:ring-black/10 aria-[invalid=true]:border-red-500">
    <div class="mt-2 flex items-start gap-2">
        {{-- Busy: only "Membaca link Sharelok…" with a spinner (none under reduced motion), never the previous point. --}}
        <svg aria-hidden="true" class="mt-0.5 hidden h-4 w-4 shrink-0 animate-spin text-gray-700 motion-safe:group-data-[pin-state=loading]:block" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".2" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
        <p id="{{ $urlInputId }}-status" data-pin-status role="status" aria-live="polite" class="text-sm leading-5 text-gray-700 group-data-[pin-state=error]:font-medium group-data-[pin-state=error]:text-red-800 group-data-[pin-state=loading]:font-medium group-data-[pin-state=needed]:font-medium group-data-[pin-state=needed]:text-amber-900 group-data-[pin-state=ok]:font-semibold group-data-[pin-state=ok]:text-gray-900">{{ $statusText }}</p>
    </div>
    <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1">
        @if ($withMap)
            <button type="button" data-open-map class="mt-1 inline-flex min-h-11 items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-900 hover:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-black">
                <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                <span data-pin-empty @if ($showsPoint) hidden @endif>Pasang titik di peta</span>
                <span data-pin-chosen @unless ($showsPoint) hidden @endunless>Ubah titik di peta</span>
            </button>
        @endif
        <a href="{{ $showsPoint ? MapsLink::url($point) : '#' }}" target="_blank" rel="noopener noreferrer" data-pin-maps data-pin-chosen @unless ($showsPoint) hidden @endunless class="mt-1 inline-flex min-h-11 items-center text-sm font-semibold text-gray-900 underline underline-offset-2">Cek di Google Maps</a>
    </div>
</div>
@once
    @push('scripts')
        @include('cart._map_dialog')
    @endpush
    @vite('resources/js/order-pin.js')
@endonce
