<?php

use App\Exceptions\OnlineOrderRejected;
use App\Exceptions\OrderApi\OrderApiException;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\BlogAutomationAccess;
use App\Http\Middleware\BlogAutomationEnabled;
use App\Http\Middleware\FragranceBrowser;
use App\Http\Middleware\KeepCartBackup;
use App\Http\Middleware\NoIndexOutsideProduction;
use App\Http\Middleware\RedirectWwwToCanonicalHost;
use App\Support\AdminHome;
use App\Support\BlogAutomationErrors;
use App\Support\CartBackup;
use App\Support\OrderApi\OrderApiResponse;
use App\Support\OwnerApi\OwnerApi;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware([])->group(__DIR__.'/../routes/sitemap.php');
            Route::middleware([])->group(__DIR__.'/../routes/feeds.php');
            Route::middleware([])->group(__DIR__.'/../routes/integrations.php');
            Route::middleware([])->group(__DIR__.'/../routes/admin-pwa.php');
            Route::middleware([])->group(__DIR__.'/../routes/public-pwa.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToPriorityList(ThrottleRequests::class, FragranceBrowser::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, BlogAutomationEnabled::class);
        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'blog.automation.enabled' => BlogAutomationEnabled::class,
            'blog.automation.access' => BlogAutomationAccess::class,
        ]);
        $middleware->prepend(RedirectWwwToCanonicalHost::class);
        $middleware->append(NoIndexOutsideProduction::class);
        // UI-FIT-01: the cart comes back from its backup cookie when the session expired.
        $middleware->web(append: [KeepCartBackup::class]);
        // Keep the installed admin app inside its scope: admin pages send guests to /admin/login (ORD-02b).
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin', 'admin/*') ? route('admin.login') : route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => $request->is('admin', 'admin/*') ? AdminHome::url($request->user()) : route('home'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Expected order rejections are answered to the caller, not written to the error log.
        $exceptions->dontReport([OnlineOrderRejected::class, OrderApiException::class]);
        // OWNER-API-01: so is what the catalog refuses the Owner's assistant.
        $exceptions->dontReportWhen(fn (Throwable $error) => $error instanceof DomainException && app()->bound('request') && OwnerApi::handles(request()));
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/automation/v1*') || $request->expectsJson());
        // UI-FIT-01: "Pesan" on a checkout left open past the session (419) goes back to the checkout with what was
        // typed, instead of the 419 page; the cart is there again from its backup cookie (KeepCartBackup).
        $exceptions->render(function (HttpException $error, Request $request) {
            if ($error->getStatusCode() !== 419 || ! $request->isMethod('POST') || ! $request->routeIs('cart.checkout') || $request->expectsJson()) {
                return null;
            }
            $hasCart = ($request->hasSession() && $request->session()->get('cart', []) !== []) || CartBackup::stored($request) !== [];
            // Typed data is kept only for a post from this site's own page, so another site cannot fill the checkout.
            $origin = $request->headers->get('Origin');
            $ownPage = $request->headers->get('Sec-Fetch-Site') === 'same-origin'
                || ($origin !== null && parse_url($origin, PHP_URL_HOST) === $request->getHost());
            $redirect = redirect()->route($hasCart ? 'cart.checkout.show' : 'cart.index');
            if ($ownPage) {
                $redirect->withInput($request->except(['_token', 'checkout_quote', 'checkout_key']));
            }

            return $redirect
                ->with('error', $hasCart ? 'Sesi habis. Periksa pesanan, lalu tekan lagi.' : 'Sesi habis dan keranjang kosong. Pilih produk lagi.')
                ->header('Cache-Control', 'no-store, private');
        });
        // Order API v1 (ORD-02e) with the Owner API, and the Journal automation API, answer with their own error envelope.
        $exceptions->render(function (Throwable $error, Request $request) {
            if (OrderApiResponse::handles($request)) {
                return OrderApiResponse::fromThrowable($request, $error);
            }

            return BlogAutomationErrors::render($error, $request);
        });
        $exceptions->report(function (Throwable $error) {
            // OPS-DEPLOY-01: artisan has no request; asking for one here used to hide the real error behind
            // "Class \"request\" does not exist".
            if (app()->bound('request') && request()->is('api/automation/v1*')) {
                Log::error('blog.automation_failed', ['exception' => $error::class, 'code' => (string) $error->getCode()]);

                return false;
            }
        });
    })->create();
