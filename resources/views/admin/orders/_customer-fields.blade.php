@php
    $order ??= null;
    $input = 'mt-1 min-h-12 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-base focus:border-black focus:outline-none focus:ring-2 focus:ring-black/10';
    // ORD-30 (Owner 2026-12-07): at most one small icon per field, inside the input on the left.
    $withIcon = $input.' pl-11';
    $icon = 'pointer-events-none absolute left-3.5 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-500';
    $value = fn (string $field) => old($field, $order?->{$field});
    $fulfillment = (string) $value('fulfillment');
    $delivery = in_array($fulfillment, ['local_delivery', 'intercity'], true);
    $fulfillmentError = $errors->first('fulfillment');
@endphp
<div class="grid gap-4 sm:grid-cols-2">
    <div>
        <label for="customer_name" class="block text-sm font-medium text-gray-700">Nama penerima</label>
        <div class="relative">
            <x-icon name="user" class="{{ $icon }}" />
            <input id="customer_name" name="customer_name" value="{{ $value('customer_name') }}" maxlength="100" autocomplete="off" placeholder="Nama lengkap" class="{{ $withIcon }}">
        </div>
        @error('customer_name')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
    <div>
        <label for="customer_phone" class="block text-sm font-medium text-gray-700">Nomor HP</label>
        <div class="relative">
            <x-icon name="phone" class="{{ $icon }}" />
            <input id="customer_phone" name="customer_phone" type="tel" inputmode="tel" value="{{ $value('customer_phone') }}" maxlength="25" autocomplete="off" placeholder="08xx xxxx xxxx" class="{{ $withIcon }}">
        </div>
        @error('customer_phone')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
    {{-- ORD-30: three large choices instead of a dropdown; address, Daerah pengiriman and the Titik antar card wait for one (ui/order-fulfillment-choice.js). --}}
    <fieldset class="sm:col-span-2" data-fulfillment-choice @if ($fulfillmentError) aria-describedby="fulfillment-error" @endif>
        <legend class="block text-sm font-medium text-gray-700">Cara menerima</legend>
        <div data-fulfillment-group data-unchosen="{{ $fulfillment === '' ? 'true' : 'false' }}" @if ($fulfillmentError) data-invalid="true" @endif
            class="mt-1 grid gap-2 rounded-xl border border-transparent sm:grid-cols-3 data-[unchosen=true]:border-amber-400 data-[unchosen=true]:bg-amber-50 data-[unchosen=true]:p-2 data-[invalid=true]:border-red-500! data-[invalid=true]:bg-red-50!">
            @foreach (['pickup' => 'store', 'local_delivery' => 'scooter', 'intercity' => 'truck'] as $key => $iconName)
                <label class="group/choice flex min-h-14 cursor-pointer items-center gap-3 rounded-lg border border-gray-300 bg-white px-4 text-base font-semibold text-gray-900 hover:border-gray-500 has-[:checked]:border-black has-[:checked]:bg-black has-[:checked]:text-white has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-black/30 has-[:focus-visible]:ring-offset-2">
                    <input type="radio" name="fulfillment" value="{{ $key }}" class="sr-only" data-label="{{ \App\Models\OnlineOrder::FULFILLMENTS[$key] }}" @checked($fulfillment === $key) @if ($fulfillmentError) aria-invalid="true" @endif>
                    <x-icon :name="$iconName" class="h-5 w-5 shrink-0 text-gray-500 group-has-[:checked]/choice:text-white" />
                    <span>{{ \App\Models\OnlineOrder::FULFILLMENTS[$key] }}</span>
                </label>
            @endforeach
        </div>
        <p class="mt-2 text-sm font-medium text-amber-900" data-fulfillment-prompt @if ($fulfillment !== '' || $fulfillmentError) hidden @endif>Pilih cara menerima dulu. Kolom alamat muncul setelah ini.</p>
        <p id="fulfillment-error" class="mt-1 text-sm font-medium text-red-700" role="alert" data-fulfillment-error @unless ($fulfillmentError) hidden @endunless>{{ $fulfillmentError ?: 'Pilih cara menerima pesanan.' }}</p>
    </fieldset>
    <div class="sm:col-span-2" data-show-for="local_delivery intercity" @unless ($delivery) hidden @endunless>
        <label for="address" class="block text-sm font-medium text-gray-700">Alamat</label>
        <div class="relative">
            <x-icon name="house" class="pointer-events-none absolute left-3.5 top-4 h-5 w-5 text-gray-500" />
            <textarea id="address" name="address" rows="2" maxlength="500" placeholder="Nama jalan, no. rumah, patokan" class="{{ $withIcon }}">{{ $value('address') }}</textarea>
        </div>
        @error('address')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
    {{-- ORD-33: luar kota names its kelurahan with the checkout's search; the server writes its postcode. --}}
    <div class="sm:col-span-2" data-show-for="intercity" @unless ($fulfillment === 'intercity') hidden @endunless>
        @include('admin.orders._area-field', ['key' => 'customer', 'kode' => $value('wilayah_kode'), 'postcode' => $order?->fulfillment === 'intercity' ? $order->postcode : null,
            'error' => $errors->first('wilayah_kode') ?: null, 'inputClass' => $input])
    </div>
    <div>
        <label for="packaging" class="block text-sm font-medium text-gray-700">Paperbag</label>
        <select id="packaging" name="packaging" class="{{ $input }}">
            <option value="">Pilih…</option>
            {{-- #250 (V2 only): adding a paperbag would raise the bill once charges are locked; removing it stays possible. --}}
            @php($paperbagLocked = $order?->isV2() && $order->chargesLocked() && $order->packaging !== 'paperbag')
            @foreach (\App\Models\OnlineOrder::PACKAGING as $key => $label)
                <option value="{{ $key }}" @selected($value('packaging') === $key) @disabled($paperbagLocked && $key === 'paperbag')>{{ $label }}</option>
            @endforeach
        </select>
        @if ($paperbagLocked)<p class="mt-1 text-xs text-gray-600" data-paperbag-locked>{{ \App\Models\OnlineOrder::CHARGES_LOCKED }}</p>@endif
        @error('packaging')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
    <div class="sm:col-span-2">
        <label for="customer_note" class="block text-sm font-medium text-gray-700">Catatan <span class="font-normal text-gray-500">(opsional)</span></label>
        <input id="customer_note" name="customer_note" value="{{ $value('customer_note') }}" maxlength="300" class="{{ $input }}">
        @error('customer_note')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
</div>
