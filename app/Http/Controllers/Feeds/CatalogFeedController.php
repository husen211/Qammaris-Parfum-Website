<?php

namespace App\Http\Controllers\Feeds;

use App\Console\Commands\GenerateMetaCatalogFeed;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * Catalog files fetched on a schedule: the CSV for Meta Commerce Manager (WhatsApp Business catalog, CAT-META-01) and
 * the tab-delimited files for Google Merchant Center: products (CAT-GOOGLE-01) and in-store availability (CAT-GOOGLE-02). Public like the sitemap, without session or
 * cookies. Only serves the files the scheduler wrote (`qammaris:catalog-feed`, every 10 minutes); nothing is built in
 * the request.
 */
class CatalogFeedController extends Controller
{
    public function meta(): Response
    {
        return $this->serve(GenerateMetaCatalogFeed::PATH, 'text/csv; charset=UTF-8');
    }

    public function google(): Response
    {
        return $this->serve(GenerateMetaCatalogFeed::GOOGLE_PATH, 'text/tab-separated-values; charset=UTF-8');
    }

    public function googleLocal(): Response
    {
        return $this->serve(GenerateMetaCatalogFeed::GOOGLE_LOCAL_PATH, 'text/tab-separated-values; charset=UTF-8');
    }

    private function serve(string $path, string $type): Response
    {
        $disk = Storage::disk(GenerateMetaCatalogFeed::DISK);
        $contents = $disk->exists($path) ? $disk->get($path) : null;
        if (! is_string($contents) || $contents === '') {
            return response('Katalog sedang disiapkan.', 503, ['Retry-After' => '600', 'Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return response($contents, 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age=600',
            'Last-Modified' => gmdate('D, d M Y H:i:s', $disk->lastModified($path)).' GMT',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
