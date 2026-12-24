<?php

use App\Http\Controllers\Admin\AdminOnlineOrderV2Controller;
use App\Http\Controllers\Integrations\BiteshipWebhookController;
use App\Http\Controllers\Integrations\CustomerExportApiController;
use App\Http\Controllers\Integrations\OrderApiReadController;
use App\Http\Controllers\Integrations\OrderApiWriteController;
use App\Http\Controllers\Integrations\OwnerOrderController;
use App\Http\Controllers\Integrations\ProductLinkApiController;
use App\Http\Controllers\Integrations\QammarisAppWebhookController;
use App\Http\Middleware\ActAsWebsiteOwner;
use App\Http\Middleware\AuthenticateOrderApi;
use App\Http\Middleware\IdempotentOwnerWrite;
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
// URL names the App Owner, and every request runs as the Website's Super Admin.
Route::prefix(OwnerApi::PATH)->name('integrations.owner.')
    ->middleware([AuthenticateOrderApi::class, ActAsWebsiteOwner::class, SubstituteBindings::class, IdempotentOwnerWrite::class])->group(function () {
        Route::controller(OwnerOrderController::class)->group(function () {
            Route::get('orders', 'index')->name('orders.index');
            Route::post('orders', 'store')->name('orders.store');
            Route::get('orders/{order}', 'show')->name('orders.show');
            // Asks Biteship and keeps the prices for a while, but changes nothing about the order.
            Route::post('orders/{order}/shipping-quotes', 'shippingQuotes')->withoutMiddleware(IdempotentOwnerWrite::class)->name('orders.shipping-quotes');
        });
        Route::get('areas', [AdminOnlineOrderV2Controller::class, 'areas'])->name('areas');
        require __DIR__.'/order-actions.php';
    });
