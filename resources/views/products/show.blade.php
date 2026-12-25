@extends('layouts.app')

@php
    $brandName = $product->brand?->name ?? 'Brand belum diisi';
    $detailContext = $catalogState->query();
    $offer = $product->activeOffer;
    $displayPrice = $offer?->price;
    $descriptionText = trim((string) $product->description);
    // STOCK-04: for a browser whose cart was refused, a product whose last bottle is taken is shown as sold out.
    $effectiveAvailability = $lastBottleTaken ? \App\Models\Product::AVAILABILITY_SOLD_OUT : $product->effective_availability;
    $managedByApp = $product->availability_source === 'qammaris_app';
    $availability = match ($effectiveAvailability) {
        \App\Models\Product::AVAILABILITY_AVAILABLE => [
            'label' => 'Tersedia saat diperiksa',
            'detail' => 'Konfirmasi kembali sebelum berkunjung atau memesan.',
            'dot' => 'bg-emerald-600',
            'text' => 'text-emerald-800',
        ],
        \App\Models\Product::AVAILABILITY_SOLD_OUT => [
            'label' => 'Sold out',
            'detail' => \App\Support\RestockRequests::enabled() ? '' : 'Produk tetap dapat ditanyakan untuk informasi restock.',
            'dot' => 'bg-[#c62828]',
            'text' => 'text-gray-600',
        ],
        default => [
            'label' => 'Konfirmasi stok',
            'detail' => 'Website tidak menampilkan stok secara real-time.',
            'dot' => 'bg-amber-500',
            'text' => 'text-amber-800',
        ],
    };
    $availability['label'] = $lastBottleTaken ? 'Habis' : \App\Support\CatalogAvailability::label($product);
    if ($effectiveAvailability === \App\Models\Product::AVAILABILITY_AVAILABLE) {
        $availability['detail'] = \App\Support\CatalogAvailability::detail($product);
    } elseif ($managedByApp) {
        $availability['detail'] = $effectiveAvailability === \App\Models\Product::AVAILABILITY_UNKNOWN
            ? 'Tanyakan melalui WhatsApp.' : '';
    }
    $storeStatus = $lastBottleTaken ? null : \App\Support\CatalogAvailability::storeStatus($product);
    $availabilityCheckedLabel = ! $managedByApp && $product->availability_checked_at
        ? $product->availability_checked_at->locale('id')->diffForHumans()
        : null;
    $galleryImages = $product->images
        ->sortBy([
            ['is_primary', 'desc'],
            ['sort_order', 'asc'],
            ['id', 'asc'],
        ])
        ->values();
    $primaryImage = $product->primaryImage ?? $galleryImages->first();
    $mainImageUrl = $primaryImage?->image_url ?? asset('images/product-placeholder.svg');
    $hasProductImage = $primaryImage !== null;
    $notes = collect([
        'Top notes' => $product->fragrance_notes['top'] ?? [],
        'Middle notes' => $product->fragrance_notes['middle'] ?? [],
        'Base notes' => $product->fragrance_notes['base'] ?? [],
    ])->filter(fn ($values) => is_array($values) && count($values) > 0);
    $productJsonLd = [
        chr(64).'context' => 'https://schema.org',
        chr(64).'type' => 'Product',
        'name' => $product->name,
        'url' => route('products.show', $product->slug),
        'description' => Str::limit($descriptionText, 200),
        'image' => $mainImageUrl,
        'brand' => [
            chr(64).'type' => 'Brand',
            'name' => $brandName,
        ],
    ];

    if ($displayPrice !== null) {
        $productJsonLd['offers'] = [
            chr(64).'type' => 'Offer',
            'priceCurrency' => 'IDR',
            'price' => $displayPrice,
            'url' => route('products.show', $product->slug),
            'itemCondition' => 'https://schema.org/NewCondition',
        ];
        // SEO-01: stock follows the visible status; "ask us" states stay without a claim.
        $schemaAvailability = match ($effectiveAvailability) {
            \App\Models\Product::AVAILABILITY_AVAILABLE => 'https://schema.org/InStock',
            \App\Models\Product::AVAILABILITY_SOLD_OUT => 'https://schema.org/OutOfStock',
            default => null,
        };
        if ($schemaAvailability) {
            $productJsonLd['offers']['availability'] = $schemaAvailability;
        }
    }
    $breadcrumbJsonLd = [
        chr(64).'context' => 'https://schema.org',
        chr(64).'type' => 'BreadcrumbList',
        'itemListElement' => [
            [chr(64).'type' => 'ListItem', 'position' => 1, 'name' => 'Beranda', 'item' => route('home')],
            [chr(64).'type' => 'ListItem', 'position' => 2, 'name' => 'Katalog', 'item' => route('products.index')],
            [chr(64).'type' => 'ListItem', 'position' => 3, 'name' => $product->name, 'item' => route('products.show', $product->slug)],
        ],
    ];

    $productJsonLdFlags = JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_HEX_APOS
        | JSON_HEX_QUOT
        | JSON_THROW_ON_ERROR;
