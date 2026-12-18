<?php

use App\Http\Controllers\Feeds\CatalogFeedController;
use Illuminate\Support\Facades\Route;

// CAT-META-01: catalog feed for Meta Commerce Manager (WhatsApp Business catalog).
Route::get('/feeds/meta-catalog.csv', [CatalogFeedController::class, 'meta'])->name('feeds.meta-catalog');
// CAT-GOOGLE-01: the same products for Google Merchant Center (free listings), tab-delimited.
Route::get('/feeds/google-merchant.txt', [CatalogFeedController::class, 'google'])->name('feeds.google-merchant');
// CAT-GOOGLE-02: in-store availability of the same products for free local listings (Google Maps).
Route::get('/feeds/google-local-inventory.txt', [CatalogFeedController::class, 'googleLocal'])->name('feeds.google-local-inventory');
// CAT-GOOGLE-02: public certificate of the server-made Merchant API key (the private key never leaves the server).
Route::get('/feeds/google-merchant-certificate.pem', [CatalogFeedController::class, 'googleMerchantCertificate'])->name('feeds.google-merchant-certificate');
