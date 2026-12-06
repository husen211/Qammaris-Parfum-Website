{{-- Map: the pin stays in the middle and the customer moves the map under it, like ride-hailing apps. --}}
<dialog data-map-dialog aria-labelledby="map-title" class="m-auto h-[min(42rem,calc(100dvh-1.5rem))] w-[calc(100%-1.5rem)] max-w-2xl bg-white p-0 text-brand-black shadow-2xl">
    <div class="flex h-full flex-col">
        <div class="flex items-center justify-between gap-2 border-b border-gray-200 py-1 pl-4 pr-1">
            <h2 id="map-title" class="font-mayluxa text-xl">Titik antar</h2>
            <button type="button" data-dialog-close aria-label="Tutup peta" class="flex h-11 w-11 items-center justify-center text-gray-500 active:bg-gray-100">
                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
            </button>
        </div>
        {{-- Card #209 (Owner 2026-12-06): paste what the customer sent instead of searching places; the map jumps to the point.
             "Cari" reads the field again as Enter does, which brings the map back to the pasted point after it was moved. --}}
        <div class="border-b border-gray-100 px-4 pb-3 pt-3" data-pin-paste>
            <label for="pin-paste" class="sr-only">Tempel link Google Maps, Sharelok, atau koordinat</label>
            <div class="flex">
                <div class="relative min-w-0 flex-1">
                    {{-- On a phone the link icon gives its room to the pasted link. --}}
                    <svg aria-hidden="true" class="pointer-events-none absolute left-3 top-1/2 hidden h-5 w-5 -translate-y-1/2 text-gray-500 sm:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg>
                    <input id="pin-paste" data-pin-paste-input type="text" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" enterkeyhint="go" maxlength="500" aria-describedby="pin-paste-status"
                        placeholder="Tempel link Maps atau koordinat" class="min-h-12 w-full border border-r-0 border-gray-300 bg-white pl-3 pr-2 text-base text-brand-black focus:relative focus:z-10 focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black aria-[invalid=true]:border-red-600 sm:pl-10 sm:pr-3">
                </div>
                {{-- aria-disabled, not disabled, while a link is read: the button keeps the focus it was pressed with. --}}
                <button type="button" data-pin-paste-search aria-describedby="pin-paste-status" class="min-h-12 shrink-0 border border-brand-black bg-brand-black px-3 text-base font-semibold text-white sm:px-4 [touch-action:manipulation] active:bg-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black aria-disabled:cursor-not-allowed aria-disabled:border-gray-300 aria-disabled:bg-gray-300 aria-disabled:text-gray-600">Cari<span class="sr-only"> titik dari link atau koordinat</span></button>
            </div>
            <p id="pin-paste-status" data-pin-paste-status role="status" aria-live="polite" class="mt-1.5 text-sm leading-5 text-gray-700 empty:hidden data-[state=error]:font-medium data-[state=error]:text-red-800 data-[state=ok]:font-medium data-[state=ok]:text-brand-black"></p>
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
            {{-- Card #209 (Owner 2026-12-06): while a pasted Sharelok is being read the map is covered, so the pin still on
                 screen is not taken for the answer. The status line above and the button's hint say it for screen readers. --}}
            <div data-map-reading hidden aria-hidden="true" class="absolute inset-0 z-[600] flex flex-col items-center justify-center gap-3 bg-white/85 px-6 text-center text-brand-black">
                <svg class="h-9 w-9 animate-spin motion-reduce:hidden" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".2" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                <p class="text-base font-semibold">Mencari titik dari link…</p>
            </div>
        </div>
        <div class="border-t border-gray-200 px-4 pb-4 pt-3">
            <p data-map-message role="status" aria-live="polite" class="text-sm leading-5 text-gray-700">Tempel link Google Maps, atau geser peta sampai pin tepat di titik antar.</p>
            {{-- Card #209: while the map's centre is on the store the button is unavailable (aria-disabled keeps it focusable) and this line says why. --}}
            <p id="map-store-hint" data-map-store-hint role="status" aria-live="polite" class="mt-1 text-sm font-semibold leading-5 text-amber-900 empty:hidden"></p>
            <button type="button" data-use-pin aria-describedby="map-store-hint" class="mt-3 flex min-h-14 w-full items-center justify-center bg-brand-black px-4 text-base font-semibold text-white [touch-action:manipulation] active:bg-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black disabled:bg-gray-300 disabled:text-gray-600 aria-disabled:cursor-not-allowed aria-disabled:bg-gray-300 aria-disabled:text-gray-600 aria-disabled:active:bg-gray-300">Pakai titik ini</button>
        </div>
    </div>
</dialog>
