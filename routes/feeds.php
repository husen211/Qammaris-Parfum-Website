<?php

use App\Http\Controllers\Feeds\CatalogFeedController;
use Illuminate\Support\Facades\Route;

// CAT-META-01: catalog feed for Meta Commerce Manager (WhatsApp Business catalog).
Route::get('/feeds/meta-catalog.csv', [CatalogFeedController::class, 'meta'])->name('feeds.meta-catalog');
// CAT-GOOGLE-01: the same products for Google Merchant Center (free listings), tab-delimited.
Route::get('/feeds/google-merchant.txt', [CatalogFeedController::class, 'google'])->name('feeds.google-merchant');
