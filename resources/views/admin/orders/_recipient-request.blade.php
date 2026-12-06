@use('App\Support\RecipientRequest')
{{--
    Card #211 (Owner 2026-12-06): "Minta data ke customer" above the recipient fields while staff fill them in
    themselves. The ready WhatsApp message (one short labelled line per item, following "cara menerima"), "Salin pesan"
    and, once a number is known, "Buka WhatsApp". Copying or opening records nothing on the order.

    Without JavaScript the message is still there to select and copy; "Salin pesan" needs it and stays hidden.
    The fields are found by name in the surrounding form.
--}}
@php
    $askMessages = RecipientRequest::messages();
    $askUrl = RecipientRequest::whatsappUrl(old('customer_phone'), old('fulfillment'));
    $askButton = 'inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-900 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-black/30';
@endphp
<details class="group/ask border-b border-gray-200 pb-2" data-recipient-request data-messages='@json($askMessages)' data-whatsapp-url="{{ route('admin.orders.recipient-request') }}">
    {{-- "flex" drops the browser's own triangle, so the summary carries a chevron that turns when the block is open. --}}
    <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 rounded text-sm font-semibold text-gray-900 hover:text-black focus:outline-none focus-visible:ring-2 focus-visible:ring-black/30 [&::-webkit-details-marker]:hidden">
        <svg aria-hidden="true" class="h-4 w-4 shrink-0 text-gray-600 transition-transform group-open/ask:rotate-90 motion-reduce:transition-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg>
        <span class="underline decoration-gray-400 underline-offset-4">Minta data ke customer</span>
    </summary>
    <div class="pb-3">
        <label for="recipient-ask-message" class="block text-sm text-gray-600">Pesan WhatsApp siap kirim. Isinya mengikuti cara menerima yang dipilih.</label>
        <textarea id="recipient-ask-message" readonly rows="8" data-ask-message class="mt-2 w-full rounded-lg border border-gray-300 bg-gray-50 px-3 py-2.5 text-sm leading-6 focus:border-black focus:outline-none focus:ring-2 focus:ring-black/10">{{ $askMessages[old('fulfillment', '')] ?? $askMessages[''] }}</textarea>
        <div class="mt-2 flex flex-wrap items-center gap-2">
            <button type="button" hidden data-ask-copy class="{{ $askButton }}">Salin pesan</button>
            <a data-ask-whatsapp @if ($askUrl) href="{{ $askUrl }}" @else hidden @endif target="_blank" rel="noopener noreferrer" class="{{ $askButton }}">Buka WhatsApp<span class="sr-only"> (tab baru)</span></a>
        </div>
        <p data-ask-status role="status" aria-live="polite" class="mt-2 text-sm font-semibold text-gray-900 empty:hidden"></p>
        <p data-ask-no-number @if ($askUrl) hidden @endif class="mt-2 text-sm text-gray-600">Untuk membuka WhatsApp langsung, isi Nomor HP / WA di bawah atau pilih pelanggan di langkah 1.</p>
    </div>
</details>
