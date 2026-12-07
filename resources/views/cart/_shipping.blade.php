{{--
    ORD-13/ORD-26: the address (destination area, for instant couriers a map pin, full address), then the priced options
    grouped Instan (GoSend, GrabExpress), Reguler (J&T) and Ambil sendiri. The hidden `delivery` follows the chosen
    option. The radio value is a quote id the server priced and kept for this cart; "manual" means staff confirm ongkir;
    "pickup" is Ambil di toko.
--}}
@php
    $selectedKind = $shippingSelected['kind'] ?? null;
    $manualSelected = old('shipping_option') === 'manual';
    $panelClass = 'space-y-3 border border-gray-200 bg-white p-4';
    $optionCard = 'flex min-h-16 cursor-pointer items-center gap-3 border border-gray-300 bg-white p-4 [touch-action:manipulation] [-webkit-tap-highlight-color:transparent] active:bg-gray-50 has-[:checked]:border-brand-black has-[:checked]:bg-[#FAF8F3] has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-brand-black';
    $config = [
        // ORD-26: an order link prices its own lines.
        'quoteUrl' => $quoteUrl ?? route('cart.checkout.shipping'),
        'areaUrl' => route('cart.checkout.areas'),
        'origin' => [config('orders.shipping_quotes.origin.latitude'), config('orders.shipping_quotes.origin.longitude')],
        'kecamatan' => config('orders.shipping_quotes.kecamatan'),
        'serviceArea' => config('orders.shipping_quotes.service_area'),
        'logos' => \App\Support\PartnerLogos::urls(),
        'pinUrl' => route('cart.checkout.pin'),
        'googleKey' => config('services.google_maps.browser_key') ?: null,
    ] + \App\Support\DeliveryPin::mapGuard();
@endphp
@vite('resources/js/checkout-shipping.js')
@php
    // ORD-26 (Owner 2026-11-16): customers do not know the store is in Palu, so they are not asked "dikirim atau
    // ambil" or "dalam atau luar kota" first. The address comes first (kecamatan or city, the map pin around Palu, the
    // full address), then every way to receive with its price, Ambil di toko included.
    $pickup = $delivery === 'pickup';
    $areaLabel = old('delivery_area_label', $selectedKind === 'jnt' ? ($shippingSelected['area_label'] ?? '') : '');
    $sectionTitle = 'font-mayluxa text-xl text-brand-black';
    // On the checkout these are the page's own sections (h2); on the order link they sit under its own h2.
    $heading = ($contactFields ?? false) ? 'h2' : 'h3';
    // ORD-30 (Owner 2026-12-07): a destination in config pin_required_areas needs the pin, for every courier, decided
    // from the area this site resolved (DeliveryPin::requiredForDestination), never from the posted kode alone.
    $areaKode = old('delivery_area_kode');
    $pinRequired = $areaLabel && \App\Support\DeliveryPin::requiredForDestination($areaKode, old('delivery_area_id'), old('delivery'));
    // ORD-30 review: "pin required" and "instant couriers offered" are separate checks; either shows the Pin alamat card.
    $nearStore = $selectedKind === 'instant' || $pinRequired || ((bool) preg_match('/\b(palu|sigi|donggala)\b/i', (string) $areaLabel) && (bool) preg_match('/sulawesi tengah/i', (string) $areaLabel));
    $pinLatitude = $pinPoint[0] ?? null;
    $pinLongitude = $pinPoint[1] ?? null;
    $pinOutside = $pinPoint && ! \App\Support\MapsLink::inArea(['latitude' => (float) $pinLatitude, 'longitude' => (float) $pinLongitude]);
    $store = config('store.profile');
