@extends('layouts.app')

{{-- CAT-GOOGLE-01 (Owner 2026-12-18): the store's return rule, linked from the footer and from Google Merchant Center. --}}
@section('title', 'Retur & Garansi - Qammaris Perfumes')
@section('meta_description', 'Garansi 7 hari sejak pesanan diterima: sprayer macet, botol pecah, jus rusak, atau salah kirim dari kami diganti produk baru atau uang kembali penuh.')
@section('canonical_url', route('store.returns'))

@section('content')
<div class="bg-white pt-32 pb-20">
    <div class="mx-auto max-w-2xl px-5">
        <nav aria-label="Breadcrumb" class="mb-6 flex justify-center gap-2 text-[11px] uppercase tracking-widest text-gray-600">
            <a href="{{ route('home') }}" class="-my-3.5 py-3.5 hover:text-brand-black">Beranda</a>
            <span aria-hidden="true">/</span>
            <span class="font-semibold text-brand-black" aria-current="page">Retur &amp; Garansi</span>
        </nav>
        <h1 class="text-center font-mayluxa text-4xl leading-tight text-brand-black md:text-5xl">Retur &amp; Garansi</h1>
        <p class="mt-4 text-center text-lg font-light leading-relaxed text-gray-600">Garansi 7 hari sejak pesanan diterima. Produk baru atau uang kembali penuh.</p>

        <section class="mt-12 border-t border-gray-100 pt-8" aria-labelledby="returns-covered">
            <h2 id="returns-covered" class="font-mayluxa text-2xl text-brand-black">Yang kami tanggung</h2>
            <ul class="mt-4 list-disc space-y-2 pl-5 leading-relaxed text-gray-700 marker:text-brand-gold">
                <li>Sprayer macet atau tidak bisa ditekan</li>
                <li>Botol pecah atau retak</li>
                <li>Jus parfum rusak atau berjamur</li>
                <li>Salah produk, ukuran, atau jumlah dari kami</li>
            </ul>
        </section>

        <section class="mt-10 border-t border-gray-100 pt-8" aria-labelledby="returns-how">
            <h2 id="returns-how" class="font-mayluxa text-2xl text-brand-black">Cara klaim</h2>
            <ol class="mt-4 list-decimal space-y-2 pl-5 leading-relaxed text-gray-700 marker:text-brand-gold">
                <li>Chat WhatsApp kami paling lambat 7 hari sejak pesanan diterima.</li>
                <li>Kirim nomor pesanan atau foto struk, dan foto atau video kendalanya.</li>
                <li>Pilih produk baru yang sama atau uang kembali penuh.</li>
            </ol>
            <p class="mt-6 leading-relaxed text-gray-700">Ongkir pengembalian dan pengiriman produk baru kami tanggung. Belanja di toko? Bawa produk dan struknya ke <a href="{{ route('store.location') }}" class="text-brand-black underline underline-offset-4 hover:text-brand-gold">toko kami</a>.</p>
            @if($storeInfo->whatsapp_link !== '')
                <a href="{{ $storeInfo->whatsapp_link }}" target="_blank" rel="noopener noreferrer" class="mt-8 inline-flex min-h-12 items-center justify-center gap-2 bg-brand-black px-8 text-xs font-semibold uppercase tracking-widest text-white [touch-action:manipulation] hover:bg-gray-800 active:bg-gray-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black" aria-label="Chat WhatsApp (tab baru)"><x-icon name="whatsapp" /> Chat WhatsApp</a>
            @endif
        </section>
    </div>
</div>
@endsection
