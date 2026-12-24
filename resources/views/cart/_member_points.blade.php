{{--
    MEMBER-03 (Owner 2026-12-24): points and vouchers at the checkout without an account, on step 2. The customer sends a code from their
    own WhatsApp; checkout-member.js asks the server how far that is and shows the parts of that state (`data-member-when`). Without
    scripts, or when points are not offered, there is no card and the checkout works as before.

    `data-offered`: points were on offer when the page was made, so the card has its place while the script asks; without it nothing
    shows before the server says yes.
    `data-started`: the page came back from WhatsApp, or with points on a refused order, so paying waits for the server's answer. Who
    orders without points never waits for it.
    `data-kept`: the server has a form of this checkout, which has to follow what is typed from now on.
--}}
@php
    $memberAction = 'min-h-12 shrink-0 items-center justify-center gap-2 border border-brand-black bg-white px-4 text-base font-medium text-brand-black [touch-action:manipulation] [-webkit-tap-highlight-color:transparent] hover:bg-gray-50 active:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black aria-busy:text-gray-500 motion-safe:aria-busy:animate-pulse';
    $memberRow = 'flex min-h-12 cursor-pointer items-center gap-3 border-t border-gray-200 py-2 text-base text-brand-black [touch-action:manipulation] [-webkit-tap-highlight-color:transparent] has-[:disabled]:cursor-default has-[:disabled]:text-gray-500 has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-brand-black';
    $memberBox = 'h-5 w-5 shrink-0 accent-brand-black';
@endphp
<section data-member-card data-state="loading" data-token="{{ $memberPoints['token'] }}" data-start="{{ $memberPoints['start'] }}" data-status="{{ $memberPoints['status'] }}" data-keep="{{ $memberPoints['keep'] }}" data-picked="{{ json_encode($memberPoints['picked']) }}" @if ($memberPoints['offered'] || $memberError) data-offered @endif @if ($memberPoints['started'] && (! $errors->any() || old('points') !== null)) data-started @endif @if ($memberPoints['kept']) data-kept @endif hidden aria-labelledby="member-title" class="group/member mt-6 border border-gray-200 p-4">
    <div class="flex flex-wrap items-center gap-3">
        <div class="min-w-0 flex-1 basis-36 max-sm:group-data-[state=hidden]/member:basis-full max-sm:group-data-[state=waiting]/member:basis-full">
            <h3 id="member-title" tabindex="-1" data-member-title class="text-sm font-medium text-brand-black focus:outline-none">Poin &amp; voucher member</h3>
            <p data-member-when="waiting" hidden data-member-say class="mt-1 flex items-start gap-2 text-sm leading-5 text-gray-700">
                <span aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0 rounded-full border-2 border-gray-300 border-t-brand-black motion-safe:animate-spin"></span>
                <span data-member-wait class="text-balance">Kirim pesannya, lalu kembali ke sini.</span>
                <span data-member-late hidden>Belum masuk. Pastikan pesannya terkirim.</span>
            </p>
            <p data-member-when="hidden" hidden data-member-say class="mt-1 text-sm leading-5 text-gray-700">WhatsApp menyembunyikan nomor Anda.</p>
            <p data-member-when="expired" hidden data-member-say class="mt-1 text-sm leading-5 text-gray-700">Waktunya habis.</p>
            <p data-member-when="unavailable" hidden data-member-say class="mt-1 text-sm leading-5 text-gray-700">Belum bisa dicek.</p>
        </div>
        <span data-member-when="loading" aria-hidden="true" class="h-12 w-36 shrink-0 bg-gray-100 motion-safe:animate-pulse"></span>
        {{-- The same tab on a phone: a new one stays behind empty after WhatsApp opens (checkout-member.js sets the target). --}}
        <a href="https://wa.me/" data-member-open data-member-when="ready waiting hidden" hidden class="{{ $memberAction }} flex max-sm:group-data-[state=hidden]/member:w-full max-sm:group-data-[state=waiting]/member:w-full">
            <x-icon name="whatsapp" class="h-5 w-5 text-brand-emerald" />
            <span data-member-when="ready" hidden>Pakai poin</span><span data-member-when="waiting" hidden>Buka WhatsApp lagi</span><span data-member-when="hidden" hidden>Pakai nomor lain</span>
        </a>
        <button type="button" data-member-retry data-member-when="expired unavailable" hidden class="{{ $memberAction }} flex"><span data-member-when="expired" hidden>Kirim ulang</span><span data-member-when="unavailable" hidden>Coba lagi</span></button>
    </div>
    <div data-member-when="member not_member" hidden class="mt-1 flex items-center justify-between gap-3">
        <div class="min-w-0">
            <p data-member-when="member" hidden data-member-say class="break-words text-base font-medium text-brand-black"><span data-member-name></span> <span data-member-tier class="text-sm font-semibold text-[#8A6A2E]"></span></p>
            <p data-member-say class="text-sm leading-5 text-gray-600"><span data-member-phone class="whitespace-nowrap tabular-nums"></span> <span data-member-when="not_member" hidden class="inline-block">belum jadi member</span></p>
        </div>
        <button type="button" data-member-change class="flex min-h-11 shrink-0 items-center px-2 text-sm font-semibold text-brand-black underline underline-offset-4 [touch-action:manipulation] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black"><span data-member-when="member" hidden>Ganti nomor</span><span data-member-when="not_member" hidden>Pakai nomor lain</span></button>
    </div>
    <p data-member-error role="alert" tabindex="-1" class="mt-3 text-sm text-red-700 focus:outline-none" @unless ($memberError) hidden @endunless>{{ $memberError }}</p>
    {{-- What the customer had typed as the buyer before the proven number took its place ("0": nothing); "Ganti nomor" brings it back. --}}
    <input type="hidden" name="buyer_typed" value="{{ old('buyer_typed') }}" data-member-typed @disabled(old('buyer_typed') === null)>
    <div data-member-when="member" hidden class="mt-3">
        {{-- What is posted is the exact number of points; 0 is sent too, so an unticked box stays unticked after a refused submit. --}}
        <input type="hidden" name="points" value="0" data-member-points disabled>
        <label data-member-points-row class="{{ $memberRow }}">
            <input type="checkbox" data-member-use-points class="{{ $memberBox }}">
            <span class="min-w-0 flex-1">Pakai <span data-member-points-count class="tabular-nums"></span> poin</span>
            <span data-member-points-value class="shrink-0 whitespace-nowrap tabular-nums"></span>
        </label>
        <div data-member-vouchers></div>
        <p data-member-empty class="border-t border-gray-200 pt-3 text-sm text-gray-600">Belum ada poin atau voucher.</p>
        <template data-member-voucher-row>
            <label class="{{ $memberRow }}">
                <input type="checkbox" name="vouchers[]" data-member-voucher class="{{ $memberBox }}">
                <span class="min-w-0 flex-1"><span data-voucher-label class="block break-words"></span><span data-voucher-note class="block text-sm leading-5 text-gray-600"></span></span>
                <span data-voucher-value class="shrink-0 whitespace-nowrap tabular-nums"></span>
            </label>
        </template>
    </div>
    <p data-member-status role="status" class="sr-only"></p>
</section>
@vite('resources/js/checkout-member.js')
