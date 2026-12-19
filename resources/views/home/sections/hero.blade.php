<section class="relative h-screen min-h-[680px] w-full overflow-hidden bg-black">

    <div class="absolute inset-0 z-0 grid grid-cols-1 md:grid-cols-3">
        <div class="relative overflow-hidden hidden md:block">
            <video class="w-full h-full object-cover brightness-80 hover:brightness-100 transition duration-700" muted loop playsinline preload="none" aria-hidden="true"
                poster="{{ asset('images/hero/hero-1-poster.webp') }}" data-hero-video data-src="{{ asset('images/hero/hero-1.mp4') }}"></video>
            <div class="absolute inset-0 bg-gradient-to-b from-black/40 to-black/60"></div>
        </div>
        <div class="relative overflow-hidden">
            <video class="w-full h-full object-cover brightness-80 hover:brightness-100 transition duration-700 md:hidden" muted loop playsinline preload="none" aria-hidden="true"
                poster="{{ asset('images/hero/hero-mobile-poster.webp') }}" data-hero-video data-src="{{ asset('images/hero/hero-mobile.mp4') }}"></video>
            <video class="w-full h-full object-cover brightness-80 hover:brightness-100 transition duration-700 hidden md:block" muted loop playsinline preload="none" aria-hidden="true"
                poster="{{ asset('images/hero/hero-2-poster.webp') }}" data-hero-video data-src="{{ asset('images/hero/hero-2.mp4') }}"></video>
            <div class="absolute inset-0 bg-gradient-to-b from-black/40 to-black/60"></div>
        </div>
        <div class="relative overflow-hidden hidden md:block">
            <video class="w-full h-full object-cover brightness-75 hover:brightness-100 transition duration-700" muted loop playsinline preload="none" aria-hidden="true"
                poster="{{ asset('images/hero/hero-3-poster.webp') }}" data-hero-video data-src="{{ asset('images/hero/hero-3.mp4') }}"></video>
            <div class="absolute inset-0 bg-gradient-to-b from-black/40 to-black/60"></div>
        </div>

        <div class="absolute inset-y-0 left-1/3 w-px bg-white/10 hidden md:block"></div>
        <div class="absolute inset-y-0 left-2/3 w-px bg-white/10 hidden md:block"></div>
        <div class="absolute inset-0 bg-gradient-to-b from-black/50 via-black/35 to-black/60"></div>
    </div>

    <div class="relative z-10 h-full flex items-center justify-center">
        <div class="text-center px-6 space-y-4">
            <p class="text-xs md:text-sm tracking-[0.4em] uppercase text-white/70">Redefining Middle East Scents</p>
            {{-- SEO-02 (Owner 2026-10-25): the heading names what the store is and where; the tagline stays above it. --}}
            <h1 class="mx-auto max-w-4xl font-mayluxa text-3xl md:text-4xl lg:text-5xl text-white leading-tight drop-shadow-xl">
                Toko Parfum Timur Tengah dan Lokal Terlengkap di Kota Palu
            </h1>
            <div class="flex justify-center">
                <a href="{{ route('products.index') }}"
                    class="px-7 py-3 border border-white/70 text-white text-xs md:text-sm font-semibold uppercase tracking-[0.18em] hover:bg-white hover:text-brand-black transition-colors duration-300">
                    Lihat Koleksi Parfum
                </a>
            </div>
        </div>
    </div>
</section>

<section class="bg-white py-20 md:py-28">
    <div class="container mx-auto px-6 text-center space-y-6 md:space-y-8">
        <div class="flex justify-center">
            <img src="{{ asset('images/logo-black-192.webp') }}" alt="Qammaris Perfumes" width="80" height="80" loading="lazy" decoding="async" class="w-16 md:w-20 h-auto">
        </div>
        <div class="space-y-3">
            <h2 class="font-mayluxa text-2xl md:text-3xl tracking-[0.3em] uppercase text-brand-black">About Qammaris</h2>
            <div class="flex justify-center">
                <span class="block w-16 h-[2px] bg-brand-gold"></span>
            </div>
            <p class="text-gray-500 text-base md:text-lg">Born in Palu, Curated for the World.</p>
        </div>
        <p class="text-gray-500 max-w-3xl mx-auto leading-relaxed text-sm md:text-base">
            Qammaris Perfumes lahir dari kecintaan pada aroma Timur Tengah dan keinginan menghadirkan pengalaman coba langsung di Palu. Kami mengkurasi setiap parfum dengan teliti agar Anda dapat menemukan karakter aroma yang paling sesuai, tanpa harus menebak.
        </p>
        <div class="flex flex-wrap justify-center gap-x-8 gap-y-4 pt-2">
            <a href="{{ route('store.about') }}" class="inline-flex min-h-11 items-center text-brand-gold-ink font-semibold underline decoration-brand-gold/70 decoration-1 underline-offset-8 hover:text-brand-black transition-colors duration-200">
                Kenali Qammaris
            </a>
            <a href="{{ route('store.location') }}" class="inline-flex min-h-11 items-center text-brand-gold-ink font-semibold underline decoration-brand-gold/70 decoration-1 underline-offset-8 hover:text-brand-black transition-colors duration-200">
                Kunjungi toko di Palu
            </a>
        </div>
    </div>
</section>
