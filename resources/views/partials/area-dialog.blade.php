{{-- ORD-17/18/30 (shared with the staff forms since ORD-33, resources/js/checkout-shipping/area-search.js): destination search (kelurahan, kecamatan, kota, kode pos), full screen on phones (Owner preferred it over a card), a centred panel on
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
