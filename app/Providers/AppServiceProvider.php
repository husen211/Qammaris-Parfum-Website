<?php

namespace App\Providers;

use App\Models\StoreInfo;
use App\Support\CatalogCollection;
use App\Support\RetryingMySqlConnector;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('db.connector.mysql', RetryingMySqlConnector::class);
    }

    public function boot(): void
    {
        // DB-LAZY-01: a relation read on each model of a list (N+1 queries) fails loudly in local and tests only;
        // production and staging are unchanged.
        Model::preventLazyLoading($this->app->environment(['local', 'testing']));
        // ORD-04: guest checkout creates orders; a few honest retries per minute, no bulk creation from one client.
        RateLimiter::for('website-checkout', fn (Request $request) => [
            Limit::perMinute(6)->by('checkout-min|'.$request->ip()),
            Limit::perHour(30)->by('checkout-hour|'.$request->ip()),
        ]);
        // ORD-13: each price check and area search is a paid Biteship request; a customer needs a handful.
        RateLimiter::for('shipping-quote', fn (Request $request) => [
            Limit::perMinute(30)->by('shipping-quote-min|'.$request->ip()),
            Limit::perHour(300)->by('shipping-quote-hour|'.$request->ip()),
        ]);
        RateLimiter::for('shipping-area', fn (Request $request) => [
            Limit::perMinute(30)->by('shipping-area-min|'.$request->ip()),
            Limit::perHour(300)->by('shipping-area-hour|'.$request->ip()),
        ]);
        // MEMBER-03: a code for points at the checkout, and the question whether it came in, which the page repeats every few
        // seconds. Several customers can share one mobile IP, so one checkout also has its own smaller share.
        $checkoutToken = fn (Request $request): string => is_string($token = $request->input('token')) ? $token : '';
        RateLimiter::for('checkout-member', fn (Request $request) => [
            Limit::perMinute(30)->by('checkout-member-min|'.$request->ip()),
            Limit::perHour(300)->by('checkout-member-hour|'.$request->ip()),
            Limit::perMinute(12)->by('checkout-member-token|'.$checkoutToken($request)),
        ]);
        RateLimiter::for('checkout-member-status', fn (Request $request) => [
            Limit::perMinute(240)->by('checkout-member-status-min|'.$request->ip()),
            Limit::perMinute(40)->by('checkout-member-status-token|'.$checkoutToken($request)),
        ]);
        // The form as it is typed, at most once a second.
        RateLimiter::for('checkout-member-keep', fn (Request $request) => [
            Limit::perMinute(240)->by('checkout-member-keep-min|'.$request->ip()),
            Limit::perMinute(80)->by('checkout-member-keep-token|'.$checkoutToken($request)),
        ]);
        // ORD-33: staff "Daerah pengiriman" search, per signed-in user (only the local kelurahan table is read).
        RateLimiter::for('staff-area', fn (Request $request) => Limit::perMinute(60)->by('staff-area|'.($request->user()?->id ?? $request->ip())));
        // Card #209: a guest pastes a Sharelok into the pin map; each unread link is one request to Google.
        RateLimiter::for('pin-read', fn (Request $request) => [
            Limit::perMinute(10)->by('pin-read-min|'.$request->ip()),
            Limit::perHour(60)->by('pin-read-hour|'.$request->ip()),
        ]);
        // WAIT-01: a customer asks for a few products at most; each request becomes an App waitlist entry.
        RateLimiter::for('restock-request', fn (Request $request) => [
            Limit::perMinute(5)->by('restock-min|'.$request->ip()),
            Limit::perHour(20)->by('restock-hour|'.$request->ip()),
        ]);

        foreach (['fragrance-submit' => 10, 'fragrance-feedback' => 20] as $name => $limit) {
            RateLimiter::for($name, fn ($request) => [Limit::perMinute($limit)->by($name.':browser:'.$request->attributes->get('preference_browser_hash')), Limit::perMinute($limit * 3)->by($name.':ip:'.hash('sha256', $request->ip()))]);
        }
        RateLimiter::for('blog-automation', fn ($request) => Limit::perMinute(60)->by('blog-actor:'.$request->user()->id));
        RateLimiter::for('blog-automation-media', fn ($request) => Limit::perMinute(10)->by('blog-media-actor:'.$request->user()->id));
        // SEO-03: footer links to the permanent collection and brand pages (brand availability cached for an hour).
        view()->composer('components.footer', function ($view) {
            try {
                $available = Schema::hasTable('brands');
            } catch (\Throwable $e) {
                $available = false;
            }

            $view->with('footerCollections', $available ? CatalogCollection::links() : collect());
        });

        if ($this->app->runningInConsole() && ! $this->app->runningUnitTests()) {
            return;
        }

        try {
            if (! Schema::hasTable('store_info')) {
                $this->shareFallbackStoreData();

                return;
            }
        } catch (\Throwable $e) {
            $this->shareFallbackStoreData();

            return;
        }

        $storeInfo = cache()->remember('store_info', 3600, function () {
            return StoreInfo::first() ?? new StoreInfo;
        });

        view()->share('storeInfo', $storeInfo);
    }

    private function shareFallbackStoreData(): void
    {
        view()->share('storeInfo', new StoreInfo);
    }
}
