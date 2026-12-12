<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * UI-FIT-01 (audit 2026-12-12, WEB-16): 404, 419, 429, 500 and 503 show a Qammaris page in Indonesian with one way
 * back (catalog or the previous page for customers, the admin for staff) instead of Laravel's dark English page.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.debug' => false]);
    }

    private function html($response): string
    {
        return preg_replace('/\s+/', ' ', $response->getContent());
    }

    private function assertBranded(string $page, int $code, string $title): void
    {
        $this->assertStringContainsString('data-error-page="'.$code.'"', $page);
        $this->assertStringContainsString('<html lang="id"', $page);
        $this->assertStringContainsString('<title>'.$title.' - Qammaris</title>', $page);
        $this->assertStringContainsString('images/logo-black-192.webp', $page);
        $this->assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $page);
        // Exactly one action on the page.
        $this->assertSame(1, substr_count($page, 'data-error-action'));
        foreach (['Not Found', 'Page Expired', 'Too Many Requests', 'Server Error', 'Service Unavailable'] as $english) {
            $this->assertStringNotContainsString($english, $page);
        }
    }

    public function test_a_missing_page_is_branded_and_leads_to_the_catalog(): void
    {
        $page = $this->html($this->get('/halaman-yang-tidak-ada')->assertNotFound());

        $this->assertBranded($page, 404, 'Halaman tidak ditemukan');
        $this->assertStringContainsString('Alamatnya salah atau halamannya sudah tidak ada.', $page);
        $this->assertStringContainsString('<a href="'.route('products.index').'" data-error-action', $page);
        $this->assertStringContainsString('>Lihat katalog</a>', $page);
    }

    public function test_a_missing_admin_page_leads_back_to_the_admin(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER]);

        $page = $this->html($this->actingAs($staff)->get('/admin/orders/999999')->assertNotFound());

        $this->assertBranded($page, 404, 'Halaman tidak ditemukan');
        // The admin login sends a signed-in account on to its own start page.
        $this->assertStringContainsString('<a href="'.route('admin.login').'" data-error-action', $page);
        $this->assertStringContainsString('>Kembali ke admin</a>', $page);
        $this->assertStringNotContainsString('Lihat katalog', $page);
    }

    public function test_an_expired_form_outside_the_checkout_goes_back_to_the_page_it_came_from(): void
    {
        $this->app['env'] = 'local';

        $page = $this->html($this->withHeader('Referer', url('/products'))->post(route('cart.clear'))->assertStatus(419));

        $this->assertBranded($page, 419, 'Halaman kedaluwarsa');
        $this->assertStringContainsString('<a href="'.url('/products').'" data-error-action', $page);
        $this->assertStringContainsString('>Kembali</a>', $page);
    }

    public function test_kembali_never_points_to_another_site(): void
    {
        $this->app['env'] = 'local';

        $page = $this->html($this->withHeader('Referer', 'https://contoh-luar.test/jebakan')->post(route('cart.clear'))->assertStatus(419));

        $this->assertStringNotContainsString('contoh-luar.test', $page);
        $this->assertStringContainsString('<a href="'.route('products.index').'" data-error-action', $page);
    }

    public function test_too_many_requests_is_branded(): void
    {
        Route::middleware(['web', 'throttle:1,1'])->get('/_uji-batas', fn () => 'ok');

        $this->get('/_uji-batas')->assertOk();
        $page = $this->html($this->get('/_uji-batas')->assertTooManyRequests());

        $this->assertBranded($page, 429, 'Terlalu banyak percobaan');
        $this->assertStringContainsString('Tunggu sebentar, lalu coba lagi.', $page);
    }

    public function test_a_server_error_hides_the_cause_behind_a_branded_page(): void
    {
        Route::middleware('web')->get('/_uji-gangguan', fn () => throw new RuntimeException('Rahasia internal sintetis'));

        $page = $this->html($this->get('/_uji-gangguan')->assertStatus(500));

        $this->assertBranded($page, 500, 'Ada gangguan');
        $this->assertStringNotContainsString('Rahasia internal sintetis', $page);
    }

    public function test_maintenance_offers_a_reload(): void
    {
        Route::middleware('web')->get('/_uji-perbaikan', fn () => abort(503));

        $page = $this->html($this->get('/_uji-perbaikan')->assertStatus(503));

        $this->assertBranded($page, 503, 'Sedang ada perbaikan');
        $this->assertStringContainsString('<a href="'.url('/_uji-perbaikan').'" data-error-action', $page);
        $this->assertStringContainsString('>Muat ulang</a>', $page);
    }
}
