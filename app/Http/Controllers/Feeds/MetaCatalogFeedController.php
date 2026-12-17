<?php

namespace App\Http\Controllers\Feeds;

use App\Http\Controllers\Controller;
use App\Support\MetaCatalogFeed;
use Illuminate\Http\Response;
use RuntimeException;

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
        try {
            $csv = cache()->remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $feed->csv());
        } catch (RuntimeException $error) {
            // Nothing cached: a refused fetch leaves the WhatsApp catalog unchanged and the next fetch tries again.
            report($error);

            return response('Katalog sedang disiapkan.', 503, ['Retry-After' => '600', 'Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'public, max-age='.self::CACHE_SECONDS,
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
