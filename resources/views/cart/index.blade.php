@extends('layouts.app')

@section('title', 'Keranjang - Qammaris Perfumes')
@section('robots', 'noindex,nofollow')

@section('content')
    <section class="min-h-screen bg-white pb-20 pt-28 md:pt-32" aria-labelledby="inquiry-title">
        <div class="container mx-auto px-4 lg:px-20">
            <header class="mx-auto mb-10 max-w-2xl text-center md:mb-14">
                <h1 id="inquiry-title" class="font-mayluxa text-4xl text-brand-black lg:text-5xl">Keranjang</h1>
                <p class="mx-auto mt-4 max-w-xl text-sm font-light leading-6 text-gray-500">
                    Periksa produk dan jumlah, lalu lengkapi data penerima saat checkout.
                </p>
            </header>

            @if (session('error'))
                <div class="mx-auto mb-8 max-w-4xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
                    {{ session('error') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="mx-auto mb-8 max-w-4xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
                    Periksa kembali keranjang sebelum melanjutkan.
                </div>
            @endif

            @if ($hasUnavailableItems)
                <div class="mx-auto max-w-2xl border border-amber-200 bg-amber-50 p-6 text-center md:p-8">
                    <h2 class="font-mayluxa text-2xl text-brand-black">Daftar perlu ditinjau</h2>
                    <p class="mt-3 text-sm leading-6 text-gray-600">
                        Satu atau lebih produk sudah tidak tayang atau pilihan ukurannya tidak lagi tersedia. Daftar lama tidak akan dikirim agar informasi yang diteruskan tidak keliru.
                    </p>
                    <div class="mt-6 flex flex-col justify-center gap-3 sm:flex-row">
                        <a href="{{ route('products.index') }}" class="inline-flex min-h-12 items-center justify-center bg-brand-black px-6 text-xs font-semibold uppercase tracking-widest text-white hover:bg-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                            Kembali ke katalog
                        </a>
                        <form action="{{ route('cart.clear') }}" method="POST">
                            @csrf
                            <button type="submit" class="min-h-12 w-full border border-brand-black px-6 text-xs font-semibold uppercase tracking-widest text-brand-black hover:bg-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                                Kosongkan keranjang lama
                            </button>
                        </form>
                    </div>
                </div>
            @elseif ($items !== [])
                <div class="grid items-start gap-10 lg:grid-cols-[minmax(0,1fr)_24rem] lg:gap-16">
                    <section class="min-w-0" aria-labelledby="inquiry-items-title">
                        <div class="flex items-end justify-between gap-4 border-b border-gray-200 pb-4">
                            <div>
                                <h2 id="inquiry-items-title" class="font-mayluxa text-2xl text-brand-black">Pilihan Anda</h2>
                            </div>
                            <span class="shrink-0 text-xs font-semibold uppercase tracking-widest text-gray-400">{{ count($items) }} produk</span>
                        </div>

                        <div class="divide-y divide-gray-200">
                            @foreach ($items as $item)
                                @php
                                    $availabilityClass = match ($item['effective_availability']) {
                                        \App\Models\Product::AVAILABILITY_AVAILABLE => 'text-emerald-700',
                                        \App\Models\Product::AVAILABILITY_SOLD_OUT => 'text-gray-500',
                                        default => 'text-amber-700',
                                    };
                                @endphp
                                {{-- UI-AUDIT-04: on phones a row is two lines: photo + details, then Hapus, total and quantity across the full width. --}}
                                <article class="grid grid-cols-[4.5rem_minmax(0,1fr)] gap-x-4 gap-y-2 py-5 sm:grid-cols-[6rem_minmax(0,1fr)_auto] sm:items-center sm:gap-y-0 sm:py-6" data-inquiry-row data-id="{{ $item['id'] }}" data-cart-update-url="{{ route('cart.update', $item['id']) }}" data-cart-remove-url="{{ route('cart.remove', $item['id']) }}">
                                    <a href="{{ $item['product_url'] }}" class="h-24 w-18 sm:row-span-2 sm:h-32 sm:w-24 overflow-hidden bg-[#FAF8F3] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                                        <img src="{{ $item['image'] }}" alt="{{ $item['product_name'] }}" width="96" height="128" loading="lazy" decoding="async" class="h-full w-full object-contain">
                                    </a>

                                    <div class="min-w-0">
                                        <p class="text-[11px] font-semibold uppercase tracking-widest text-gray-600">{{ $item['brand_name'] }}</p>
                                        <h3 class="mt-1 font-mayluxa text-xl leading-tight text-brand-black">
                                            <a href="{{ $item['product_url'] }}" class="hover:text-brand-gold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">{{ $item['product_name'] }}</a>
                                        </h3>
                                        <p class="mt-2 text-sm text-gray-500">{{ $item['volume'] }} ml · {{ $item['formatted_unit_price'] }} per item</p>
                                        @if (isset($stockShort[$item['id']]))
                                            <p class="mt-2 text-xs font-semibold text-red-700" data-stock-short>{{ $stockShort[$item['id']] === \App\Actions\Orders\CheckoutStock::SOLD_OUT ? 'Stok habis' : 'Stok tidak cukup' }}</p>
                                        @else
                                            <p class="mt-2 text-xs font-semibold {{ $availabilityClass }}">{{ $item['availability_label'] }}</p>
                                        @endif
                                    </div>

                                    <div class="col-span-2 flex flex-wrap items-center gap-x-3 gap-y-2 sm:contents">
                                        <button type="button" data-cart-remove aria-label="Hapus {{ $item['product_name'] }}"
                                            class="min-h-11 text-xs font-semibold uppercase tracking-widest text-gray-500 underline decoration-gray-300 underline-offset-4 hover:text-red-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black sm:col-start-2 sm:row-start-2 sm:mt-1 sm:justify-self-start">
                                            Hapus
                                        </button>

                                        <div class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-x-3 gap-y-2 sm:col-start-3 sm:row-span-2 sm:row-start-1 sm:flex-col sm:items-end sm:gap-4">
                                            <p class="whitespace-nowrap text-lg font-semibold tabular-nums text-brand-black">{{ $item['formatted_price'] }}</p>
                                            <div class="ml-auto sm:ml-0">
                                                <div class="quantity-stepper">
                                                    <button type="button" data-cart-quantity-change="-1" aria-label="Kurangi jumlah {{ $item['product_name'] }}" class="flex h-11 w-11 items-center justify-center text-lg text-gray-500 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-brand-black">−</button>
                                                    <input type="number" id="qty-{{ $item['id'] }}" value="{{ $item['quantity'] }}" min="1" max="99" aria-label="Jumlah {{ $item['product_name'] }}" class="focus:ring-0" readonly>
                                                    <button type="button" data-cart-quantity-change="1" aria-label="Tambah jumlah {{ $item['product_name'] }}" class="flex h-11 w-11 items-center justify-center text-lg text-brand-black hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-brand-black">+</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </article>
                            @endforeach
                        </div>

                        <p data-inquiry-feedback role="status" aria-live="polite" class="min-h-6 text-sm text-gray-600"></p>

                        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-t border-gray-200 pt-4 sm:mt-6 sm:pt-6">
                            <a href="{{ route('products.index') }}" class="inline-flex min-h-11 items-center text-xs font-semibold uppercase tracking-widest underline decoration-gray-300 underline-offset-4 hover:text-brand-gold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                                Tambah produk lain
                            </a>
                            <form action="{{ route('cart.clear') }}" method="POST" onsubmit="return confirm('Kosongkan seluruh keranjang?')">
                                @csrf
                                <button type="submit" aria-label="Kosongkan keranjang" class="min-h-11 text-xs font-semibold uppercase tracking-widest text-gray-500 hover:text-brand-black focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                                    Kosongkan
                                </button>
                            </form>
                        </div>
                    </section>

                    <aside class="border border-gray-200 bg-[#FAF8F3] p-6 lg:sticky lg:top-28 lg:p-8" aria-labelledby="inquiry-summary-title">
                        <h2 id="inquiry-summary-title" class="font-mayluxa text-2xl text-brand-black">Ringkasan pesanan</h2>

                        <div class="mt-6 border-y border-gray-200 py-5">
                            <div class="flex flex-wrap items-end justify-between gap-4">
                                <p class="text-[11px] font-semibold uppercase tracking-widest text-gray-600">Subtotal produk</p>
                                <p class="text-xl font-semibold tabular-nums whitespace-nowrap text-brand-black">{{ format_rupiah($estimateTotal) }}</p>
                            </div>
                        </div>

                        @if ($canCheckout)
                            <a href="{{ route('cart.checkout.show') }}" class="mt-6 flex min-h-14 w-full items-center justify-center bg-brand-black px-5 text-xs font-semibold uppercase tracking-[0.16em] text-white hover:bg-gray-800 active:bg-gray-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                                Lanjut ke checkout
                            </a>
                        @else
                            <button type="button" disabled class="mt-6 min-h-14 w-full bg-gray-200 px-5 text-sm text-gray-600">Checkout belum tersedia</button>
                            <p class="mt-3 text-sm leading-6 text-gray-600" role="status">{{ $stockShort !== [] ? 'Kurangi jumlah produk yang stoknya tidak cukup.' : ($whatsappAvailable ? 'Hapus produk Habis atau yang belum tersedia dari keranjang untuk melanjutkan.' : 'Kontak WhatsApp belum tersedia. Silakan coba lagi nanti.') }}</p>
                        @endif
                    </aside>
                </div>
            @else
                <div class="mx-auto flex max-w-xl flex-col items-center justify-center py-12 text-center md:py-20">
                    <div class="flex h-20 w-20 items-center justify-center border border-gray-200 text-gray-300"><x-cart-bag-icon class="h-8 w-8" /></div>
                    <h2 class="mt-6 font-mayluxa text-2xl text-brand-black">Keranjang masih kosong</h2>
                    <p class="mt-3 max-w-md text-sm font-light leading-6 text-gray-500">Temukan parfum pilihan Anda, lalu tambahkan ke keranjang.</p>
                    <a href="{{ route('products.index') }}" class="mt-8 inline-flex min-h-12 items-center justify-center bg-brand-black px-8 text-xs font-semibold uppercase tracking-widest text-white hover:bg-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black">
                        Lihat katalog
                    </a>
                </div>
            @endif
        </div>
    </section>
@endsection
