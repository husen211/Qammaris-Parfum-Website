<?php

use App\Http\Controllers\Admin\AdminOnlineOrderV2Controller;
use App\Http\Controllers\Integrations\BiteshipWebhookController;
use App\Http\Controllers\Integrations\CustomerExportApiController;
use App\Http\Controllers\Integrations\OrderApiReadController;
use App\Http\Controllers\Integrations\OrderApiWriteController;
use App\Http\Controllers\Integrations\OwnerCatalogController;
use App\Http\Controllers\Integrations\OwnerCustomerController;
use App\Http\Controllers\Integrations\OwnerOrderController;
use App\Http\Controllers\Integrations\OwnerProductController;
use App\Http\Controllers\Integrations\ProductLinkApiController;
use App\Http\Controllers\Integrations\QammarisAppWebhookController;
use App\Http\Middleware\ActAsWebsiteOwner;
use App\Http\Middleware\AuthenticateOrderApi;
use App\Http\Middleware\IdempotentOwnerWrite;
use App\Http\Middleware\RawImageBody;
use App\Support\OwnerApi\OwnerApi;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

Route::post('/integrations/qammaris-app/webhook', QammarisAppWebhookController::class)
    ->middleware('throttle:120,1')->name('integrations.qammaris-app.webhook');

// ORD-14: Biteship order events; the secret path segment is the only credential Biteship offers.
Route::post('/integrations/biteship/webhook/{secret}', BiteshipWebhookController::class)
    ->where('secret', '[^/]{32,256}')->middleware('throttle:120,1')->name('integrations.biteship.webhook');

// Private Order API v1 (ORD-02e, contract r4.1 baseline). No sessions or cookies; every request is HMAC-signed.
Route::prefix('integrations/qammaris-app/orders/v1')->name('integrations.orders.')->middleware(AuthenticateOrderApi::class)->group(function () {
    Route::get('orders', [OrderApiReadController::class, 'index'])->name('index');
    Route::get('orders/{id}', [OrderApiReadController::class, 'show'])->name('show');
    Route::get('orders/{id}/jnt/qr', [OrderApiReadController::class, 'qr'])->name('jnt.qr.show');
    // WAIT-02: product page links for the App Daftar Tunggu (outside the frozen OpenAPI baseline).
    Route::get('product-links', ProductLinkApiController::class)->name('product-links');
    // MEMBER-02 step 5: one-off copy of old Website customers into the App; off unless QAMMARIS_ORDER_API_CUSTOMERS.
    Route::get('customers', CustomerExportApiController::class)->name('customers');

    Route::controller(OrderApiWriteController::class)->group(function () {
        Route::post('orders/{id}/claims', 'claim')->name('claims.store');
        Route::delete('orders/{id}/claims/{task}', 'release')->name('claims.release');
        Route::post('orders/{id}/preparation', 'preparation')->name('preparation');
        Route::post('orders/{id}/courier-requests', 'courier')->name('courier');
        Route::post('orders/{id}/jnt', 'jnt')->name('jnt');
        Route::put('orders/{id}/jnt/qr', 'qr')->name('jnt.qr.store');
        Route::post('orders/{id}/handover', 'handover')->name('handover');
        Route::post('orders/{id}/delivery', 'delivery')->name('delivery');
        Route::post('orders/{id}/issues', 'openIssue')->name('issues.store');
        Route::post('orders/{id}/issues/{issueId}/resolve', 'resolveIssue')->name('issues.resolve');
        Route::put('orders/{id}/costs/{expenseRef}', 'cost')->name('costs');
    });
});

// OWNER-API-01 (ADR-074): the Owner's own assistant, through Qammaris App. Signed like the Order API; `actor` in the signed
// URL names the App Owner, and every request runs as the Website's Super Admin. AuthenticateOrderApi counts the requests of
// this door; the admin pages' limits count per person, so here they would use up what the Owner can still do there.
Route::prefix(OwnerApi::PATH)->name('integrations.owner.')
    ->middleware([AuthenticateOrderApi::class, ActAsWebsiteOwner::class, SubstituteBindings::class, IdempotentOwnerWrite::class])
    ->withoutMiddleware(['throttle:10,1', 'throttle:20,1'])->group(function () {
        Route::controller(OwnerOrderController::class)->group(function () {
            Route::get('orders', 'index')->name('orders.index');
            Route::post('orders', 'store')->name('orders.store');
            Route::get('orders/{order}', 'show')->name('orders.show');
            // Asks Biteship and keeps the prices for a while, but changes nothing about the order.
            Route::post('orders/{order}/shipping-quotes', 'shippingQuotes')->withoutMiddleware(IdempotentOwnerWrite::class)->name('orders.shipping-quotes');
        });
        Route::get('areas', [AdminOnlineOrderV2Controller::class, 'areas'])->name('areas');
        require __DIR__.'/order-actions.php';

        Route::controller(OwnerProductController::class)->name('products.')->group(function () {
            Route::get('products', 'index')->name('index');
            Route::post('products', 'store')->name('store');
            Route::prefix('products/{product:id}')->where(['product' => '\d{1,18}', 'photo' => '\d{1,18}'])->group(function () {
                Route::get('/', 'show')->name('show');
                Route::patch('/', 'update')->name('update');
                Route::post('publish', 'publish')->name('publish');
                Route::post('archive', 'archive')->name('archive');
                Route::post('photos', 'addPhoto')->middleware(RawImageBody::class.':new_images[]')->name('photos.store');
                Route::post('photos/{photo}/primary', 'primaryPhoto')->name('photos.primary');
                Route::post('photos/{photo}/move', 'movePhoto')->name('photos.move');
                Route::delete('photos/{photo}', 'removePhoto')->name('photos.destroy');
            });
        });
        Route::controller(OwnerCatalogController::class)->group(function () {
            Route::get('catalog', 'index')->name('catalog');
            Route::post('brands', 'storeBrand')->name('brands.store');
            Route::patch('brands/{brand:id}', 'updateBrand')->where('brand', '\d{1,18}')->name('brands.update');
            Route::post('categories', 'storeCategory')->name('categories.store');
            Route::patch('categories/{category:id}', 'updateCategory')->where('category', '\d{1,18}')->name('categories.update');
            Route::post('app-products/sync', 'sync')->name('app-products.sync');
        });
        Route::controller(OwnerCustomerController::class)->prefix('customers')->name('customers.')->where(['customer' => '\d{1,18}', 'address' => '\d{1,18}'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{customer}', 'show')->name('show');
            Route::patch('{customer}', 'update')->name('update');
            Route::patch('{customer}/addresses/{address}', 'updateAddress')->name('addresses.update');
            Route::post('{customer}/addresses/{address}/archive', 'archiveAddress')->name('addresses.archive');
            Route::post('{customer}/anonymize', 'anonymize')->name('anonymize');
        });
    });
