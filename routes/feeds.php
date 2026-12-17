<?php

use App\Http\Controllers\Feeds\MetaCatalogFeedController;
use Illuminate\Support\Facades\Route;

// CAT-META-01: catalog feed for Meta Commerce Manager (WhatsApp Business catalog).
Route::get('/feeds/meta-catalog.csv', MetaCatalogFeedController::class)->name('feeds.meta-catalog');
