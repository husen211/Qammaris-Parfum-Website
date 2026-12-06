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

/** Card #211: "Minta data ke customer" and the labels "Tempel balasan customer" reads back, in the admin create form. */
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

    public function test_the_message_asks_for_what_the_chosen_cara_menerima_needs_one_labelled_line_each(): void
    {
        $lines = fn (?string $fulfillment) => explode("\n", RecipientRequest::message($fulfillment));
        $how = 'Untuk Sharelok, buka Google Maps, tekan lama di lokasi antar, pilih Bagikan, lalu tempel link-nya di baris Sharelok.';

        $local = $lines('local_delivery');
        $this->assertSame(['Nama penerima:', 'No. HP/WA:', 'Alamat lengkap:', 'Sharelok:'], array_slice($local, 2, 4));
        $this->assertSame('Halo Kak, untuk pengiriman pesanannya, mohon lengkapi data berikut ya:', $local[0]);
        $this->assertContains($how, $local);
        $this->assertSame('Terima kasih, Kak.', end($local));
        // Nothing chosen yet asks like Pengiriman Dalam Kota.
        $this->assertSame($local, $lines(null));
        $this->assertSame($local, $lines(''));

        // Ambil di toko: a name and a number, nothing about an address or a pin.
        $pickup = RecipientRequest::message('pickup');
        $this->assertSame(['Nama penerima:', 'No. HP/WA:'], array_slice($lines('pickup'), 2, 2));
        $this->assertStringContainsString('diambil di toko', $pickup);
        foreach (['Alamat', 'Sharelok', 'Kode pos'] as $absent) {
            $this->assertStringNotContainsString($absent, $pickup);
        }

        // Luar kota: address and postcode, no Sharelok.
        $intercity = RecipientRequest::message('intercity');
        $this->assertSame(['Nama penerima:', 'No. HP/WA:', 'Alamat lengkap:', 'Kode pos:'], array_slice($lines('intercity'), 2, 4));
        $this->assertStringContainsString('ke luar kota', $intercity);
        $this->assertStringNotContainsString('Sharelok', $intercity);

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

    public function test_the_create_form_offers_the_message_and_the_reply_box_above_the_recipient_fields(): void
    {
        $page = $this->actingAs($this->staff)->get(route('admin.orders.create'))->assertOk();
        $page->assertSeeInOrder(['Langkah 2 dari 2', 'Isi sekarang', 'data-recipient-tools', 'Minta data ke customer', 'Tempel balasan customer', 'id="customer_name"'], false)
            ->assertSee('Halo Kak, untuk pengiriman pesanannya, mohon lengkapi data berikut ya:')
            ->assertSee(route('admin.orders.recipient-request'), false)
            ->assertSee('Salin pesan')->assertSee('Isi dari balasan')->assertSee('Customer isi via link');
        $html = $page->getContent();
        // Needs JavaScript: hidden until the page's script shows them. The message itself can always be selected.
        $this->assertMatchesRegularExpression('/<button type="button" hidden data-ask-copy/', $html);
        $this->assertMatchesRegularExpression('/<details hidden [^>]*data-recipient-reply>/', $html);
        $this->assertMatchesRegularExpression('/<textarea id="recipient-ask-message" readonly/', $html);
        // No number yet: no chat link, and the line that says how to get one.
        $this->assertMatchesRegularExpression('/<a data-ask-whatsapp\s+hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-ask-no-number\s+hidden/', $html);
        // The reply is read in the browser: its box has no name, so it never travels with the form.
        $this->assertMatchesRegularExpression('/<textarea id="recipient-reply-text"(?![^>]*\sname=)[^>]*>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<textarea id="recipient-ask-message"[^>]*\sname=/', $html);
        // The labels and the message's own sentences reach the reader from the one PHP place.
        $this->assertSame(RecipientRequest::reader(), $this->attribute($html, 'data-reader'));
        $this->assertSame(RecipientRequest::messages(), $this->attribute($html, 'data-messages'));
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

    public function test_the_reader_s_labels_in_the_javascript_tests_are_the_ones_the_message_uses(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/fixtures/recipient-request-fields.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(RecipientRequest::reader(), $fixture, 'Regenerate tests/fixtures/recipient-request-fields.json from RecipientRequest::reader().');

        // Every asked line has a label, and no two fields share a spelling once case and punctuation are dropped.
        $seen = [];
        foreach (RecipientRequest::FIELDS as $field => $names) {
            foreach ([$names['label'], $names['short'], ...$names['aliases']] as $name) {
                $key = trim(preg_replace('/\s+/', ' ', str_replace(['.', '/', '-'], ' ', mb_strtolower($name))));
                $this->assertArrayNotHasKey($key, array_diff_key($seen, array_flip(array_keys($seen, $field))), "\"{$name}\" names two fields.");
                $seen[$key] = $field;
            }
        }
        foreach (RecipientRequest::ASKS as $asks) {
            $this->assertSame([], array_diff($asks, array_keys(RecipientRequest::FIELDS)));
        }
    }

    /** The decoded JSON of a data attribute. */
    private function attribute(string $html, string $name): array
    {
        $this->assertSame(1, preg_match('/'.$name."='([^']*)'/", $html, $match), "{$name} is on the page");

        return json_decode(html_entity_decode($match[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    }
}
