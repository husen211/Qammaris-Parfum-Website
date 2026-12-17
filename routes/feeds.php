<?php

use App\Http\Controllers\Feeds\MetaCatalogFeedController;
use Illuminate\Support\Facades\Route;

// CAT-META-01: catalog feed for Meta Commerce Manager (WhatsApp Business catalog).
// Meta fetches at most hourly; the limit only stops loops from rebuilding a refused feed.
Route::get('/feeds/meta-catalog.csv', MetaCatalogFeedController::class)->middleware('throttle:30,1')->name('feeds.meta-catalog');
