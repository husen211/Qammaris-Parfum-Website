@php
    // ADM-06 (Owner 2026-12-12): one "Cara menerima" picker for Buat pesanan, Data penerima and Ubah pesanan. It is sized
    // by its own width (@container), not the screen: full-width rows where it is narrow (the order page's right column,
    // phones, iPad), three equal tiles only from 42rem, so a label never wraps word by word or gets cut.
    // ORD-30: amber while nothing is chosen, red when "Buat pesanan" was pressed without a choice (ui/order-fulfillment-choice.js).
    $fulfillment = (string) ($fulfillment ?? '');
    $error ??= null;
    $hints ??= [];
    $prompt ??= true;
    $legendClass ??= 'block text-sm font-medium text-gray-700';
    $legend ??= 'Cara menerima';
    $class ??= '';
@endphp
<fieldset class="{{ $class }}" data-fulfillment-choice @if ($error) aria-describedby="fulfillment-error" @endif>
    <legend class="{{ $legendClass }}">{{ $legend }}</legend>
    <div class="@container mt-1">
        <div data-fulfillment-group data-unchosen="{{ $fulfillment === '' ? 'true' : 'false' }}" @if ($error) data-invalid="true" @endif
            class="grid gap-2 rounded-xl border border-transparent @2xl:grid-cols-3 data-[unchosen=true]:border-amber-400 data-[unchosen=true]:bg-amber-50 data-[unchosen=true]:p-2 data-[invalid=true]:border-red-500! data-[invalid=true]:bg-red-50!">
            @foreach (['pickup' => 'store', 'local_delivery' => 'scooter', 'intercity' => 'truck'] as $key => $iconName)
                <label class="group/choice relative flex min-h-14 cursor-pointer touch-manipulation items-center gap-3 rounded-lg border border-gray-300 bg-white py-3 pl-4 pr-12 text-gray-900 transition-colors duration-150 ease-out [-webkit-tap-highlight-color:transparent] hover:border-gray-500 active:bg-gray-100 has-[:checked]:border-black has-[:checked]:bg-black has-[:checked]:text-white has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-black/30 has-[:focus-visible]:ring-offset-2 motion-reduce:transition-none @2xl:flex-col @2xl:justify-center @2xl:gap-1.5 @2xl:px-3 @2xl:py-4 @2xl:text-center">
                    <input type="radio" name="fulfillment" value="{{ $key }}" class="sr-only" data-label="{{ \App\Models\OnlineOrder::FULFILLMENTS[$key] }}" data-fulfillment @checked($fulfillment === $key) @if ($error) aria-invalid="true" @endif>
                    <x-icon :name="$iconName" class="shrink-0 text-xl text-gray-500 group-has-[:checked]/choice:text-white" />
                    <span class="min-w-0 text-balance">
                        <span class="block text-base font-semibold leading-snug" data-choice-label>{{ \App\Models\OnlineOrder::FULFILLMENTS[$key] }}</span>
                        @isset($hints[$key])<span class="block text-sm text-gray-600 group-has-[:checked]/choice:text-white/80">{{ $hints[$key] }}</span>@endisset
                    </span>
                    {{-- The chosen row also carries a check, so the choice does not rest on the fill alone. --}}
                    <x-icon name="check" class="absolute right-4 top-1/2 -translate-y-1/2 scale-50 text-lg opacity-0 transition duration-150 ease-out group-has-[:checked]/choice:scale-100 group-has-[:checked]/choice:opacity-100 motion-reduce:transition-none @2xl:right-2.5 @2xl:top-2.5 @2xl:translate-y-0" />
                </label>
            @endforeach
        </div>
    </div>
    @if ($prompt)
        <p class="mt-2 text-sm font-medium text-amber-900" data-fulfillment-prompt @if ($fulfillment !== '' || $error) hidden @endif>Pilih cara menerima dulu. Kolom alamat muncul setelah ini.</p>
    @endif
    <p id="fulfillment-error" class="mt-1 text-sm font-medium text-red-700" role="alert" data-fulfillment-error @unless ($error) hidden @endunless>{{ $error ?: 'Pilih cara menerima pesanan.' }}</p>
</fieldset>
