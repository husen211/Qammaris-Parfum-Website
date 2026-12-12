{{--
    UI-FIT-01: one branded page for 404, 419, 429, 500 and 503. Standalone on purpose: no navbar, menu or database
    lookup, so it still renders when the error came from the database. Customers go back to the catalog or the page
    they came from; staff in /admin go back to the admin (the login sends a signed-in account to its own start page).
--}}
@php
    $inAdmin = request()->is('admin', 'admin/*');
    $home = $inAdmin ? route('admin.login') : route('products.index');
    $homeLabel = $inAdmin ? 'Kembali ke admin' : 'Lihat katalog';
    // "Kembali" only to a page of this site; a referer from elsewhere (or none) falls back to $home.
    $previous = url()->previous();
    $sameSite = $previous !== url()->current() && parse_url($previous, PHP_URL_HOST) === request()->getHost();
    [$actionUrl, $actionLabel] = match ($action ?? 'home') {
        'back' => $sameSite ? [$previous, 'Kembali'] : [$home, $homeLabel],
        'reload' => [url()->current(), 'Muat ulang'],
        default => [$home, $homeLabel],
    };
@endphp
<!DOCTYPE html>
<html lang="id" class="h-full bg-white [color-scheme:light]">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ $title }} - Qammaris</title>
    <link rel="icon" type="image/jpeg" href="{{ asset('images/logofav-192.jpg') }}">
    @vite(['resources/css/app.css'])
</head>
<body class="flex min-h-full flex-col bg-white font-sans text-brand-black antialiased" data-error-page="{{ $code }}">
    <header class="border-b border-gray-200 px-4 py-4">
        <div class="mx-auto flex max-w-xl items-center">
            <a href="{{ $home }}" aria-label="{{ $inAdmin ? 'Qammaris Admin' : 'Qammaris Perfumes, ke katalog' }}" class="inline-flex min-h-11 min-w-11 items-center">
                <img src="{{ asset('images/logo-black-192.webp') }}" alt="Qammaris Perfumes" class="h-8 w-auto">
            </a>
        </div>
    </header>
    <main class="flex flex-1 items-start px-4 pb-16 pt-16 sm:items-center sm:pt-0">
        <section class="mx-auto w-full max-w-xl" aria-labelledby="error-title">
            <p class="text-sm tabular-nums text-gray-500">{{ $code }}</p>
            <h1 id="error-title" class="mt-2 font-mayluxa text-3xl text-brand-black sm:text-4xl">{{ $title }}</h1>
            <p class="mt-3 text-base leading-7 text-gray-600">{{ $message }}</p>
            <a href="{{ $actionUrl }}" data-error-action class="mt-8 inline-flex min-h-12 w-full items-center justify-center bg-brand-black px-6 text-xs font-semibold uppercase tracking-widest text-white [touch-action:manipulation] [-webkit-tap-highlight-color:transparent] hover:bg-gray-800 active:bg-gray-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-black sm:w-auto">{{ $actionLabel }}</a>
        </section>
    </main>
</body>
</html>
