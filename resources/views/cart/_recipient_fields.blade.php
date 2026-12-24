{{--
    ORD-30: recipient name and phone of the checkout. The phone field shows "+62" in front; 812…, 08…, 62… and +62…
    are all accepted, and the server turns 812… into +62812… (CheckoutRequest::phone) before its usual check. Filled in
    again, that "+62" is not repeated in the field.
    MEMBER-03 (Owner 2026-12-24): one form for the recipient. "Kirim ke orang lain" adds the customer's own number, the only
    thing asked twice; without the tick the recipient is the customer.
--}}
@php
    $recipientField = 'mt-2 min-h-12 w-full border border-gray-300 bg-white px-3 py-3 text-base text-brand-black placeholder:text-gray-400 focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black aria-[invalid=true]:border-red-700';
    // Owner 2026-12-07: one small icon per field, inside the input on the left.
    $fieldIcon = 'pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-500';
    $afterPrefix = fn (string $field): string => \Illuminate\Support\Str::chopStart((string) old($field), '+62');
@endphp
<div>
    <label for="customer_name" class="block text-sm font-medium text-brand-black">Nama penerima <span aria-hidden="true">*</span></label>
    <div class="relative mt-2">
        <x-icon name="user" class="{{ $fieldIcon }}" />
        <input id="customer_name" name="customer_name" type="text" value="{{ old('customer_name') }}" required maxlength="100" autocomplete="name" placeholder="Nama lengkap" @error('customer_name') aria-describedby="customer_name-error" @enderror aria-invalid="{{ $errors->has('customer_name') ? 'true' : 'false' }}" class="{{ str_replace('mt-2 ', '', $recipientField) }} pl-11">
    </div>
    @error('customer_name') <p id="customer_name-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
</div>
<div>
    <label for="customer_phone" class="block text-sm font-medium text-brand-black">Nomor HP penerima <span aria-hidden="true">*</span></label>
    <div class="mt-2 flex">
        <span aria-hidden="true" class="flex min-h-12 shrink-0 items-center gap-2 border border-r-0 border-gray-300 bg-[#FAF8F3] px-3 text-base text-gray-700"><x-icon name="phone" class="h-5 w-5 text-gray-500" />+62</span>
        <input id="customer_phone" name="customer_phone" type="tel" inputmode="tel" value="{{ $afterPrefix('customer_phone') }}" required maxlength="25" autocomplete="tel" placeholder="812 xxxx xxxx"
            aria-describedby="phone-help{{ $errors->has('customer_phone') ? ' customer_phone-error' : '' }}" aria-invalid="{{ $errors->has('customer_phone') ? 'true' : 'false' }}"
            class="{{ str_replace('mt-2 ', '', $recipientField) }} min-w-0 flex-1 focus:relative">
    </div>
    <p id="phone-help" class="mt-2 text-xs text-gray-500"><span data-recipient-orders @if (old('other_buyer')) hidden @endif>Nomor WhatsApp, boleh diawali 08.</span><span data-recipient-apart @unless (old('other_buyer')) hidden @endunless>Boleh diawali 08.</span></p>
    @error('customer_phone') <p id="customer_phone-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
    @if ($savesOrder ?? false)
        <label class="mt-2 inline-flex min-h-11 cursor-pointer items-center gap-3 text-base text-brand-black [touch-action:manipulation] [-webkit-tap-highlight-color:transparent]">
            <input type="checkbox" name="other_buyer" value="1" @checked(old('other_buyer')) aria-controls="buyer-number" class="h-5 w-5 shrink-0 accent-brand-black" data-other-buyer>
            Kirim ke orang lain
        </label>
    @endif
</div>
@if ($savesOrder ?? false)
    <div id="buyer-number" data-buyer-number @unless (old('other_buyer')) hidden @endunless>
        <label for="buyer_phone" class="block text-sm font-medium text-brand-black">Nomor WhatsApp Anda <span aria-hidden="true">*</span></label>
        <div class="mt-2 flex">
            <span aria-hidden="true" class="flex min-h-12 shrink-0 items-center gap-2 border border-r-0 border-gray-300 bg-[#FAF8F3] px-3 text-base text-gray-700"><x-icon name="whatsapp" class="h-5 w-5 text-gray-500" />+62</span>
            <input id="buyer_phone" name="buyer_phone" type="tel" inputmode="tel" value="{{ $afterPrefix('buyer_phone') }}" @required(old('other_buyer')) maxlength="25" autocomplete="section-buyer tel" placeholder="812 xxxx xxxx"
                @error('buyer_phone') aria-describedby="buyer_phone-error" @enderror aria-invalid="{{ $errors->has('buyer_phone') ? 'true' : 'false' }}"
                class="{{ str_replace('mt-2 ', '', $recipientField) }} min-w-0 flex-1 read-only:bg-gray-100 read-only:text-gray-600 focus:relative">
        </div>
        @error('buyer_phone') <p id="buyer_phone-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
    </div>
@endif
