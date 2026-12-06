{{-- Map: the pin stays in the middle and the customer moves the map under it, like ride-hailing apps. --}}
<dialog data-map-dialog aria-labelledby="map-title" class="m-auto h-[min(42rem,calc(100dvh-1.5rem))] w-[calc(100%-1.5rem)] max-w-2xl bg-white p-0 text-brand-black shadow-2xl">
    <div class="flex h-full flex-col">
        <div class="flex items-center justify-between gap-2 border-b border-gray-200 py-1 pl-4 pr-1">
            <h2 id="map-title" class="font-mayluxa text-xl">Titik antar</h2>
            <button type="button" data-dialog-close aria-label="Tutup peta" class="flex h-11 w-11 items-center justify-center text-gray-500 active:bg-gray-100">
                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
            </button>
        </div>
        {{-- ORD-30 (Owner 2026-12-07): customers search an address or place (Google Places), staff keep pasting in
             their own card. Shown only on the Google map; the OpenStreetMap fallback has locate and drag only.
             On focus the list opens with "Gunakan lokasi saya sekarang" first. --}}
        <div class="relative border-b border-gray-100 px-4 pb-3 pt-3" data-map-search hidden>
            <label for="map-search" class="sr-only">Cari alamat atau nama tempat</label>
            <svg aria-hidden="true" class="pointer-events-none absolute left-7 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input id="map-search" data-map-search-input type="search" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="map-search-list" aria-describedby="map-search-status" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="search" maxlength="120"
                placeholder="Cari alamat atau nama tempat" class="min-h-12 w-full border border-gray-300 bg-white pl-10 pr-3 text-base text-brand-black focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black">
            <ul id="map-search-list" data-map-search-list role="listbox" aria-label="Pilihan alamat" hidden class="absolute inset-x-4 top-full z-[700] max-h-[min(20rem,50dvh)] overflow-y-auto overscroll-contain border border-t-0 border-gray-300 bg-white shadow-lg"></ul>
            <p id="map-search-status" data-map-search-status role="status" aria-live="polite" class="sr-only"></p>
        </div>
        <div class="relative min-h-0 flex-1 bg-[#eef0ea]">
            <div data-map class="qm-map absolute inset-0" aria-label="Peta. Geser peta sampai pin berada di titik antar." role="application"></div>
            <div data-map-pin class="pointer-events-none absolute left-1/2 top-1/2 z-[500] flex -translate-x-1/2 -translate-y-full flex-col items-center">
                <span class="mb-1 whitespace-nowrap bg-brand-black px-2.5 py-1 text-xs font-semibold text-white">Antar ke sini</span>
                <svg aria-hidden="true" width="34" height="44" viewBox="0 0 34 44"><path d="M17 43C17 43 33 27.5 33 16.5A16 16 0 0 0 1 16.5C1 27.5 17 43 17 43Z" fill="#C5A059" stroke="#1a1a1a" stroke-width="2"/><circle cx="17" cy="16.5" r="6" fill="#fff" stroke="#1a1a1a" stroke-width="2"/></svg>
            </div>
            <div class="pointer-events-none absolute left-1/2 top-1/2 z-[499] h-2 w-4 -translate-x-1/2 -translate-y-1/2 rounded-[50%] bg-black/25"></div>
            <button type="button" data-locate-me class="absolute bottom-4 left-4 z-[500] flex min-h-11 items-center gap-2 rounded-full border border-gray-300 bg-white py-2 pl-3 pr-4 text-sm font-semibold text-brand-black shadow-md [touch-action:manipulation] active:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                <svg aria-hidden="true" class="h-5 w-5 shrink-0 text-[#8A6A2E]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/><circle cx="12" cy="12" r="7"/></svg>
                Temukan lokasi saya
            </button>
            <p data-map-loading class="absolute inset-0 z-[400] flex items-center justify-center text-sm text-gray-600">Memuat peta…</p>
        </div>
        <div class="border-t border-gray-200 px-4 pb-4 pt-3">
            <p class="text-sm font-medium leading-5 text-brand-black">Pastikan titik sama dengan alamat pengirimanmu.</p>
            <p data-map-distance class="mt-0.5 text-sm leading-5 text-gray-600 empty:hidden"></p>
            <p data-map-message role="status" aria-live="polite" class="mt-1 text-sm leading-5 text-gray-700">Geser peta sampai pin tepat di titik antar.</p>
            {{-- Card #209: while the map's centre is on the store the button is unavailable (aria-disabled keeps it focusable) and this line says why. --}}
            <p id="map-store-hint" data-map-store-hint role="status" aria-live="polite" class="mt-1 text-sm font-semibold leading-5 text-amber-900 empty:hidden"></p>
            <button type="button" data-use-pin aria-describedby="map-store-hint" class="mt-3 flex min-h-14 w-full items-center justify-center bg-brand-black px-4 text-base font-semibold text-white [touch-action:manipulation] active:bg-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black disabled:bg-gray-300 disabled:text-gray-600 aria-disabled:cursor-not-allowed aria-disabled:bg-gray-300 aria-disabled:text-gray-600 aria-disabled:active:bg-gray-300">Pakai titik ini</button>
        </div>
    </div>
</dialog>
