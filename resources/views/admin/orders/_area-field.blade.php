{{-- ORD-33 (Owner 2026-12-08): "Daerah pengiriman" for Kirim ke luar kota in the staff forms, the same kelurahan search
     as the checkout (partials/area-dialog, resources/js/ui/order-area-field.js). Only the kelurahan's kode is posted; its
     postcode, kecamatan and kelurahan come from the server's own list. An older destination without a kelurahan shows
     the postcode it keeps until the address changes.
     $key: unique id prefix · $kode: the kelurahan now · $postcode: an older destination's postcode · $error · $inputClass --}}
@php
    $place = \App\Support\Wilayah::find($kode ?? null);
    $label = $place ? \App\Support\Wilayah::label($place) : '';
    $errorId = $key.'-area-error';
@endphp
<div data-area-field data-areas-url="{{ route('admin.orders.areas') }}">
    <p id="{{ $key }}-area-title" class="block text-sm font-medium text-gray-700">Daerah pengiriman</p>
    <div class="relative">
        <button type="button" id="{{ $key }}-area" data-area-open aria-haspopup="dialog" aria-labelledby="{{ $key }}-area-title {{ $key }}-area"
            @if ($error ?? null) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
            class="{{ $inputClass }} relative flex items-center pl-11 pr-12 text-left aria-[invalid=true]:border-red-500">
            <x-icon name="search" class="pointer-events-none absolute left-3.5 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-500" />
            <span data-area-text class="min-w-0 {{ $label ? 'text-gray-900' : 'text-gray-500' }}">{{ $label ?: 'Ketik untuk cari daerah pengiriman' }}</span>
        </button>
        <button type="button" data-area-clear @unless ($label) hidden @endunless aria-label="Hapus daerah pengiriman"
            class="absolute bottom-0 right-0 flex h-12 w-12 items-center justify-center rounded-r-lg text-gray-500 hover:text-gray-900 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-black">
            <x-icon name="x" class="h-5 w-5" />
        </button>
    </div>
    <input type="hidden" name="wilayah_kode" value="{{ $place['kode'] ?? '' }}" data-area-kode data-near-store="{{ \App\Support\DeliveryPin::requiredFor($place) ? 'true' : 'false' }}">
    @if (! $place && filled($postcode ?? null))
        <p class="mt-1 text-sm text-gray-500" data-area-older>Kode pos tercatat: {{ $postcode }}.</p>
    @endif
    <p id="{{ $errorId }}" class="mt-1 text-sm text-red-700" data-area-error @unless ($error ?? null) hidden @endunless>{{ $error ?? '' }}</p>
</div>
@once
    {{-- One search dialog per page, outside every form (a form may be hidden while another one is edited). --}}
    @push('scripts')
        @include('partials.area-dialog')
    @endpush
@endonce