@endphp

@section('title', $product->name.' - '.$brandName)
@section('meta_description', Str::limit($descriptionText, 160))
@section('og_type', 'product')
@section('og_image', $mainImageUrl)

@section('content')
    <section class="min-h-screen bg-white pb-16 pt-20 md:pb-20 md:pt-24" aria-labelledby="product-title">
        <div class="container mx-auto px-4 lg:px-12">
            <div class="mb-5 flex flex-wrap items-center justify-between gap-3 md:mb-7">
                <a href="{{ $catalogUrl }}" data-catalog-return
                    class="inline-flex min-h-11 items-center gap-2 text-xs font-semibold uppercase tracking-[0.16em] text-brand-black underline decoration-gray-300 underline-offset-4 transition-colors hover:text-brand-gold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                    <x-icon name="arrow-left" />
                    Kembali
                </a>

                <nav aria-label="Breadcrumb" class="hidden min-w-0 items-center gap-2 text-[10px] uppercase tracking-widest text-gray-400 md:flex">
                    <a href="{{ route('home') }}" class="hover:text-brand-black focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">Beranda</a>
                    <span aria-hidden="true">/</span>
                    <a href="{{ $catalogUrl }}" class="hover:text-brand-black focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">Katalog</a>
                    <span aria-hidden="true">/</span>
                    <span class="max-w-72 truncate font-semibold text-brand-black" aria-current="page">{{ $product->name }}</span>
                </nav>
            </div>

            <div class="grid items-start gap-6 md:gap-8 lg:grid-cols-[minmax(0,1.05fr)_minmax(24rem,0.95fr)] lg:gap-14 xl:gap-20">
                <section class="order-1 min-w-0" aria-label="Galeri {{ $product->name }}" data-product-gallery>
                    <div class="mx-auto w-full max-w-[15rem] lg:max-w-sm">
                        <div class="product-gallery__frame relative aspect-[4/5] overflow-hidden bg-white" data-gallery-frame>
                            <img id="mainImage" src="{{ $mainImageUrl }}"
                                alt="{{ $hasProductImage ? $product->name : 'Foto '.$product->name.' sedang dilengkapi' }}"
                                width="720" height="900" fetchpriority="high" decoding="async" draggable="false"
                                class="h-full w-full object-contain object-center opacity-95 transition-opacity duration-300 motion-reduce:transition-none {{ $hasProductImage ? '' : 'p-8 lg:p-12' }} {{ $effectiveAvailability === \App\Models\Product::AVAILABILITY_SOLD_OUT ? 'grayscale-[25%]' : '' }}">

                            @if ($product->is_best_seller)
                                <span class="absolute left-0 top-0 bg-brand-black px-3 py-2 text-[11px] font-bold uppercase tracking-widest text-white">Terlaris</span>
                            @endif

                            @unless ($hasProductImage)
                                <span class="absolute inset-x-3 bottom-3 bg-white/90 px-3 py-2 text-center text-[11px] font-semibold uppercase tracking-[0.16em] text-gray-600 backdrop-blur-sm">
                                    Foto sedang dilengkapi
                                </span>
                            @endunless
                        </div>

                        @if ($galleryImages->count() > 1)
                            <div class="mt-2 flex items-center justify-between lg:hidden" aria-label="Navigasi foto produk">
                                <button type="button" data-gallery-step="-1" aria-label="Foto sebelumnya" disabled
                                    class="h-11 w-11 border border-gray-200 text-lg disabled:opacity-30 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-black"><x-icon name="arrow-left" /></button>
                                <span data-gallery-position aria-live="polite" class="text-xs tabular-nums text-gray-500">1 / {{ $galleryImages->count() }}</span>
                                <button type="button" data-gallery-step="1" aria-label="Foto berikutnya"
                                    class="h-11 w-11 border border-gray-200 text-lg disabled:opacity-30 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-black"><x-icon name="arrow-right" /></button>
                            </div>
                            <div class="mt-3 flex justify-center gap-3 overflow-x-auto pb-2 lg:justify-start" aria-label="Pilihan foto produk">
                                @foreach ($galleryImages as $image)
                                    <button type="button" data-gallery-thumbnail
                                        data-gallery-src="{{ $image->image_url }}"
                                        data-gallery-alt="{{ $product->name }} — foto {{ $loop->iteration }}"
                                        aria-label="Tampilkan foto {{ $loop->iteration }} dari {{ $product->name }}"
                                        aria-pressed="{{ $loop->first ? 'true' : 'false' }}"
                                        class="h-14 w-14 shrink-0 overflow-hidden border bg-white p-1 transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black md:h-16 md:w-16 {{ $loop->first ? 'border-brand-black' : 'border-gray-200 hover:border-gray-500' }}">
                                        <img src="{{ $image->image_url }}" alt="" width="64" height="64" loading="lazy" decoding="async" class="h-full w-full object-cover">
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        <p data-gallery-feedback role="status" class="mt-2 text-center text-xs text-gray-500"></p>
                        <button type="button" data-gallery-retry hidden class="mx-auto min-h-11 text-xs underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-black">Coba lagi</button>
                    </div>
                </section>

                <section class="order-2 min-w-0 lg:sticky lg:top-28" aria-labelledby="product-title">
                    @if ($product->brand_id)
                        {{-- SEO-03: a configured brand links to its permanent brand page instead of the noindex filter. --}}
                        <a href="{{ $brandPage?->url() ?? route('products.index', ['brand' => [$product->brand_id]]) }}"
                            class="inline-flex min-h-11 items-center text-[11px] font-bold uppercase tracking-[0.2em] text-brand-emerald hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                            {{ $brandName }}
                        </a>
                    @else
                        <p class="flex min-h-11 items-center text-[11px] font-bold uppercase tracking-[0.2em] text-gray-400">{{ $brandName }}</p>
                    @endif

                    <h1 id="product-title" class="font-mayluxa text-3xl leading-tight text-brand-black sm:text-4xl lg:text-5xl">
                        {{ $product->name }}
                    </h1>

                    @if ($offer)
                        <div class="mt-5 flex flex-wrap items-end justify-between gap-x-6 gap-y-3 border-b border-gray-200 pb-5 md:mt-6 md:pb-6">
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-gray-600">Ukuran</p>
                                <p class="mt-1 text-base font-medium text-brand-black">{{ $offer->volume }} ml</p>
                            </div>
                            <div class="text-right">
                                @if ($struckPrice = $product->struckPrice($offer->price))
                                    <p class="text-sm text-gray-500 line-through"><span class="sr-only">Harga sebelumnya </span>{{ format_rupiah($struckPrice) }}</p>
                                @endif
                                <p class="mt-1 text-2xl font-semibold tabular-nums text-brand-black lg:text-3xl">{{ format_rupiah($offer->price) }}</p>
                            </div>
                        </div>
                    @else
                        <div class="mt-5 border-y border-gray-200 py-4 md:mt-6">
                            <p class="text-sm font-semibold text-brand-black">Data sedang dilengkapi</p>
                            <p class="mt-1 text-xs leading-5 text-gray-500">Ukuran dan harga belum tersedia untuk ditampilkan.</p>
                        </div>
                    @endif

                    <div class="flex items-start gap-3 border-b border-gray-200 py-4" data-detail-availability="{{ $effectiveAvailability }}">
                        <span class="mt-2 h-2 w-2 shrink-0 rounded-full {{ $availability['dot'] }}" aria-hidden="true"></span>
                        <div>
                            <p class="text-sm font-semibold {{ $availability['text'] }}">{{ $availability['label'] }}</p>
                            @if ($availability['detail'] !== '' || $availabilityCheckedLabel)
                                <p class="mt-0.5 text-xs leading-5 text-gray-500">
                                    {{ $availability['detail'] }}
                                    @if ($availabilityCheckedLabel && $effectiveAvailability !== \App\Models\Product::AVAILABILITY_UNKNOWN)
                                        <span class="block">Pemeriksaan terakhir {{ $availabilityCheckedLabel }}.</span>
                                    @endif
                                </p>
                            @endif
                            {{-- CAT-GOOGLE-03: in-store availability and the store, as Google's local listings require on the product page. --}}
                            @if ($storeStatus)
                                <p class="mt-0.5 text-xs leading-5 text-gray-500" data-detail-store="{{ $storeStatus }}">
                                    {{ $storeStatus }} juga di <a href="{{ route('store.location') }}" class="-my-3.5 inline-block py-3.5 text-brand-black underline decoration-gray-300 underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">toko Qammaris Palu</a>
                                </p>
                            @endif
                        </div>
                    </div>

                    <div class="mt-5 space-y-3 md:mt-6">
                        @if ($offer && $effectiveAvailability === \App\Models\Product::AVAILABILITY_AVAILABLE)
                            <div class="flex items-end justify-between gap-4">
                                <div>
                                    <label for="quantity" class="block text-[11px] font-bold uppercase tracking-[0.18em] text-gray-600">Jumlah</label>
                                    <div class="quantity-stepper mt-2">
                                        <button type="button" data-quantity-change="-1" aria-label="Kurangi jumlah" class="flex h-11 w-11 items-center justify-center text-lg text-gray-500 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-brand-black">−</button>
                                        <input type="number" id="quantity" value="1" min="1" max="99" class="focus:ring-0" readonly>
                                        <button type="button" data-quantity-change="1" aria-label="Tambah jumlah" class="flex h-11 w-11 items-center justify-center text-lg text-brand-black hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-brand-black">+</button>
                                    </div>
                                </div>
                            </div>

                            <button type="button" data-add-to-cart data-variant-id="{{ $offer->id }}" data-cart-add-url="{{ route('cart.add') }}" data-phase="idle" aria-label="Tambah ke keranjang" class="cart-add-button">
                                <span data-cart-state="idle"><x-cart-bag-icon />Tambah ke keranjang</span>
                                <span data-cart-state="loading" hidden><svg class="cart-add-spinner h-5 w-5" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.5" opacity=".25" /><path d="M12 3a9 9 0 0 1 9 9" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" /></svg>Menambahkan…</span>
                                <span data-cart-state="added" hidden><svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6" /></svg>Ditambahkan</span>
                            </button>
                        @elseif ($effectiveAvailability === \App\Models\Product::AVAILABILITY_SOLD_OUT)
                            @if (\App\Support\RestockRequests::enabled())
                                @include('products._restock-request')
                            @elseif ($productInquiryUrl)
                                <a href="{{ $productInquiryUrl }}" target="_blank" rel="noopener noreferrer"
                                    class="flex min-h-14 w-full items-center justify-center bg-brand-black px-5 text-xs font-semibold uppercase tracking-[0.16em] text-white transition-colors hover:bg-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                                    Tanya restock via WhatsApp
                                </a>
                            @else
                                <button type="button" disabled class="flex min-h-14 w-full cursor-not-allowed items-center justify-center bg-gray-200 px-5 text-xs font-semibold uppercase tracking-[0.16em] text-gray-500">
                                    Kontak WhatsApp belum tersedia
                                </button>
                            @endif
                        @elseif (! $offer)
                            <button type="button" disabled class="flex min-h-14 w-full cursor-not-allowed items-center justify-center bg-gray-200 px-5 text-xs font-semibold uppercase tracking-[0.16em] text-gray-500">
                                Data produk belum lengkap
                            </button>
                        @endif

                        @if ($offer && $effectiveAvailability === \App\Models\Product::AVAILABILITY_AVAILABLE)
                            <a href="{{ route('cart.index') }}" class="flex min-h-14 w-full items-center justify-center border border-brand-black px-6 text-xs font-semibold uppercase tracking-widest text-brand-black hover:bg-gray-50 active:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">Lihat keranjang</a>
                        @elseif ($offer && $effectiveAvailability === \App\Models\Product::AVAILABILITY_UNKNOWN)
                            @if ($productInquiryUrl)
                                <a href="{{ $productInquiryUrl }}" class="flex min-h-14 w-full items-center justify-center border border-brand-black px-6 text-xs font-semibold uppercase tracking-widest text-brand-black hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">Tanyakan ketersediaan via WhatsApp</a>
                            @else
                                <p class="text-sm text-gray-500">Kontak WhatsApp belum tersedia.</p>
                            @endif
                        @endif
                        <p data-cart-feedback role="status" aria-live="polite" class="min-h-5 text-xs text-gray-500"></p>
                    </div>
                </section>
            </div>

            <div class="mt-10 grid gap-8 border-t border-gray-200 pt-8 md:mt-14 md:grid-cols-[minmax(0,1.25fr)_minmax(18rem,0.75fr)] md:gap-12 md:pt-10">
                <section aria-labelledby="description-title">
                    <h2 id="description-title" class="font-mayluxa text-2xl text-brand-black md:text-3xl">Deskripsi</h2>
                    @if ($descriptionText !== '')
                        <p class="mt-4 max-w-3xl whitespace-pre-line text-sm font-light leading-7 text-gray-600 md:text-base">{{ $descriptionText }}</p>
                    @else
                        <p class="mt-4 text-sm text-gray-500">Deskripsi sedang dilengkapi.</p>
                    @endif
                </section>

                <section aria-labelledby="notes-title">
                    <h2 id="notes-title" class="font-mayluxa text-2xl text-brand-black md:text-3xl">Fragrance notes</h2>
                    @if ($notes->isNotEmpty())
                        <dl class="mt-4 divide-y divide-gray-200 border-y border-gray-200">
                            @foreach ($notes as $label => $values)
                                <div class="grid grid-cols-[7rem_1fr] gap-3 py-3 text-sm">
                                    <dt class="font-semibold text-brand-black">{{ $label }}</dt>
                                    <dd class="leading-6 text-gray-600">{{ implode(', ', $values) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    @else
                        <p class="mt-4 text-sm text-gray-500">Informasi notes sedang dilengkapi.</p>
                    @endif
                </section>
            </div>
        </div>
    </section>

    @if ($relatedProducts->count() > 0)
        <section class="border-t border-gray-200 bg-[#F9F7F2] py-14 md:py-20" aria-labelledby="related-title">
            <div class="container mx-auto px-4 lg:px-12">
                <div class="mb-8 flex items-end justify-between gap-4 md:mb-10">
                    <div>
                        <h2 id="related-title" class="font-mayluxa text-3xl text-brand-black">Produk terkait</h2>
                    </div>
                    @if ($product->brand_id)
                        <a href="{{ route('products.index', ['brand' => [$product->brand_id]]) }}" class="hidden min-h-11 items-center text-xs font-semibold uppercase tracking-[0.16em] underline underline-offset-4 hover:text-brand-gold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black sm:inline-flex">Lihat semua</a>
                    @endif
                </div>

                <div class="grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-4 md:grid-cols-4 md:gap-6">
                    @foreach ($relatedProducts as $related)
                        @include('products._catalog-card', [
                            'product' => $related,
                            'detailUrl' => route('products.show', array_merge(['product' => $related->slug], $detailContext)),
                            'prioritizeImage' => false,
                            'headingLevel' => 3,
                            'showPrice' => true,
                        ])
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    @if ($offer && $effectiveAvailability === \App\Models\Product::AVAILABILITY_AVAILABLE)
        {{-- UI-AUDIT-03: on phones the add button follows the scroll in a bar fixed to the bottom, like the checkout
             total bar. It shows only while the page's own button is off screen and presses that same button. --}}
        <div data-sticky-cart hidden class="fixed inset-x-0 bottom-0 z-40 border-t border-gray-200 bg-white px-4 pb-[max(0.75rem,env(safe-area-inset-bottom))] pt-3 shadow-[0_-6px_16px_rgba(0,0,0,0.06)] lg:hidden">
            <p data-sticky-cart-error role="alert" hidden class="mx-auto mb-2 max-w-5xl text-xs text-red-700"></p>
            <div class="mx-auto flex max-w-5xl items-center gap-3">
                <div class="min-w-0 flex-1">
                    <p class="truncate text-xs text-gray-600">{{ $product->name }}</p>
                    <p class="text-lg font-semibold leading-6 tabular-nums text-brand-black">{{ format_rupiah($offer->price) }}</p>
                </div>
                <button type="button" data-sticky-cart-button class="flex min-h-12 shrink-0 items-center justify-center whitespace-nowrap bg-brand-black px-4 text-xs font-semibold uppercase tracking-wider text-white [touch-action:manipulation] active:bg-gray-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black disabled:cursor-wait disabled:bg-gray-700">Tambah ke keranjang</button>
            </div>
        </div>
    @endif
@endsection

@push('jsonld')
<script type="application/ld+json">
{!! json_encode($productJsonLd, $productJsonLdFlags) !!}
</script>
<script type="application/ld+json">
{!! json_encode($breadcrumbJsonLd, $productJsonLdFlags) !!}
</script>
@endpush
