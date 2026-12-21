@php
    $offer = $product->activeOffer;
    $imageUrl = $product->primaryImage?->image_url ?? asset('images/product-placeholder.svg');
    $hasImage = $product->primaryImage !== null && !str_ends_with($imageUrl, 'product-placeholder.svg');
    $availability = $product->effective_availability;
@endphp

<article class="catalog-card" data-product-card data-effective-availability="{{ $availability }}">
    <a href="{{ $detailUrl }}" data-catalog-product="{{ $product->id }}" class="catalog-card__link" aria-label="Lihat detail {{ $product->name }}">
        <div class="catalog-media" data-catalog-media>
            <img src="{{ $imageUrl }}"
                alt="{{ $hasImage ? $product->name : 'Foto '.$product->name.' sedang dilengkapi' }}"
                width="480" height="480"
                @if ($prioritizeImage) fetchpriority="high" @else loading="lazy" @endif
                decoding="async" class="catalog-media__image"
                @if ($hasImage) data-catalog-image @endif
                data-fallback-src="{{ asset('images/product-placeholder.svg') }}">
            {{-- SEO-01: the placeholder text exists in the HTML only when the card has no photo; a failed load adds it. --}}
            <span class="catalog-media__fallback" data-image-fallback @if ($hasImage) hidden @endif>{{ $hasImage ? '' : 'Foto sedang dilengkapi' }}</span>
            {{-- CAT-SOLDOUT-01: the status line below already says it for screen readers. --}}
            @if ($availability === \App\Models\Product::AVAILABILITY_SOLD_OUT)
                <span class="catalog-media__sold-out" aria-hidden="true">Habis</span>
            @endif
        </div>
        <div class="catalog-card__details">
            <div class="catalog-card__brand-row">
                <p class="catalog-card__brand">{{ $product->brand?->name ?? 'Brand belum diisi' }}</p>
                @if ($product->is_best_seller)
                    <span class="catalog-card__badge">Terlaris</span>
                @endif
            </div>
            @if (($headingLevel ?? 2) === 3)
                <h3 class="catalog-card__name">{{ $product->name }}</h3>
            @else
                <h2 class="catalog-card__name">{{ $product->name }}</h2>
            @endif
            <div class="catalog-card__offer">
                @if ($offer)
                    <p class="catalog-card__size">{{ $offer->volume }} ml</p>
                    @if ($showPrice ?? true)
                        <p class="catalog-card__price">
                            <span>{{ format_rupiah($offer->price) }}</span>
                            @if ($product->compare_at_price && $product->compare_at_price > $offer->price)
                                <s class="catalog-card__compare"><span class="sr-only">Harga sebelumnya </span>{{ format_rupiah($product->compare_at_price) }}</s>
                            @endif
                        </p>
                    @endif
                @else
                    <p class="catalog-card__size">Data sedang dilengkapi</p>
                @endif
            </div>
            <p class="catalog-card__availability" data-status="{{ $availability }}">
                <span class="catalog-card__dot" aria-hidden="true"></span>
                <span>{{ \App\Support\CatalogAvailability::label($product) }}</span>
            </p>
        </div>
    </a>
</article>