@endphp
<div data-shipping-quotes data-config='@json($config)' class="space-y-6">
    <input type="hidden" name="delivery" value="{{ $delivery }}" data-delivery-value>
    @error('delivery') <p id="delivery-error" class="text-sm text-red-700">{{ $message }}</p> @enderror
    {{-- ORD-30 (Owner 2026-12-07, after kliketc.com): one "Alamat pengiriman" block. On the checkout it starts with name
         and phone; then the kelurahan search, the written address and the optional map pin. Ambil di toko never hides
         it: the address only becomes optional. --}}
    <section class="{{ $panelClass }}" aria-labelledby="address-title" data-address-section>
        <{{ $heading }} id="address-title" class="{{ $sectionTitle }}">Alamat pengiriman</{{ $heading }}>
        <p data-pickup-note @unless ($pickup) hidden @endunless class="bg-[#FAF8F3] px-3 py-2 text-sm leading-6 text-brand-black">Ambil di toko dipilih, jadi alamat boleh dikosongkan.</p>
        @if ($contactFields ?? false)
            @include('cart._recipient_fields')
        @endif
        <div>
            {{-- ORD-17: our own search screen (full screen on phones), so typing and the keyboard's Search key behave the same everywhere. --}}
            <p id="delivery-area-title" class="block text-sm font-medium text-brand-black">Daerah pengiriman <span aria-hidden="true" data-delivery-mark @if ($pickup) hidden @endif>*</span></p>
            <div class="relative mt-2">
                <button type="button" id="delivery-area" data-area-open aria-haspopup="dialog" aria-labelledby="delivery-area-title delivery-area" @error('delivery_area_id') aria-invalid="true" @enderror class="flex min-h-12 w-full items-center gap-3 border border-gray-300 bg-white py-2.5 pl-3 pr-12 text-left text-base text-brand-black [touch-action:manipulation] active:bg-gray-50 focus-visible:border-brand-black focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-brand-black aria-[invalid=true]:border-red-700">
                    <svg aria-hidden="true" class="h-5 w-5 shrink-0 text-gray-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <span data-area-text class="min-w-0 {{ $areaLabel ? '' : 'text-gray-500' }}">{{ $areaLabel ?: 'Ketik untuk cari daerah pengiriman' }}</span>
                </button>
                <button type="button" data-area-clear @unless ($areaLabel) hidden @endunless aria-label="Hapus daerah pengiriman" class="absolute right-0 top-0 flex h-12 w-12 items-center justify-center text-gray-500 [touch-action:manipulation] active:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-black">
                    <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
                </button>
            </div>
            <input type="hidden" name="delivery_area_id" value="{{ old('delivery_area_id') }}" data-area-id>
            <input type="hidden" name="delivery_area_label" value="{{ $areaLabel }}" data-area-label>
            <input type="hidden" name="delivery_area_kode" value="{{ old('delivery_area_kode') }}" data-area-kode>
        </div>
        <div>
            <label for="customer_address" class="block text-sm font-medium text-brand-black">Detail alamat <span aria-hidden="true" data-delivery-mark @if ($pickup) hidden @endif>*</span></label>
            <div class="relative mt-2">
                <x-icon name="house" class="pointer-events-none absolute left-3 top-3.5 h-5 w-5 text-gray-500" />
                <textarea id="customer_address" name="customer_address" rows="3" @unless ($pickup) required minlength="10" @endunless maxlength="500" autocomplete="street-address" placeholder="Nama jalan, no. rumah, patokan" @error('customer_address') aria-describedby="customer_address-error" @enderror aria-invalid="{{ $errors->has('customer_address') ? 'true' : 'false' }}" class="w-full resize-y border border-gray-300 bg-white py-3 pl-11 pr-3 text-base leading-6 placeholder:text-gray-400 focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black aria-[invalid=true]:border-red-700">{{ old('customer_address', $savedAddress ?? null) }}</textarea>
            </div>
            @error('customer_address') <p id="customer_address-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
            @error('address') <p class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
        </div>
        {{-- ORD-26/ORD-30: the optional map pin, for instant couriers around the store only. Before a destination is
             chosen the card shows with its button unavailable; a destination far from the store hides it. --}}
        <div data-instant-pin data-pin-required="{{ $pinRequired ? 'true' : 'false' }}" class="space-y-3 border border-gray-200 p-4 data-[invalid=true]:border-red-700" @if ($areaLabel && ! $nearStore) hidden @endif @error('pin_latitude') data-invalid="true" @enderror>
            <input type="hidden" name="pin_latitude" value="{{ $pinLatitude }}" data-pin-latitude>
            <input type="hidden" name="pin_longitude" value="{{ $pinLongitude }}" data-pin-longitude>
            <div class="flex items-start gap-3">
                <svg aria-hidden="true" class="mt-0.5 h-6 w-6 shrink-0 text-[#8A6A2E]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium text-brand-black">Pin alamat <span aria-hidden="true" data-pin-required-mark @unless ($pinRequired) hidden @endunless>*</span><span class="font-normal text-gray-500" data-pin-optional-mark @if ($pinRequired) hidden @endif>(opsional)</span></p>
                    <p class="mt-0.5 text-sm leading-5 text-gray-600">Tandai titik alamat untuk menggunakan kurir instan</p>
                </div>
            </div>
            <button type="button" data-open-location @if ($selectedKind === 'instant' || $pinPoint) hidden @endif @unless ($areaLabel) disabled @endunless aria-describedby="pin-locked" class="flex min-h-12 w-full items-center justify-center gap-2 border border-brand-black bg-white px-4 text-base font-medium text-brand-black [touch-action:manipulation] active:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black disabled:cursor-not-allowed disabled:border-gray-300 disabled:text-gray-500 disabled:active:bg-white">
                Tandai lokasi
            </button>
            <p id="pin-error" data-pin-error role="alert" class="text-sm text-red-700" @unless ($errors->has('pin_latitude') || $errors->has('pin_longitude')) hidden @endunless>{{ $errors->first('pin_latitude') ?: $errors->first('pin_longitude') ?: \App\Support\DeliveryPin::REQUIRED_IN_AREA }}</p>
            <p id="pin-locked" data-pin-locked @if ($areaLabel) hidden @endif class="text-xs leading-5 text-gray-500">Pilih daerah pengiriman di atas dulu.</p>
            <div data-pin-summary @if ($selectedKind !== 'instant' && ! $pinPoint) hidden @endif class="flex flex-wrap items-center justify-between gap-2 bg-[#FAF8F3] px-3 py-2 text-sm text-brand-black">
                <span class="flex items-center gap-2"><span data-pin-text>{{ isset($shippingSelected['distance_km']) ? 'Titik antar dipilih · ±'.number_format($shippingSelected['distance_km'], 1, ',', '.').' km dari toko' : 'Titik antar dipilih' }}</span></span>
                <button type="button" data-change-pin class="min-h-11 px-2 font-medium underline underline-offset-4">Ubah titik</button>
            </div>
            {{-- ORD-30: a pin outside the instant service area is kept for staff; only J&T can deliver there. --}}
            <p data-pin-outside class="text-sm text-gray-600" @unless ($pinOutside) hidden @endunless>Di luar jangkauan kurir instan. Pakai J&amp;T.</p>
            <div data-pin-preview @if (! $pinPoint) hidden @endif @if ($pinPoint) data-point="{{ json_encode($pinPoint) }}" @endif class="relative h-40 w-full overflow-hidden border border-gray-200 bg-[#eef0ea]" role="img" aria-label="Peta kecil titik antar">
                <div data-pin-preview-map class="qm-map absolute inset-0"></div>
                <div class="pointer-events-none absolute left-1/2 top-1/2 z-[500] -translate-x-1/2 -translate-y-full">
                    <svg aria-hidden="true" width="28" height="36" viewBox="0 0 34 44"><path d="M17 43C17 43 33 27.5 33 16.5A16 16 0 0 0 1 16.5C1 27.5 17 43 17 43Z" fill="#C5A059" stroke="#1a1a1a" stroke-width="2"/><circle cx="17" cy="16.5" r="6" fill="#fff" stroke="#1a1a1a" stroke-width="2"/></svg>
                </div>
            </div>
            {{-- ORD-17: OpenStreetMap and the nearest kecamatan centre both put the pin in another kecamatan. --}}
            <div data-pin-mismatch hidden role="status" class="space-y-2 border border-amber-200 bg-amber-50 px-3 py-2 text-sm leading-6 text-amber-900">
                <p data-pin-mismatch-text></p>
                <button type="button" data-pin-mismatch-fix class="min-h-11 font-semibold underline underline-offset-4"></button>
            </div>
        </div>
    </section>

    {{-- Then every way to receive with its price: Instan, Reguler, Ambil sendiri. --}}
    <section class="{{ $panelClass }}" aria-labelledby="shipping-title" data-shipping-choices>
        <{{ $heading }} id="shipping-title" class="{{ $sectionTitle }}">Pilih pengiriman</{{ $heading }}>
        <p data-shipping-hint class="text-sm leading-6 text-gray-600" @if ($selectedKind || $pickup) hidden @endif>Pilih daerah dulu, ongkir muncul di sini.</p>
        {{-- ORD-15: the couriers the store sends with, before any price is shown. --}}
        <p class="flex flex-wrap items-center gap-3"><x-partner-logo name="gosend" class="h-4" /><x-partner-logo name="grab" class="h-4" /><x-partner-logo name="jnt" class="h-4" /></p>
        <div data-shipping-group="instant" @if ($selectedKind !== 'instant') hidden @endif class="space-y-2">
            <p class="text-sm font-semibold text-brand-black">Instan <span class="font-normal text-gray-600">· GoSend, GrabExpress</span></p>
            <div data-shipping-options role="radiogroup" aria-label="Kurir instan" class="space-y-2">
                @if ($selectedKind === 'instant')@include('cart._shipping_option', ['option' => $shippingSelected, 'checked' => true])@endif
            </div>
            <p data-shipping-status role="status" aria-live="polite" class="text-sm leading-6 text-gray-600"></p>
        </div>
        <div data-shipping-group="jnt" @if ($selectedKind !== 'jnt') hidden @endif class="space-y-2">
            <p class="text-sm font-semibold text-brand-black">Reguler <span class="font-normal text-gray-600">· tiba 2–3 hari</span></p>
            <div data-shipping-options role="radiogroup" aria-label="Kurir reguler" class="space-y-2">
                @if ($selectedKind === 'jnt')@include('cart._shipping_option', ['option' => $shippingSelected, 'checked' => true])@endif
            </div>
            <p data-shipping-status role="status" aria-live="polite" class="text-sm leading-6 text-gray-600"></p>
        </div>

        {{-- Fallback when no courier price is available: staff confirm ongkir in WhatsApp, as before ORD-13. --}}
        <label data-manual-option @if (! $manualSelected) hidden @endif class="{{ $optionCard }}">
            <input type="radio" name="shipping_option" value="manual" @checked($manualSelected) @disabled(! $manualSelected) class="h-5 w-5 shrink-0 accent-brand-black" data-shipping-choice data-kind="manual" data-charged="">
            <span class="flex-1"><span class="block text-base font-medium text-brand-black">Ongkir dikonfirmasi admin</span><span class="block text-sm leading-5 text-gray-600">Admin menghitung ongkir dan mengabarinya di WhatsApp.</span></span>
        </label>
        {{-- ORD-26: picking up is one of the choices, with the store's address for customers who do not know it. --}}
        <div class="space-y-2 border-t border-gray-100 pt-3">
            <p class="text-sm font-semibold text-brand-black">Ambil sendiri <span class="font-normal text-gray-600">· tanpa ongkir</span></p>
            <label class="{{ $optionCard }}">
                <input type="radio" name="shipping_option" value="pickup" @checked($pickup) class="h-5 w-5 shrink-0 accent-brand-black" data-shipping-choice data-kind="pickup" data-charged="0">
                <span class="min-w-0 flex-1">
                    <span class="block text-base font-medium text-brand-black">Ambil di toko</span>
                    <span class="block text-sm leading-5 text-gray-600">{{ $store['street'] }}, {{ $store['locality'] }}. Datang setelah pesanan dikonfirmasi.</span>
                </span>
                <svg aria-hidden="true" class="h-7 w-7 shrink-0 text-brand-black" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 9 5 4h14l1.5 5"/><path d="M3.5 9a2.83 2.83 0 0 0 5.67 0 2.83 2.83 0 0 0 5.66 0 2.83 2.83 0 0 0 5.67 0"/><path d="M5 11.5V20h14v-8.5"/><path d="M10 20v-5h4v5"/></svg>
            </label>
        </div>
        @error('shipping_option') <p id="shipping_option-error" class="text-sm text-red-700">{{ $message }}</p> @enderror
    </section>

    <template data-option-template>@include('cart._shipping_option', ['option' => null, 'checked' => false])</template>
</div>

{{-- ORD-17/18/30: destination search (kelurahan, kecamatan, kota, kode pos), full screen on phones (Owner preferred it over a card), a centred panel on
     wider screens. On phones its height follows the space above the keyboard (visualViewport), so the results
     scroll inside it and the page behind never jumps. --}}
<dialog data-area-dialog aria-labelledby="area-dialog-title" class="m-0 h-[var(--area-h,100dvh)] max-h-none w-full max-w-none bg-white p-0 text-brand-black sm:m-auto sm:h-[36rem] sm:max-h-[calc(100dvh-2rem)] sm:max-w-lg sm:shadow-2xl">
    <div class="flex h-full flex-col">
        <div class="flex items-center gap-1 border-b border-gray-200 py-1 pl-1 pr-4">
            <button type="button" data-dialog-close aria-label="Kembali" class="flex h-11 w-11 shrink-0 items-center justify-center text-brand-black active:bg-gray-100">
                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>
            </button>
            <h2 id="area-dialog-title" class="font-mayluxa text-xl">Daerah pengiriman</h2>
        </div>
        <div class="px-4 pt-3">
            <div class="relative">
                <label for="area-search" class="sr-only">Cari kelurahan, kecamatan, kota, atau kode pos</label>
                <svg aria-hidden="true" class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input id="area-search" type="search" role="combobox" aria-autocomplete="list" aria-expanded="true" aria-controls="area-results" autocomplete="off" autocapitalize="words" enterkeyhint="search"
                    placeholder="Contoh: Lere, Palu Barat, 94221" class="min-h-12 w-full border border-gray-300 bg-white pl-10 pr-3 text-base text-brand-black focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black">
            </div>
            <p data-area-state role="status" aria-live="polite" class="mt-2 min-h-5 text-sm leading-5 text-gray-600"></p>
        </div>
        <ul id="area-results" role="listbox" aria-label="Hasil pencarian" class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-2 [-webkit-overflow-scrolling:touch]"></ul>
        <p data-area-more hidden class="border-t border-gray-100 px-4 py-2 text-xs leading-5 text-gray-500">Belum ketemu? Ketik lebih lengkap, misalnya kelurahan lalu kota (contoh: "Lere Palu").</p>
    </div>
</dialog>

{{-- Location pop-up: our own explanation before the phone's permission prompt. Centered, never full width. --}}
<dialog data-location-dialog aria-labelledby="location-title" class="m-auto w-[calc(100%-3rem)] max-w-xs bg-white p-0 text-brand-black shadow-2xl">
    <div class="relative max-h-[calc(100dvh-2rem)] overflow-y-auto px-6 pb-6 pt-7 text-center">
        <button type="button" data-dialog-close aria-label="Tutup" class="absolute right-2 top-2 flex h-11 w-11 items-center justify-center text-gray-500 active:bg-gray-100">
            <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
        </button>
        <span class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-[#FAF8F3]">
            <svg aria-hidden="true" class="h-7 w-7 text-[#8A6A2E]" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a8 8 0 0 0-8 8c0 6 8 12 8 12s8-6 8-12a8 8 0 0 0-8-8Zm0 11a3 3 0 1 1 0-6 3 3 0 0 1 0 6Z"/></svg>
        </span>
        <h2 id="location-title" class="mt-4 font-mayluxa text-2xl leading-tight">Antar ke lokasimu sekarang?</h2>
        <p class="mt-2 text-sm leading-6 text-gray-700">Izinkan lokasi supaya ongkir GoSend dan GrabExpress langsung dihitung dari titikmu. Lokasi hanya dipakai untuk pesanan ini.</p>
        <button type="button" data-allow-location class="mt-5 flex min-h-14 w-full items-center justify-center gap-2 bg-brand-black px-4 text-base font-semibold text-white [touch-action:manipulation] active:bg-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
            <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/><circle cx="12" cy="12" r="7"/></svg>
            Izinkan lokasi
        </button>
        <button type="button" data-pick-manually class="mt-3 flex min-h-12 w-full items-center justify-center border border-gray-300 bg-white px-4 text-base font-medium text-brand-black [touch-action:manipulation] active:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
            Pilih titik sendiri di peta
        </button>
        <p class="mt-4 text-xs leading-5 text-gray-500">Setelah ini HP menanyakan izin lokasi. Pilih <strong class="font-semibold text-gray-700">Izinkan</strong>.</p>
    </div>
</dialog>

@include('cart._map_dialog')
