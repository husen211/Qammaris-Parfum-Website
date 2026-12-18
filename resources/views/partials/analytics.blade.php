{{-- ANALYTICS-01: public pages in production only. Order links (orders.*) are excluded: their URLs carry private tokens. --}}
@if (app()->environment('production') && ! request()->routeIs('orders.*'))
    @php($cloudflareToken = (string) config('analytics.cloudflare_token'))
    @foreach (array_unique([(string) config('analytics.google_site_verification'), (string) config('analytics.google_merchant_verification')]) as $googleVerification)
        @if (preg_match('/^[A-Za-z0-9_-]{10,100}$/', $googleVerification))
            <meta name="google-site-verification" content="{{ $googleVerification }}">
        @endif
    @endforeach
    @if (preg_match('/^[A-Za-z0-9]{16,64}$/', $cloudflareToken))
        <script defer src="https://static.cloudflareinsights.com/beacon.min.js" data-cf-beacon='{"token": "{{ $cloudflareToken }}"}'></script>
    @endif
@endif
