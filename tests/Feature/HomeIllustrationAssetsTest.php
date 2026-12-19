<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeIllustrationAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_homepage_illustrations_resolve_to_valid_release_assets(): void
    {
        $this->withoutVite();
        $response = $this->get('/')->assertOk();
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $images = (new DOMXPath($document))->query('//img[starts-with(@alt, "Ilustrasi")]');

        // UI-AUDIT-03: the three step drawings left the home page; only the Tes Parfum drawing remains.
        $this->assertCount(1, $images);
        foreach ($images as $image) {
            $path = parse_url($image->getAttribute('src'), PHP_URL_PATH);
            $this->assertStringStartsWith('/images/illustrations/', $path);
            $file = public_path(ltrim($path, '/'));
            $this->assertFileExists($file);
            $dimensions = getimagesize($file);
            $this->assertSame(IMAGETYPE_WEBP, $dimensions[2]);
            $this->assertSame((string) $dimensions[0], $image->getAttribute('width'));
            $this->assertSame((string) $dimensions[1], $image->getAttribute('height'));
        }
    }

    /** UI-AUDIT-03: one About block, and the three steps are numbered without a drawing. */
    public function test_home_has_one_about_block_and_numbered_steps(): void
    {
        $this->withoutVite();
        $html = $this->get('/')->assertOk()
            ->assertDontSee('About Qammaris')
            ->assertDontSee('Kenali Qammaris')
            ->assertDontSee('images/illustrations/step', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'Kunjungi toko di Palu'));
        $this->assertSame(1, preg_match('/id="how-to-order".*?<\/section>/s', $html, $steps));
        $this->assertSame(0, substr_count($steps[0], '<img'));
        // UI-AUDIT-04: step 3 describes the checkout as it works now, not a WhatsApp hand-off.
        $this->assertStringContainsString('bayar dengan QRIS atau transfer', $steps[0]);
        $this->assertStringNotContainsString('kirim pesanan ke WhatsApp', $steps[0]);
        foreach (['1', '2', '3'] as $number) {
            $this->assertMatchesRegularExpression('/<span class="font-mayluxa[^"]*">'.$number.'<\/span>/', $steps[0]);
        }
    }

    /** PERF-01: no hero video downloads before the script picks the one the current layout shows. */
    public function test_hero_videos_wait_for_the_script_and_show_a_poster_first(): void
    {
        $this->withoutVite();
        $document = new DOMDocument;
        @$document->loadHTML($this->get('/')->assertOk()->getContent());
        $videos = (new DOMXPath($document))->query('//video[@data-hero-video]');

        $this->assertCount(4, $videos);
        foreach ($videos as $video) {
            $this->assertFalse($video->hasAttribute('autoplay'));
            $this->assertFalse($video->hasAttribute('src'));
            $this->assertSame(0, $video->getElementsByTagName('source')->length);
            $this->assertSame('none', $video->getAttribute('preload'));
            foreach (['poster', 'data-src'] as $attribute) {
                $this->assertFileExists(public_path(ltrim(parse_url($video->getAttribute($attribute), PHP_URL_PATH), '/')));
            }
        }
    }

    /** PERF-01: no render-blocking third-party font stylesheet; the preloaded font ships with the release. */
    public function test_inter_is_self_hosted_and_preloaded(): void
    {
        $this->withoutVite();
        $html = $this->get('/')->assertOk()->assertDontSee('fonts.googleapis.com', false)->getContent();

        $this->assertMatchesRegularExpression('#<link rel="preload" href="[^"]*/fonts/inter/inter-latin\.woff2" as="font" type="font/woff2" crossorigin>#', $html);
        $this->assertStringContainsString('hero-mobile-poster.webp" as="image"', $html);
        foreach (['inter-latin', 'inter-latin-ext'] as $font) {
            $this->assertStringStartsWith('wOF2', file_get_contents(public_path("fonts/inter/{$font}.woff2"), length: 4));
            $this->assertStringContainsString("/fonts/inter/{$font}.woff2", file_get_contents(resource_path('css/app.css')));
        }
    }
}
