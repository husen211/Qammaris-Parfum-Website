<?php

namespace App\Http\Controllers\Feeds;

use App\Console\Commands\GenerateMetaCatalogFeed;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * CAT-META-01: the catalog CSV that Meta Commerce Manager fetches on a schedule (at most hourly) for the WhatsApp
 * Business catalog. Public like the sitemap, without session or cookies. Only serves the file the scheduler wrote
 * (`qammaris:catalog-feed`, every 10 minutes); nothing is built in the request.
 */
class MetaCatalogFeedController extends Controller
{
    public function __invoke(): Response
    {
        $disk = Storage::disk(GenerateMetaCatalogFeed::DISK);
        $csv = $disk->exists(GenerateMetaCatalogFeed::PATH) ? $disk->get(GenerateMetaCatalogFeed::PATH) : null;
        if (! is_string($csv) || $csv === '') {
            return response('Katalog sedang disiapkan.', 503, ['Retry-After' => '600', 'Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'public, max-age=600',
            'Last-Modified' => gmdate('D, d M Y H:i:s', $disk->lastModified(GenerateMetaCatalogFeed::PATH)).' GMT',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
