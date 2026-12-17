<?php

namespace App\Http\Controllers\Feeds;

use App\Http\Controllers\Controller;
use App\Support\MetaCatalogFeed;
use Illuminate\Http\Response;

/**
 * CAT-META-01: the catalog CSV that Meta Commerce Manager fetches on a schedule (at most hourly) for the WhatsApp
 * Business catalog. Public like the sitemap, without session or cookies; built at most every 10 minutes.
 */
class MetaCatalogFeedController extends Controller
{
    public const CACHE_KEY = 'meta-catalog-feed.csv';

    private const CACHE_SECONDS = 600;

    public function __invoke(MetaCatalogFeed $feed): Response
    {
        $csv = cache()->remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $feed->csv());

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'public, max-age='.self::CACHE_SECONDS,
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
