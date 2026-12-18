<?php

namespace Tests\Feature;

use App\Models\StoreInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** CAT-GOOGLE-01 (Owner 2026-12-18): the return rule page for customers and Google Merchant Center. */
class StoreReturnsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_returns_page_states_the_owner_rule_and_is_linked_from_footer_and_sitemap(): void
    {
        // Tests use the test number (ORD-07); production shows the store's own number the same way.
        config(['store.whatsapp_test_number' => '6281234567890']);
        StoreInfo::create(['store_name' => 'Qammaris', 'whatsapp_number' => '6285144924931']);

        $this->get('/store/retur')->assertOk()
            ->assertSee('<link rel="canonical" href="'.route('store.returns').'"', false)
            ->assertSeeInOrder(['Garansi 7 hari sejak pesanan diterima.', 'Sprayer macet', 'Botol pecah', 'berjamur', 'Salah produk', 'Chat WhatsApp kami paling lambat 7 hari'])
            ->assertSee('Ongkir pengembalian dan pengiriman produk baru kami tanggung. Belanja di toko? Bawa produk dan struknya ke')
            ->assertSee('href="https://wa.me/6281234567890"', false);

        $this->get('/')->assertSee('href="'.route('store.returns').'"', false);
        $this->get('/sitemap.xml')->assertOk()->assertSee('<loc>'.route('store.returns').'</loc>', false);
    }

    public function test_without_a_whatsapp_number_the_page_shows_no_dead_chat_button(): void
    {
        config(['store.whatsapp_test_number' => null]);
        StoreInfo::create(['store_name' => 'Qammaris', 'whatsapp_number' => '6285144924931']);

        $this->get('/store/retur')->assertOk()->assertSee('Cara klaim')->assertDontSee('wa.me', false);
    }
}
