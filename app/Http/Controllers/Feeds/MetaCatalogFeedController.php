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

    public const REFUSED_KEY = 'meta-catalog-feed.refused';

    private const CACHE_SECONDS = 600;

    /** A refused build is not retried (or reported) more than once a minute, whoever keeps asking. */
    private const REFUSED_SECONDS = 60;

    public function __invoke(MetaCatalogFeed $feed): Response
    {
        if (cache()->has(self::REFUSED_KEY) && ! cache()->has(self::CACHE_KEY)) {
            return $this->refused();
        }
        try {
            $csv = cache()->remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $feed->csv());
        } catch (RuntimeException $error) {
            // No feed cached: a refused fetch leaves the WhatsApp catalog unchanged and a later fetch tries again.
            report($error);
            cache()->put(self::REFUSED_KEY, true, self::REFUSED_SECONDS);

            return $this->refused();
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'public, max-age='.self::CACHE_SECONDS,
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    private function refused(): Response
    {
        return response('Katalog sedang disiapkan.', 503, ['Retry-After' => '600', 'Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
