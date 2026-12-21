<?php

namespace Tests\Feature;

use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\RecipientRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Card #211: "Minta data ke customer" in the admin create form. */
class RecipientRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['orders.v2_enabled' => true]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER, 'name' => 'Andi Staf'])->fresh();
    }

    public function test_the_message_asks_for_what_the_chosen_cara_menerima_needs_in_short_labelled_lines(): void
    {
        // Pengiriman Dalam Kota: name, number, address, and one plain request for the Sharelok. No how-to.
        $local = implode("\n", [
            'Halo Kak, untuk pengiriman pesanannya, mohon lengkapi data berikut ya:',
            '',
            'Nama penerima:',
            'No. HP/WA:',
            'Alamat lengkap:',
            'Paperbag Rp 4.000 (pakai/tidak):',
            '',
            'Sekalian kirim Sharelok lokasinya ya, Kak. Terima kasih.',
        ]);
        $this->assertSame($local, RecipientRequest::message('local_delivery'));
        // Nothing chosen yet asks like Pengiriman Dalam Kota.
        $this->assertSame($local, RecipientRequest::message());
        $this->assertSame($local, RecipientRequest::message(''));
        foreach (['Google Maps', 'tekan lama', 'Bagikan', 'Sharelok:'] as $fussy) {
            $this->assertStringNotContainsString($fussy, $local);
        }

        // Ambil di toko: a name and a number, nothing about an address or a location.
        $this->assertSame(implode("\n", [
            'Halo Kak, untuk pesanan yang diambil di toko, mohon lengkapi data berikut ya:',
            '',
            'Nama penerima:',
            'No. HP/WA:',
            'Paperbag Rp 4.000 (pakai/tidak):',
            '',
            'Terima kasih, Kak.',
        ]), RecipientRequest::message('pickup'));

        // The price follows the paperbag fee; without a fee the line only asks the choice.
        config(['orders.paperbag_fee' => 5000]);
        $this->assertStringContainsString("\nPaperbag Rp 5.000 (pakai/tidak):\n", RecipientRequest::message('pickup'));
        config(['orders.paperbag_fee' => 0]);
        $this->assertStringContainsString("\nPaperbag (pakai/tidak):\n", RecipientRequest::message('pickup'));
        config(['orders.paperbag_fee' => 4000]);

        // Luar kota: address and postcode, no Sharelok.
        $this->assertSame(implode("\n", [
            'Halo Kak, untuk pengiriman pesanan ke luar kota, mohon lengkapi data berikut ya:',
            '',
            'Nama penerima:',
            'No. HP/WA:',
            'Alamat lengkap:',
            'Kode pos:',
            'Paperbag Rp 4.000 (pakai/tidak):',
            '',
            'Terima kasih, Kak.',
        ]), RecipientRequest::message('intercity'));

        $this->assertSame(['', 'pickup', 'local_delivery', 'intercity'], array_keys(RecipientRequest::messages()));
        $this->assertSame(array_keys(OnlineOrder::FULFILLMENTS), array_keys(RecipientRequest::ASKS));
    }

    public function test_the_whatsapp_link_exists_only_for_a_plausible_number_and_carries_the_message(): void
    {
        $url = RecipientRequest::whatsappUrl('0812-3456-7890', 'intercity');
        $this->assertStringStartsWith('https://wa.me/'.PhoneNumber::normalize('0812-3456-7890').'?text=', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertStringEndsWith(RecipientRequest::message('intercity'), $query['text']);
        $this->assertSame($url, RecipientRequest::whatsappUrl('+62 812 3456 7890', 'intercity'));

        foreach ([null, '', '12', 'belum ada', '0812345678901234567'] as $unknown) {
            $this->assertNull(RecipientRequest::whatsappUrl($unknown, 'intercity'));
        }
    }

    public function test_staff_get_the_chat_link_for_the_number_typed_so_far_and_nothing_is_recorded(): void
    {
        $ask = fn (array $data) => $this->postJson(route('admin.orders.recipient-request'), $data);

        $ask(['phone' => '081234567890'])->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CUSTOMER])->fresh());
        $ask(['phone' => '081234567890'])->assertForbidden();

        $this->actingAs($this->staff);
        $rows = fn () => collect(['online_orders', 'online_order_events', 'customers'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
        $before = $rows();
        $ask(['phone' => '081234567890', 'fulfillment' => 'pickup'])->assertOk()
            ->assertExactJson(['whatsapp_url' => RecipientRequest::whatsappUrl('081234567890', 'pickup')]);
        $ask(['phone' => '081234567890'])->assertOk()->assertExactJson(['whatsapp_url' => RecipientRequest::whatsappUrl('081234567890')]);
        $ask(['phone' => '0812'])->assertOk()->assertExactJson(['whatsapp_url' => null]);
        $ask([])->assertOk()->assertExactJson(['whatsapp_url' => null]);
        $ask(['phone' => '081234567890', 'fulfillment' => 'terbang'])->assertStatus(422);
        $ask(['phone' => str_repeat('8', 26)])->assertStatus(422);
        $this->assertSame($before, $rows());
        $this->assertContains('throttle:60,1', Route::getRoutes()->getByName('admin.orders.recipient-request')->gatherMiddleware());
    }

    public function test_the_create_form_offers_the_message_above_the_recipient_fields(): void
    {
        $page = $this->actingAs($this->staff)->get(route('admin.orders.create'))->assertOk();
        $page->assertSeeInOrder(['Langkah 2 dari 2', 'Isi sekarang', 'data-recipient-request', 'Minta data ke customer', 'id="customer_name"'], false)
            ->assertSee('Halo Kak, untuk pengiriman pesanannya, mohon lengkapi data berikut ya:')
            ->assertSee('Sekalian kirim Sharelok lokasinya ya, Kak.')
            ->assertSee(route('admin.orders.recipient-request'), false)
            ->assertSee('Salin pesan')->assertSee('Customer isi via link');
        $html = $page->getContent();
        // "Salin pesan" needs JavaScript: hidden until the page's script shows it. The message itself can always be selected.
        $this->assertMatchesRegularExpression('/<button type="button" hidden data-ask-copy/', $html);
        $this->assertMatchesRegularExpression('/<textarea id="recipient-ask-message" readonly/', $html);
        // No number yet: no chat link, and the line that says how to get one.
        $this->assertMatchesRegularExpression('/<a data-ask-whatsapp\s+hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-ask-no-number\s+hidden/', $html);
        // The message is shown, never posted with the order.
        $this->assertDoesNotMatchRegularExpression('/<textarea id="recipient-ask-message"[^>]*\sname=/', $html);
        $this->assertSame(1, preg_match("/data-messages='([^']*)'/", $html, $match));
        $this->assertSame(RecipientRequest::messages(), json_decode(html_entity_decode($match[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_after_a_refused_save_the_message_and_the_chat_link_follow_what_was_typed(): void
    {
        $page = $this->actingAs($this->staff)->from(route('admin.orders.create'))->followingRedirects()->post(route('admin.orders.store'), [
            'items' => [], 'fill_customer' => '1', 'customer_name' => 'Siti Sintetis', 'customer_phone' => '081234567890', 'fulfillment' => 'pickup',
        ])->assertOk();
        $page->assertSee('Halo Kak, untuk pesanan yang diambil di toko, mohon lengkapi data berikut ya:');
        $html = $page->getContent();
        $this->assertStringContainsString('href="'.e(RecipientRequest::whatsappUrl('081234567890', 'pickup')).'"', $html);
        $this->assertMatchesRegularExpression('/data-ask-no-number\s+hidden/', $html);
    }
}
