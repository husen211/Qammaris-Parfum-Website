@use('App\Support\RecipientRequest')
{{--
    Card #211 (Owner 2026-12-06): two helpers above the recipient fields while staff fill them in themselves.

    "Minta data ke customer": the ready WhatsApp message (one labelled line per item, following "cara menerima"),
    "Salin pesan" and, once a number is known, "Buka WhatsApp". Copying or opening records nothing on the order.
    "Tempel balasan customer": the reply is read in the browser into the fields below (resources/js/ui/recipient-reply.js);
    the box has no name, so the reply itself is never sent with the form.

    Without JavaScript the message is still there to select and copy; "Salin pesan" and the reply reader need it and
    stay hidden. The fields are found by name in the surrounding form.
--}}
@php
    $askMessages = RecipientRequest::messages();
    $askUrl = RecipientRequest::whatsappUrl(old('customer_phone'), old('fulfillment'));
    // "flex" drops the browser's own triangle, so the summary carries a chevron that turns when the block is open.
    $toolSummary = 'flex min-h-11 cursor-pointer list-none items-center gap-2 rounded text-sm font-semibold text-gray-900 hover:text-black focus:outline-none focus-visible:ring-2 focus-visible:ring-black/30 [&::-webkit-details-marker]:hidden';
    $toolChevron = '<svg aria-hidden="true" class="h-4 w-4 shrink-0 text-gray-600 transition-transform group-open/tool:rotate-90 motion-reduce:transition-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg>';
    $toolButton = 'inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-900 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-black/30';
    $toolBox = 'mt-2 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-base leading-6 focus:border-black focus:outline-none focus:ring-2 focus:ring-black/10';
@endphp
<div class="border-b border-gray-200 pb-2" data-recipient-tools data-messages='@json($askMessages)' data-reader='@json(RecipientRequest::reader())' data-whatsapp-url="{{ route('admin.orders.recipient-request') }}">
    <details class="group/tool" data-recipient-ask>
        <summary class="{{ $toolSummary }}">{!! $toolChevron !!}<span class="underline decoration-gray-400 underline-offset-4">Minta data ke customer</span></summary>
        <div class="pb-3">
            <label for="recipient-ask-message" class="block text-sm text-gray-600">Pesan WhatsApp siap kirim. Isinya mengikuti cara menerima yang dipilih.</label>
            <textarea id="recipient-ask-message" readonly rows="10" data-ask-message class="{{ $toolBox }} bg-gray-50 text-sm">{{ $askMessages[old('fulfillment', '')] ?? $askMessages[''] }}</textarea>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <button type="button" hidden data-ask-copy class="{{ $toolButton }}">Salin pesan</button>
                <a data-ask-whatsapp @if ($askUrl) href="{{ $askUrl }}" @else hidden @endif target="_blank" rel="noopener noreferrer" class="{{ $toolButton }}">Buka WhatsApp<span class="sr-only"> (tab baru)</span></a>
            </div>
            <p data-ask-status role="status" aria-live="polite" class="mt-2 text-sm font-semibold text-gray-900 empty:hidden"></p>
            <p data-ask-no-number @if ($askUrl) hidden @endif class="mt-2 text-sm text-gray-600">Untuk membuka WhatsApp langsung, isi Nomor HP / WA di bawah atau pilih pelanggan di langkah 1.</p>
        </div>
    </details>
    <details hidden class="group/tool" data-recipient-reply>
        <summary class="{{ $toolSummary }}">{!! $toolChevron !!}<span class="underline decoration-gray-400 underline-offset-4">Tempel balasan customer</span></summary>
        <div class="pb-3">
            <label for="recipient-reply-text" class="block text-sm text-gray-600">Tempel balasan WhatsApp customer. Baris berlabel seperti "Nama penerima:" dan link lokasi diisikan ke kolom di bawah; periksa lagi sebelum membuat pesanan.</label>
            <textarea id="recipient-reply-text" rows="5" data-reply-text autocomplete="off" spellcheck="false" class="{{ $toolBox }}"></textarea>
            <button type="button" data-reply-fill class="{{ $toolButton }} mt-2">Isi dari balasan</button>
            <p data-reply-status role="status" aria-live="polite" class="mt-2 text-sm font-semibold text-gray-900 empty:hidden"></p>
            <div hidden data-reply-conflict role="group" aria-labelledby="recipient-reply-conflict-title" class="mt-2 border-l-4 border-amber-400 bg-amber-50 p-3">
                <p id="recipient-reply-conflict-title" class="text-sm font-semibold text-amber-900">Kolom ini sudah berisi data lain. Ganti dengan isi balasan?</p>
                <ul data-reply-conflict-list class="mt-1 list-disc space-y-1 break-words pl-5 text-sm text-gray-900"></ul>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button type="button" data-reply-replace class="{{ $toolButton }}">Ganti dengan balasan</button>
                    <button type="button" data-reply-keep class="{{ $toolButton }}">Biarkan isi lama</button>
                </div>
            </div>
        </div>
    </details>
</div>
