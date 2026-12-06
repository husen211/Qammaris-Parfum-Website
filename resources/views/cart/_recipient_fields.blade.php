{{--
    ORD-30: recipient name and phone of the checkout. The phone field shows "+62" in front; 812…, 08…, 62… and +62…
    are all accepted, and the server turns 812… into +62812… (CheckoutRequest::phone) before its usual check.
--}}
@php
    $recipientField = 'mt-2 min-h-12 w-full border border-gray-300 bg-white px-3 py-3 text-base text-brand-black focus:border-brand-black focus:outline-none focus:ring-1 focus:ring-brand-black aria-[invalid=true]:border-red-700';
@endphp
<div>
    <label for="customer_name" class="block text-sm font-medium text-brand-black">Nama penerima <span aria-hidden="true">*</span></label>
    <input id="customer_name" name="customer_name" type="text" value="{{ old('customer_name') }}" required maxlength="100" autocomplete="name" @error('customer_name') aria-describedby="customer_name-error" @enderror aria-invalid="{{ $errors->has('customer_name') ? 'true' : 'false' }}" class="{{ $recipientField }}">
    @error('customer_name') <p id="customer_name-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
</div>
<div>
    <label for="customer_phone" class="block text-sm font-medium text-brand-black">Nomor HP <span aria-hidden="true">*</span></label>
    <div class="mt-2 flex">
        <span aria-hidden="true" class="flex min-h-12 shrink-0 items-center border border-r-0 border-gray-300 bg-[#FAF8F3] px-3 text-base text-gray-700">+62</span>
        <input id="customer_phone" name="customer_phone" type="tel" inputmode="tel" value="{{ old('customer_phone') }}" required maxlength="25" autocomplete="tel" placeholder="812 3456 7890"
            aria-describedby="phone-help{{ $errors->has('customer_phone') ? ' customer_phone-error' : '' }}" aria-invalid="{{ $errors->has('customer_phone') ? 'true' : 'false' }}"
            class="{{ str_replace('mt-2 ', '', $recipientField) }} min-w-0 flex-1 focus:relative">
    </div>
    <p id="phone-help" class="mt-2 text-xs text-gray-500">Nomor WhatsApp penerima. Boleh juga diawali 08 atau +62.</p>
    @error('customer_phone') <p id="customer_phone-error" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
</div>
