@use('App\Support\DeliveryPin')
@use('App\Support\MapsLink')
{{--
    The delivery pin of an admin form (ORD-23/ORD-24): one field for what the customer sent (Sharelok, Google Maps
    link, coordinates) with "Cari", and the map right under it. Field and map are the same point: a paste moves the
    map, moving the map fills the field (Owner 2026-12-06: no second place to fill in, no dialog, no "Pakai titik
    ini"). The point is kept as a Google Maps link with coordinates, which Biteship booking reads, and is saved with
    the surrounding form. Script: resources/js/order-pin-card.js.

    Card #209 (Owner 2026-12-06): with Pengiriman Dalam Kota the pin is required, and what was read is shown at once
    ("Titik terbaca: ±6,2 km dari toko · sekitar Palu Selatan") so staff compare it with the written address before
    saving. States (data-pin-state): empty, needed, loading, error, ok.

    Card #213: the card remembers the point staff gave (the pin the page opened with, or the last paste that was
    read). When the map is moved off it, the status line adds "Digeser dari titik …; tekan Cari untuk kembali." and
    "Cari" or Enter put the field and the map back on that point.

    $urlInputId, $pinValue (the field's value), $strict (this form needs the pin for Dalam Kota), $localNow (Dalam
    Kota is chosen now), $fulfillmentControl (selector of the form's "cara menerima" control), $withMap (false: the
    pin was set at checkout and priced the ongkir, so there is no map to move it with; with a map, it shows while
    Dalam Kota is chosen),
    $customerCourier (Owner 2026-12-06: the customer books the courier, so the pin is optional and the field says why).

    ORD-30 (Owner 2026-12-07): with the Google map, words that are no link or coordinates are a place search: Google place
    suggestions open under the field a short pause after typing stops (Owner 2026-12-07; "Cari" or Enter at once), and picking one moves the map as a
    paste does. The field keeps the place's name (Owner 2026-12-07: a link there is confusing); the script saves its
    point through a hidden `location_url`. Pasting stays exactly as before.
--}}
@php
    $value = trim((string) ($pinValue ?? ''));
    $withMap = (bool) ($withMap ?? true);
    // ORD-30 (Owner 2026-12-07): the map belongs to both deliveries (Dalam Kota and luar kota); pickup has no card.
    $fulfillmentNow = $fulfillmentNow ?? (($localNow ?? false) ? 'local_delivery' : null);
    $mapNow = $withMap && in_array($fulfillmentNow, ['local_delivery', 'intercity'], true);
    $point = MapsLink::fromText($value);
    $strict = (bool) ($strict ?? false);
    $needed = $strict && (bool) ($localNow ?? false);
    $customerCourier = (bool) ($customerCourier ?? false);
    $optionalByCustomer = $customerCourier && ! $needed && (bool) ($localNow ?? false);
    $serverError = $errors->first('location_url');
    // ORD-30 (Owner 2026-12-07): with the Google map the field also takes an address ("Tempel link atau cari alamat").
    $searchable = $withMap && (bool) config('services.google_maps.browser_key');
    $texts = [
        'needed' => $searchable ? 'Belum ada titik antar. Tempel link atau ketik alamat, lalu pilih dari daftar.'
            : ($withMap ? 'Belum ada titik antar. Tempel Sharelok dari customer, atau geser peta.' : 'Belum ada titik antar. Tempel Sharelok dari customer.'),
        'emptyPlain' => 'Tempel Sharelok, link Google Maps, atau koordinat dari customer.',
        'empty' => $searchable ? 'Tempel Sharelok, link Google Maps, atau koordinat; atau ketik alamat lalu pilih dari daftar.'
            : 'Tempel Sharelok, link Google Maps, atau koordinat; atau geser peta.',
        'loading' => 'Membaca link Sharelok…',
        'wait' => 'Link Sharelok masih dibaca. Tunggu sampai titiknya terbaca, lalu simpan lagi.',
        'unreadable' => DeliveryPin::UNREADABLE,
        'notPoint' => 'Belum terbaca sebagai titik. Tempel link atau koordinat seperti -0.8951, 119.8561.',
        'outside' => 'Koordinat harus di Palu dan sekitarnya.',
        'store' => DeliveryPin::AT_STORE_STAFF,
        'failed' => 'Link belum bisa dibaca sekarang. Coba lagi sebentar, atau tempel koordinatnya.',
        'searchHint' => 'Pilih alamat dari daftar.',
        'ok' => 'Titik terbaca: ',
        'movedGiven' => 'Digeser dari titik yang ditempel; tekan Cari untuk kembali.',
        'movedPicked' => 'Digeser dari alamat yang dipilih; tekan Cari untuk kembali.',
        // The point the page opened with is the saved pin, or what was sent before when the form came back refused.
        'movedOpened' => session()->hasOldInput('location_url') ? 'Digeser dari titik sebelumnya; tekan Cari untuk kembali.' : 'Digeser dari titik tersimpan; tekan Cari untuk kembali.',
        'required' => '(wajib)',
        'optional' => '(opsional)',
        'optionalCustomer' => '(opsional)',
        'emptyCustomer' => 'Kurir dipesan customer, jadi titik antar tidak wajib.',
    ];
    [$state, $statusText] = match (true) {
        $serverError !== '' => ['error', $serverError],
        $point !== null && DeliveryPin::atStore($point) => ['error', $texts['store']],
        $point !== null => ['ok', $texts['ok'].DeliveryPin::summary($point)],
        $value !== '' => ['error', MapsLink::isGoogleUrl($value) ? $texts['unreadable'] : $texts['notPoint']],
        $needed => ['needed', $texts['needed']],
        default => ['empty', $texts[$optionalByCustomer ? 'emptyCustomer' : ($mapNow ? 'empty' : 'emptyPlain')]],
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
    <div class="mt-1 flex">
        <div class="relative min-w-0 flex-1">
        <x-icon name="map-pin" class="pointer-events-none absolute left-3.5 top-1/2 z-20 h-5 w-5 -translate-y-1/2 text-gray-500" />
        <input id="{{ $urlInputId }}" name="location_url" type="text" inputmode="{{ $withMap && $config['googleKey'] ? 'text' : 'url' }}" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" value="{{ $value }}" maxlength="500" placeholder="{{ $searchable ? 'Tempel link atau cari alamat' : 'Tempel link atau koordinat' }}"
            aria-describedby="{{ $urlInputId }}-status" @if ($withMap) enterkeyhint="go" @endif @if ($needed) aria-required="true" @endif @if ($state === 'error') aria-invalid="true" @endif
            class="min-h-12 w-full min-w-0 border border-gray-300 bg-white py-2.5 pl-11 pr-3 text-base focus:relative focus:z-10 focus:border-black focus:outline-none focus:ring-2 focus:ring-black/10 aria-[invalid=true]:border-red-500 {{ $withMap ? 'rounded-l-lg border-r-0' : 'rounded-lg' }}"
            @if ($withMap && $config['googleKey']) role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="{{ $urlInputId }}-places" @endif>
        </div>
        @if ($withMap)
            {{-- "Cari" reads the field as Enter does, or brings a moved map back to the point staff gave. aria-disabled, not disabled, while a link is read: it keeps the focus it was pressed with. --}}
            <button type="button" data-pin-search aria-describedby="{{ $urlInputId }}-status" class="min-h-12 shrink-0 rounded-r-lg border border-black bg-black px-3 text-base font-semibold text-white hover:bg-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-black aria-disabled:cursor-not-allowed aria-disabled:border-gray-300 aria-disabled:bg-gray-300 aria-disabled:text-gray-600 sm:px-4 [touch-action:manipulation]">Cari<span class="sr-only"> titik dari link, koordinat{{ $searchable ? ', atau alamat' : '' }}</span></button>
        @endif
    </div>
    @if ($withMap && $config['googleKey'])
        <div class="relative">
            <ul id="{{ $urlInputId }}-places" data-pin-places role="listbox" aria-label="Pilihan tempat dari Google" hidden class="absolute inset-x-0 top-0 z-[700] max-h-72 overflow-y-auto overscroll-contain rounded-b-lg border border-t-0 border-gray-300 bg-white shadow-lg"></ul>
        </div>
    @endif
    @if ($withMap)
        {{-- The pin stays in the middle and the map moves under it. `isolate` keeps the map's layers under the page's sticky bars. --}}
        <div data-pin-card-map @unless ($mapNow) hidden @endunless>
            <div class="relative isolate mt-2 h-72 max-h-[calc(100dvh-13rem)] min-h-56 overflow-hidden rounded-lg border border-gray-300 bg-[#eef0ea] lg:h-[22rem]">
                <div data-map class="qm-map absolute inset-0" role="application" aria-label="Peta titik antar. Geser peta sampai pin berada di titik antar; kolom Titik antar ikut berubah."></div>
                <div data-map-pin class="pointer-events-none absolute left-1/2 top-1/2 z-[500] flex -translate-x-1/2 -translate-y-full flex-col items-center">
                    <span class="mb-1 hidden whitespace-nowrap bg-black px-2.5 py-1 text-xs font-semibold text-white group-data-[pin-state=ok]:block">Antar ke sini</span>
                    <span class="mb-1 whitespace-nowrap border border-gray-400 bg-white px-2.5 py-1 text-xs font-semibold text-gray-900 group-data-[pin-state=ok]:hidden">Belum ada titik</span>
                    <svg aria-hidden="true" width="34" height="44" viewBox="0 0 34 44" class="text-gray-300 group-data-[pin-state=ok]:text-[#C5A059]"><path d="M17 43C17 43 33 27.5 33 16.5A16 16 0 0 0 1 16.5C1 27.5 17 43 17 43Z" fill="currentColor" stroke="#1a1a1a" stroke-width="2"/><circle cx="17" cy="16.5" r="6" fill="#fff" stroke="#1a1a1a" stroke-width="2"/></svg>
                </div>
                <div class="pointer-events-none absolute left-1/2 top-1/2 z-[499] h-2 w-4 -translate-x-1/2 -translate-y-1/2 rounded-[50%] bg-black/25"></div>
                <p data-map-loading class="absolute inset-0 z-[400] flex items-center justify-center text-sm text-gray-600">Memuat peta…</p>
                {{-- While a pasted Sharelok is being read the map is covered, so the pin still on screen is not taken for the answer. --}}
                <div data-map-reading hidden aria-hidden="true" class="absolute inset-0 z-[600] flex flex-col items-center justify-center gap-3 bg-white/85 px-6 text-center text-gray-900">
                    <svg class="h-9 w-9 animate-spin motion-reduce:hidden" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".2" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                    <p class="text-base font-semibold">Mencari titik dari link…</p>
                </div>
            </div>
            {{-- On a touch screen one finger scrolls the page, so the pin is not moved by accident. --}}
            <p data-map-touch-hint hidden class="mt-1 text-sm leading-5 text-gray-600">Geser peta dengan dua jari, atau pakai tombol + dan −.</p>
        </div>
    @endif
    <div class="mt-2 flex items-start gap-2">
        {{-- Busy: only "Membaca link Sharelok…" with a spinner (none under reduced motion), never the previous point. --}}
        <svg aria-hidden="true" class="mt-0.5 hidden h-4 w-4 shrink-0 animate-spin text-gray-700 motion-safe:group-data-[pin-state=loading]:block" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".2" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
        <p id="{{ $urlInputId }}-status" data-pin-status role="status" aria-live="polite" class="text-sm leading-5 text-gray-700 group-data-[pin-state=error]:font-medium group-data-[pin-state=error]:text-red-800 group-data-[pin-state=loading]:font-medium group-data-[pin-state=needed]:font-medium group-data-[pin-state=needed]:text-amber-900 group-data-[pin-state=ok]:font-semibold group-data-[pin-state=ok]:text-gray-900">{{ $statusText }}</p>
    </div>
    {{-- ORD-30: the point and the chosen way of receiving disagree; one tap switches, nothing changes by itself (ui/order-fulfillment-choice.js). --}}
    <div data-coverage-notice hidden aria-live="polite" class="mt-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-lg border border-amber-300 bg-amber-50 py-1 pl-3 pr-1 text-sm font-medium text-amber-900">
        <span data-coverage-text></span>
        <button type="button" data-coverage-switch class="min-h-11 rounded-lg border border-black bg-white px-4 text-sm font-semibold text-gray-900 hover:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-black">Ganti</button>
    </div>
    {{-- Owner 2026-12-07: with the Google map in the card there is no "Cek di Google Maps"; only a card without a map keeps it. --}}
    @unless ($withMap)
        <a href="{{ $showsPoint ? MapsLink::url($point) : '#' }}" target="_blank" rel="noopener noreferrer" data-pin-maps data-pin-chosen @unless ($showsPoint) hidden @endunless class="mt-1 inline-flex min-h-11 items-center gap-1.5 text-sm font-semibold text-gray-900 underline underline-offset-2"><x-icon name="google-maps" class="text-[1.15rem]" />Cek di Google Maps</a>
    @endunless
</div>
@once
    @vite('resources/js/order-pin-card.js')
@endonce
