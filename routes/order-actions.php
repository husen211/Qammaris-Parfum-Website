<?php

use App\Http\Controllers\Admin\AdminOnlineOrderV2Controller;
use App\Http\Middleware\IdempotentOwnerWrite;
use App\Http\Middleware\RawImageBody;
use Illuminate\Support\Facades\Route;

/*
 * Every change to an online order after it was made: a V2 domain operation that names the revision it was decided on.
 * Loaded twice, by routes/web.php for the admin pages and by routes/integrations.php for the Owner's assistant
 * (OWNER-API-01), so a new action reaches both at once.
 *
 * Without IdempotentOwnerWrite: operations that reserve first, then call Biteship or Qammaris App, then finish. They may
 * not sit inside one transaction, and their own reservation already stops a second effect.
 */
Route::prefix('orders/{order}/v2')->name('orders.v2.')->where(['adjustment' => '\d{1,18}', 'changeRequest' => '\d{1,18}'])->controller(AdminOnlineOrderV2Controller::class)->group(function () {
    Route::patch('details', 'updateDetails')->name('details');
    // MEMBER-03: who ordered, apart from the recipient.
    Route::post('buyer', 'updateBuyer')->name('buyer');
    Route::post('confirm-website', 'confirmWebsite')->name('confirm-website');
    Route::post('customer-link', 'regenerateCustomerLink')->name('customer-link');
    Route::post('payments', 'recordPayment')->name('payments');
    Route::post('preparation', 'startPreparation')->name('preparation');
    Route::post('pack', 'pack')->name('pack');
    Route::post('courier-responsibility', 'courierResponsibility')->name('courier-responsibility');
    Route::post('courier', 'courier')->name('courier');
    Route::post('jnt', 'jnt')->name('jnt');
    Route::post('courier-cost', 'updateCourierCost')->name('courier-cost');
    // ORD-14: instant courier through Biteship (book, re-read status, cancel before pickup).
    Route::post('biteship', 'bookBiteship')->middleware('throttle:10,1')->withoutMiddleware(IdempotentOwnerWrite::class)->name('biteship.book');
    Route::post('biteship/refresh', 'refreshBiteship')->middleware('throttle:20,1')->withoutMiddleware(IdempotentOwnerWrite::class)->name('biteship.refresh');
    Route::post('biteship/cancel', 'cancelBiteship')->middleware('throttle:10,1')->withoutMiddleware(IdempotentOwnerWrite::class)->name('biteship.cancel');
    // ORD-03: optional J&T QR (private file) and the customer-charged shipping fee.
    Route::post('jnt/qr', 'jntQr')->middleware(RawImageBody::class.':qr')->name('jnt.qr');
    Route::post('shipping', 'shipping')->name('shipping');
    // ORD-26: one of the Biteship prices shown to staff becomes the ongkir.
    Route::post('shipping/quote', 'useShippingQuote')->name('shipping.quote');
    Route::post('handover', 'handover')->name('handover');
    Route::post('delivery', 'delivery')->name('delivery');
    Route::post('issues', 'openIssue')->name('issues');
    Route::post('issues/{issue}/resolve', 'resolveIssue')->name('issues.resolve');
    Route::post('claims/{task}/release', 'releaseClaim')->whereIn('task', ['preparation', 'courier_booking', 'handover'])
        ->middleware('can:orders.owner')->name('claims.release');
    Route::post('keep/{action}', 'keep')->whereIn('action', ['start', 'stock', 'extend', 'release'])->name('keep');
    Route::post('cancel', 'cancel')->name('cancel');
    Route::post('customer', 'linkCustomer')->name('customer');
    Route::post('customer/address', 'saveAddress')->name('customer.address');
    Route::post('customer/address/use', 'useAddress')->name('customer.address.use');
    // MEMBER-02 step 4: a member's App points and vouchers on an order (the App keeps the ledger).
    Route::post('member-redemption', 'applyMemberRedemption')->middleware('throttle:20,1')->withoutMiddleware(IdempotentOwnerWrite::class)->name('member-redemption');
    Route::post('member-redemption/release', 'releaseMemberRedemption')->middleware('throttle:20,1')->withoutMiddleware(IdempotentOwnerWrite::class)->name('member-redemption.release');
    Route::post('adjustments', 'requestAdjustment')->name('adjustments');
    Route::post('adjustments/{adjustment}/{decision}', 'decideAdjustment')->whereIn('decision', ['approve', 'reject'])
        ->middleware('can:orders.approve-adjustment')->name('adjustments.decide');
    // ORD-27: staff change products and delivery after the order was made.
    Route::post('ubah', 'change')->name('change');
    Route::post('kelebihan-bayar', 'returnOverpayment')->name('overpayment');
    Route::post('change-requests/{changeRequest}/{decision}', 'decideChange')->whereIn('decision', ['approve', 'reject'])->name('change-requests.decide');
});
// Super Admin money panel; also reconciles ORD-01 orders, so it is not V2-only.
Route::prefix('orders/{order}/money')->name('orders.money.')->where(['entry' => '\d{1,18}'])->controller(AdminOnlineOrderV2Controller::class)->middleware('can:orders.refund')->group(function () {
    Route::post('refund-decision', 'decideRefund')->name('refund-decision');
    Route::post('refunds', 'recordRefund')->name('refunds');
    Route::post('ledger/{entry}/reverse', 'reverseEntry')->name('reverse');
    Route::post('reconcile', 'reconcile')->name('reconcile');
});
