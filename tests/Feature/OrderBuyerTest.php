<?php

namespace Tests\Feature;

use App\Actions\Orders\AnonymizeCustomer;
use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\MemberBenefits;
use App\Actions\Orders\MemberRedemptions;
use App\Actions\Orders\OnlineOrderChangeRequests;
use App\Actions\Orders\OnlineOrderCustomers;
use App\Actions\Orders\OnlineOrderDetails;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Actions\Orders\RememberCustomer;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\OrderActionNotAllowed;
use App\Exceptions\OrderValidationFailed;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\InquiryWhatsApp;
use App\Support\OnlineOrderMessages;
use App\Support\OrderActor;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\SignsOrderApiRequests;
use Tests\TestCase;

/**
 * MEMBER-03 (Owner 2026-12-24): the buyer (Pemesan) and the recipient (Penerima) of an order are two people. Chats, member
 * benefits, points and order notices are the buyer's; the courier, the label and the address are the recipient's.
 */
class OrderBuyerTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase, SignsOrderApiRequests;

    /** Synthetic numbers: a Gold member who orders, and somebody who only receives. */
    private const BUYER = '0800 0000 0101';

    private const BUYER_DIGITS = '6280000000101';

    private const RECIPIENT = '080000000202';

    private const RECIPIENT_DIGITS = '6280000000202';

    /** The App does not answer about this one. */
    private const UNANSWERED = '080000000505';

    private User $staff;

    /** @var list<string> numbers the App was asked about */
    private array $asked = [];

    /** Points the App holds for the order. */
    private int $held = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->enableOrderApi();
        config([
            'orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true,
            'orders.member_benefits.enabled' => true, 'orders.member_redeem.enabled' => true,
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER, 'name' => 'UJI Staf Order'])->fresh();
        Http::fake(fn (HttpRequest $request) => $this->app($request));
    }

    public function test_the_checkout_asks_only_the_customers_own_number_when_it_goes_to_someone_else(): void
    {
        $this->review(425000);
        $this->get(route('cart.checkout.show'))->assertOk()
            ->assertSeeInOrder(['Nomor HP penerima', 'data-recipient-orders', 'data-recipient-apart', 'hidden', 'Kirim ke orang lain', 'id="buyer-number"', 'hidden', 'Nomor WhatsApp Anda'], false);

        // Ticked without a number: refused, and the field stays open with what was typed elsewhere.
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1']))
            ->assertSessionHasErrors(['buyer_phone' => 'Isi nomor WhatsApp Anda sebelum melanjutkan.']);
        // 15 digits with a leading 0 is no number either: it would silently leave the recipient as the buyer.
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1', 'buyer_phone' => '080000000101222']))->assertSessionHasErrors('buyer_phone');
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1', 'buyer_phone' => '12ab']))->assertSessionHasErrors('buyer_phone');
        $this->assertSame(0, OnlineOrder::count());
        $this->get(route('cart.checkout.show'))->assertSee('name="other_buyer" value="1" checked', false)->assertSee('value="12ab"', false);

        // The buyer's tier makes the paperbag free, not the recipient's number.
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1', 'buyer_phone' => '800-0000-0101', 'packaging' => 'paperbag']))->assertSessionHasNoErrors();
        $order = OnlineOrder::sole();
        $this->assertSame([self::RECIPIENT, self::BUYER_DIGITS, null], [$order->customer_phone, $order->buyer_phone, $order->buyer_name]);
        $this->assertSame('gold', $order->packaging_benefit);
        $this->assertSame([self::BUYER_DIGITS], array_values(array_unique($this->asked)));

        // The customer writes from their own number, so the chat names the recipient; their page shows both.
        $message = app(InquiryWhatsApp::class)->websiteOrderMessage($order);
        $this->assertStringContainsString("Penerima: UJI Penerima Sintetis\n", $message);
        $this->assertStringNotContainsString('0800', $message);
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()
            ->assertSeeInOrder(['Data penerima', 'UJI Penerima Sintetis', self::RECIPIENT, 'Pembayaran', 'Pemesan', '080000000101']);
    }

    public function test_the_customers_page_of_a_gift_speaks_of_the_recipient(): void
    {
        $order = $this->giftOrder();
        $order->forceFill([
            'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis No. 9', 'payment_status' => 'paid', 'preparation_status' => 'packed', 'handover_status' => 'handed_over',
            'courier_booking' => ['state' => 'active', 'status' => 'in_transit', 'courier' => 'gojek', 'driver_name' => 'UJI Driver'],
        ])->save();
        $url = route('orders.customer.show', $order->customer_token_encrypted);
        $this->get($url)->assertOk()->assertSee('Pesanan dalam perjalanan ke penerima')->assertSee('Driver akan menghubungi penerima')
            ->assertSeeInOrder(['Sudah sampai ke penerima?', 'Pesanan sudah diterima'])->assertDontSee('Pesanan sudah saya terima');

        $order->forceFill(['buyer_name' => null, 'buyer_phone' => null])->save();
        $this->get($url)->assertSee('Pesanan dalam perjalanan ke alamat Anda')->assertSeeInOrder(['Sudah sampai di tangan Anda?', 'Pesanan sudah saya terima']);
    }

    public function test_without_the_tick_or_with_the_same_number_the_recipient_is_the_buyer(): void
    {
        $this->review(425000);
        // A number left in the hidden field does not count.
        $this->post(route('cart.checkout'), $this->form(['buyer_phone' => self::BUYER]))->assertSessionHasNoErrors();
        $this->review(425000);
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1', 'buyer_phone' => '+62 800-0000-0202']))->assertSessionHasNoErrors();

        $this->assertSame([null, null], OnlineOrder::pluck('buyer_phone')->all());
        $order = OnlineOrder::first();
        $this->assertFalse($order->hasOtherBuyer());
        $this->assertSame([self::RECIPIENT, 'UJI Penerima Sintetis'], [$order->buyerPhone(), $order->buyerName()]);
        $this->assertStringContainsString("Nama: UJI Penerima Sintetis\n", app(InquiryWhatsApp::class)->websiteOrderMessage($order));
        $this->assertNull($this->served($order)->buyer);
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertDontSee('data-order-buyer', false);
    }

    public function test_the_app_reads_who_ordered_next_to_who_receives(): void
    {
        $order = $this->giftOrder();
        $data = $this->served($order);
        $this->assertSame(['UJI Pemesan Sintetis', self::BUYER_DIGITS], [$data->buyer->name, $data->buyer->phone]);
        $this->assertSame([self::BUYER_DIGITS, self::RECIPIENT], [$data->member->phone, $data->fulfillment->recipient->phone]);

        // Hidden together with the recipient; a completed order still counts for the buyer.
        $order->forceFill(['lifecycle' => 'completed', 'stage' => OnlineOrder::STAGE_COMPLETED, 'closed_at' => now()->subDays(400)])->save();
        $data = $this->served($order);
        $this->assertSame([null, null, self::BUYER_DIGITS], [$data->buyer, $data->fulfillment->recipient, $data->member->phone]);
    }

    public function test_chats_go_to_the_buyer_and_the_courier_calls_the_recipient(): void
    {
        $order = $this->giftOrder();
        $page = $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee('Pemesan UJI Pemesan Sintetis · Penerima UJI Penerima Sintetis')
            ->assertSeeInOrder(['id="pemesan"', 'Member Gold', 'UJI Pemesan Sintetis · 080000000101', 'Chat pemesan di WhatsApp', 'data-confirm="Hapus pemesan UJI Pemesan Sintetis?"', 'Sama dengan penerima', 'id="detail"', 'UJI Penerima Sintetis · '.self::RECIPIENT], false);
        $this->assertStringContainsString('wa.me/'.self::BUYER_DIGITS, $page->getContent());
        $this->assertStringNotContainsString('wa.me/'.self::RECIPIENT_DIGITS, $page->getContent(), 'a recipient who never wrote gets no chat');

        $messages = app(OnlineOrderMessages::class);
        $whatsApp = app(InquiryWhatsApp::class);
        $greeting = $whatsApp->customerGreeting('UJI Pemesan Sintetis');
        $this->assertStringStartsWith($greeting, $messages->customerInvite($order, 'https://example.test'));
        $this->assertStringStartsWith($greeting, $messages->orderChanged($order, 'https://example.test'));
        $update = $whatsApp->courierUpdateMessage($order->forceFill(['courier_booking' => ['courier' => 'gojek', 'driver_name' => 'UJI Driver', 'status' => 'picking_up']]));
        $this->assertStringStartsWith($greeting, $update);
        $this->assertStringContainsString('Driver akan menghubungi penerima bila perlu.', $update);
        $driver = $whatsApp->driverMessage($order);
        $this->assertStringContainsString('Penerima: UJI Penerima Sintetis', $driver);
        $this->assertStringContainsString('No. HP/WA penerima: 080000000202', $driver);
        $this->assertStringNotContainsString('0101', $driver);
        $this->assertStringContainsString("\nPenerima: UJI Penerima Sintetis\n", $messages->staffGroupV2($order, 'https://example.test'));

        // The list names both, and finds the order by the buyer's name or by either number, typed as 08… or +62….
        foreach (['UJI Pemesan', '0800-0000-0101', '+62 800 0000 0101', self::RECIPIENT, '+62 800-0000-0202'] as $search) {
            $this->get(route('admin.orders.index', ['search' => $search]))->assertOk()->assertSee($order->code)->assertSee('Pemesan UJI Pemesan Sintetis');
        }
        $this->get(route('admin.orders.index', ['search' => '080000000999']))->assertDontSee($order->code);

        // Two numbers under one name: the name is said once.
        $order->forceFill(['courier_booking' => null, 'buyer_name' => 'uji penerima sintetis'])->save();
        $this->get(route('admin.orders.index'))->assertSee('UJI Penerima Sintetis')->assertDontSee('data-order-buyer', false);
        $this->get(route('admin.orders.show', $order))->assertDontSee('· Penerima UJI Penerima Sintetis')->assertSee('uji penerima sintetis · 080000000101');
    }

    public function test_staff_record_correct_and_remove_the_buyer(): void
    {
        $order = $this->checkoutOrder(self::RECIPIENT);
        $this->assertNull($order->customer_id, 'a checkout waits for its confirmation');
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))
            ->assertSeeInOrder(['id="pemesan"', 'Sama dengan penerima', 'name="buyer_name"', 'name="buyer_phone"', 'Simpan pemesan'], false)
            ->assertDontSee('data-buyer-same', false);

        // A name and a usable number are needed; an old page changes nothing.
        $this->post($this->url($order), ['revision' => $order->revision, '_section' => 'pemesan', 'buyer_name' => '', 'buyer_phone' => '12'])
            ->assertSessionHasErrors(['buyer_name' => 'Isi nama pemesan.', 'buyer_phone' => 'Isi nomor WhatsApp yang valid, misalnya 08…']);
        $this->post($this->url($order), $this->buyer($order, ['buyer_phone' => '080000000101222']))->assertSessionHasErrors('buyer_phone');
        $this->assertThrows(fn () => app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, 'UJI', '080000000101222'), OrderValidationFailed::class);
        $this->post($this->url($order), $this->buyer($order, ['revision' => $order->revision - 1]))->assertSessionHas('order_notice.type', 'conflict');
        $this->assertNull($order->refresh()->buyer_phone);

        $this->post($this->url($order), $this->buyer($order))
            ->assertRedirect(route('admin.orders.show', $order).'#pemesan')->assertSessionHas('order_notice.message', 'Pemesan disimpan.');
        $order->refresh();
        $this->assertSame(['UJI Pemesan Sintetis', self::BUYER_DIGITS, self::RECIPIENT], [$order->buyer_name, $order->buyer_phone, $order->customer_phone]);
        $this->assertTrue(MemberBenefits::numberProven($order), 'staff read the number from the chat');
        $this->assertSame([self::BUYER_DIGITS, 'UJI Pemesan Sintetis'], [$order->customer->phone, $order->customer->name]);
        $event = $order->events()->where('kind', 'buyer_updated')->sole();
        $this->assertSame(['Pemesan beda dengan penerima', $this->staff->id], [$event->note, $event->actor_user_id]);

        // The same person after all: the order moves to the recipient.
        $this->post($this->url($order), ['revision' => $order->revision, '_section' => 'pemesan', 'same' => '1', 'buyer_name' => '', 'buyer_phone' => ''])->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame([null, null, self::RECIPIENT_DIGITS], [$order->buyer_name, $order->buyer_phone, $order->customer->phone]);
        $this->assertSame('Pemesan sama dengan penerima', $order->events()->where('kind', 'buyer_updated')->reorder('id', 'desc')->value('note'));
        // Saving the same again is not a new revision.
        $revision = $order->revision;
        $this->post($this->url($order), ['revision' => $revision, '_section' => 'pemesan', 'same' => '1'])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame($revision, $order->refresh()->revision);

        // Nobody is known yet: a number is needed.
        $blank = $this->v2Order(null);
        $this->post($this->url($blank), ['revision' => $blank->revision, '_section' => 'pemesan', 'same' => '1'])->assertSessionHas('order_notice.message', 'Isi nomor WhatsApp pemesan.');
    }

    public function test_after_handover_only_a_super_admin_corrects_the_buyer(): void
    {
        $order = $this->giftOrder();
        $order->forceFill(['handover_status' => 'handed_over', 'lifecycle' => 'completed', 'stage' => OnlineOrder::STAGE_COMPLETED, 'closed_at' => now()])->save();
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('id="pemesan"', false)->assertDontSee('name="buyer_name"', false);
        $this->post($this->url($order), $this->buyer($order, ['buyer_phone' => '080000000303']))
            ->assertSessionHas('order_notice.message', 'Pemesan tidak dapat diubah setelah pesanan diserahkan atau ditutup. Hubungi Super Admin.');
        $this->assertSame(self::BUYER_DIGITS, $order->refresh()->buyer_phone);

        $this->actingAs($this->orderOwner)->get(route('admin.orders.show', $order))->assertSee('name="buyer_name"', false);
        $this->post($this->url($order), $this->buyer($order, ['buyer_phone' => '080000000303']))->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('6280000000303', $order->refresh()->buyer_phone);
        // Someone without the orders permission.
        $this->assertThrows(fn () => app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, User::factory()->create(['role' => User::ROLE_CUSTOMER]), 'UJI', self::BUYER), HttpException::class);
    }

    public function test_a_number_typed_at_the_checkout_is_matched_with_the_chat_before_points_are_used(): void
    {
        $order = $this->checkoutOrder(self::BUYER);
        // Anyone can type a member's number: only the number itself is shown, nothing of the member's balance.
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSeeInOrder(['Poin &amp; voucher member', 'Customer chat dari', '0800-0000-0101', '?', 'Ya', 'Bukan'], false)
            ->assertDontSee('data-member-balance', false)->assertDontSee('name="points"', false);
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 10])
            ->assertSessionHas('order_notice.message', MemberRedemptions::NUMBER_UNPROVEN);

        $this->post($this->url($order), ['revision' => $order->revision, '_section' => 'poin-member', 'buyer_name' => '', 'buyer_phone' => $order->buyerPhone()])
            ->assertRedirect(route('admin.orders.show', $order).'#poin-member')->assertSessionHas('order_notice.message', 'Nomor pemesan cocok.');
        $order->refresh();
        $this->assertFalse($order->hasOtherBuyer());
        $this->assertSame('Nomor pemesan cocok dengan chat', $order->events()->where('kind', 'buyer_updated')->sole()->note);
        $this->get(route('admin.orders.show', $order))->assertSee('data-member-balance', false)->assertDontSee('Customer chat dari');

        // The checkout is still waiting for its confirmation: points already go on it.
        $this->assertSame('draft', $order->lifecycle);
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('-10000.00', $order->refresh()->memberRedemption()->amount);

        // Somebody who is no member is not asked about; without an answer from the App nobody knows, so staff are asked.
        $this->get(route('admin.orders.show', $this->checkoutOrder(self::RECIPIENT)))->assertDontSee('data-member-redemption', false);
        $this->get(route('admin.orders.show', $this->checkoutOrder(self::UNANSWERED)))->assertSeeInOrder(['Customer chat dari', '0800-0000-0505']);
    }

    public function test_a_gift_buyer_known_only_by_number_gets_the_members_name_once_the_chat_matches(): void
    {
        $this->review(425000);
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1', 'buyer_phone' => self::BUYER]))->assertSessionHasNoErrors();
        $order = OnlineOrder::sole();
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('Pemesan 080000000101 · Penerima UJI Penerima Sintetis')
            ->assertSee('Isi nama pemesan dulu.')->assertDontSee('UJI Pemesan Sintetis');
        $this->post($this->url($order), ['revision' => $order->revision, '_section' => 'poin-member', 'buyer_name' => '', 'buyer_phone' => $order->buyerPhone()])->assertSessionHas('order_notice.type', 'success');
        // Ready to save, not saved by itself.
        $this->get(route('admin.orders.show', $order))->assertSee('name="buyer_name" value="UJI Pemesan Sintetis"', false);
        $this->assertNull($order->refresh()->buyer_name);
    }

    public function test_a_member_as_the_buyer_makes_the_paperbag_free(): void
    {
        $order = $this->v2Order('pickup', ['customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => self::RECIPIENT, 'packaging' => 'paperbag']);
        $total = (int) $order->customerTotal();
        $this->actingAs($this->staff)->post($this->url($order), $this->buyer($order))->assertSessionHas('order_notice.message', 'Pemesan disimpan. Paperbag gratis.');
        $this->assertSame($total - config('orders.paperbag_fee'), (int) $order->refresh()->customerTotal());
        $this->post($this->url($order), $this->buyer($order, ['buyer_name' => 'UJI Nama Baru']))->assertSessionHas('order_notice.message', 'Pemesan disimpan.');
    }

    public function test_points_given_back_can_make_the_paperbag_free(): void
    {
        // Goods Rp400.000, free from Rp300.000: with 500 points on the order the paperbag is paid.
        $order = $this->v2Order('pickup', ['customer_name' => 'UJI Pemesan Sintetis', 'customer_phone' => self::BUYER]);
        $order = app(MemberRedemptions::class)->apply($order, $order->revision, $this->staff, 500, []);
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, ['packaging' => 'paperbag']);
        $this->assertSame([null, '-125000.00'], [$order->packaging_benefit, $order->memberRedemption()->amount]);

        // `app()` checks for every question that no order is locked, also when the answer is no longer remembered.
        Cache::flush();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption.release', $order), ['revision' => $order->revision])
            ->assertSessionHas('order_notice.message', 'Poin & voucher dikembalikan ke member. Paperbag gratis.');
        $this->assertSame(['gold', null], [$order->refresh()->packaging_benefit, $order->memberRedemption()]);
    }

    public function test_a_corrected_number_says_when_it_made_the_paperbag_free(): void
    {
        $order = $this->v2Order('pickup', ['customer_name' => 'UJI Pemesan Sintetis', 'customer_phone' => '080000000109', 'packaging' => 'paperbag']);
        $form = fn (array $data): array => $data + ['revision' => $order->refresh()->revision, '_section' => 'detail', 'customer_name' => $order->customer_name, 'fulfillment' => 'pickup', 'packaging' => 'paperbag'];
        $this->actingAs($this->staff)->patch(route('admin.orders.v2.details', $order), $form(['customer_phone' => self::BUYER]))
            ->assertSessionHas('order_notice.message', 'Detail pesanan disimpan. Paperbag gratis.');
        $this->patch(route('admin.orders.v2.details', $order), $form(['customer_phone' => self::BUYER, 'customer_note' => 'Sintetis']))->assertSessionHas('order_notice.message', 'Detail pesanan disimpan.');
    }

    public function test_points_on_an_unconfirmed_checkout_stay_in_its_total(): void
    {
        $order = $this->checkoutOrder(self::BUYER);
        $order = app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, null, $order->buyerPhone());
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40])->assertSessionHas('order_notice.type', 'success');
        // The customer's own chat adds up as well.
        $this->assertStringContainsString("Subtotal produk: Rp 425.000\nPoin & voucher member: -Rp 10.000\n", app(InquiryWhatsApp::class)->websiteOrderMessage($order->refresh()));

        $order = app(OnlineOrderFulfillment::class)->confirmWebsiteOrder($order, $order->revision, OrderActor::user($this->staff));
        $this->assertSame(['active', '415000.00', '-10000.00'], [$order->lifecycle, $order->customerTotal(), $order->memberRedemption()->amount]);
        $this->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->revision, 'reason' => 'Batal uji sintetis', 'refund_decision' => 'not_required'])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('cancelled', $order->refresh()->lifecycle);
        // The App gives them back when it reads the cancelled order; whose they were is still on it.
        $this->assertTrue(MemberBenefits::sameNumber($order->memberRedemption()->details, $order->buyerPhone()));
    }

    public function test_points_on_the_order_keep_their_member(): void
    {
        $order = $this->giftOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40])->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->post($this->url($order), $this->buyer($order, ['buyer_phone' => '080000000303']))->assertSessionHas('order_notice.message', MemberRedemptions::LOCKS_BUYER);
        $this->assertSame(self::BUYER_DIGITS, $order->refresh()->buyer_phone);
        // Only the name: the member is the same.
        $this->post($this->url($order), $this->buyer($order, ['buyer_name' => 'UJI Nama Baru']))->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('UJI Nama Baru', $order->refresh()->buyer_name);
        // Another recipient does not touch the points either.
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, ['customer_name' => 'UJI Penerima Lain', 'customer_phone' => '080000000404']);
        $this->assertSame([self::BUYER_DIGITS, '080000000404'], [$order->buyer_phone, $order->customer_phone]);
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-member-number-changed', false)->assertSee('Diubah: nama penerima, nomor penerima');

        // Packed: the points can no longer go back, so the reason is another one.
        $order->forceFill(['preparation_status' => 'packed'])->save();
        try {
            app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, 'UJI Lain', '080000000303');
            $this->fail('The buyer changed while locked points stay with the first one.');
        } catch (InvalidOrderTransition $locked) {
            $this->assertSame(MemberRedemptions::LOCKS_BUYER_FOR_GOOD, $locked->getMessage());
        }
    }

    public function test_a_known_buyer_stays_when_only_the_recipient_changes(): void
    {
        // Matched with the chat, then staff fill in who receives it: the first number stays the buyer's, with its name.
        $order = $this->checkoutOrder(self::BUYER);
        $order = app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, null, $order->buyerPhone());
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, ['customer_name' => 'UJI Orang Lain', 'customer_phone' => self::RECIPIENT]);
        $this->assertSame([self::BUYER_DIGITS, 'UJI Penerima Sintetis', self::RECIPIENT], [$order->buyer_phone, $order->buyer_name, $order->customer_phone]);
        $this->assertSame('Diubah: nama penerima, nomor penerima, nama pemesan, nomor pemesan', $order->events()->where('kind', 'details_updated')->sole()->note);
        $this->assertTrue(MemberBenefits::numberProven($order));
        // The buyer becomes the recipient again: one person, one number.
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, ['customer_phone' => '+6280000000101']);
        $this->assertFalse($order->hasOtherBuyer());

        // The same when the customer asks for another recipient and staff approve it.
        $order = app(OnlineOrderFulfillment::class)->confirmWebsiteOrder($order, $order->revision, OrderActor::user($this->staff));
        $requests = app(OnlineOrderChangeRequests::class);
        $order = $requests->submit($order, ['customer_name' => 'UJI Penerima Baru', 'customer_phone' => self::RECIPIENT]);
        $order = $requests->approve($order, $order->revision, $this->staff, $order->changeRequests()->sole()->id);
        $this->assertSame([self::BUYER_DIGITS, 'UJI Orang Lain', self::RECIPIENT], [$order->buyer_phone, $order->buyer_name, $order->customer_phone]);
        $this->assertSame(['Perubahan: nama penerima, nomor penerima', 'Disetujui: nama penerima, nomor penerima'], $order->events()->whereIn('kind', ['change_requested', 'change_approved'])->reorder('id')->pluck('note')->all());

        // Not matched with the chat yet: correcting the number corrects whose order it is.
        $typed = $this->checkoutOrder(self::BUYER);
        $typed = app(OnlineOrderDetails::class)->updateByAdmin($typed, $typed->revision, $this->staff, ['customer_phone' => self::RECIPIENT]);
        $this->assertSame([null, self::RECIPIENT], [$typed->buyer_phone, $typed->buyerPhone()]);
    }

    public function test_a_corrected_number_on_the_order_link_is_not_another_recipient(): void
    {
        $staffTyped = ['customer_name' => 'UJI Budi', 'customer_phone' => '081200550403'];
        $submit = function (array $recipient) use ($staffTyped): OnlineOrder {
            $order = $this->v2Order('pickup', $staffTyped);
            $this->post(route('orders.customer.submit', $order->customer_token_encrypted), $recipient + ['fulfillment' => 'pickup', 'packaging' => 'no_paperbag', 'payment_preference' => 'transfer'])->assertSessionHasNoErrors();

            return $order->refresh();
        };
        // The same name (also written longer), or a number one or two digits away: staff mistyped it. The wrong number gets no
        // chats, points or stamps any more, and the one typed on the link proves nothing.
        foreach ([['uji  Budi', '081277990812'], ['UJI Budi Santoso', '081277990812'], ['UJI Santoso', '081200550430']] as [$name, $phone]) {
            $order = $submit(['customer_name' => $name, 'customer_phone' => $phone]);
            $this->assertSame([null, '62'.substr($phone, 1)], [$order->buyer_phone, $this->served($order)->member->phone], $name);
            $this->assertFalse(MemberBenefits::numberProven($order), $name);
        }
        // Someone else receives it: the number from the chat stays the buyer's. "Ibu Budi" is not "Budi".
        $gift = $submit(['customer_name' => 'UJI Ibu Budi', 'customer_phone' => '081277990812']);
        $this->assertSame(['UJI Budi', '6281200550403'], [$gift->buyer_name, $gift->buyer_phone]);
        $this->assertTrue(MemberBenefits::numberProven($gift));
        // 812… is 0812…: one person, never two.
        $same = $submit(['customer_name' => 'UJI Orang Lain', 'customer_phone' => '812 0055 0403']);
        $this->assertSame([null, true], [$same->buyer_phone, MemberBenefits::numberProven($same)]);

        // After the payment it is a request, with the same rule.
        $requests = app(OnlineOrderChangeRequests::class);
        $approve = function (array $changes) use ($requests, $staffTyped): OnlineOrder {
            $order = $requests->submit($this->paidV2Order('pickup', $staffTyped), $changes);

            return $requests->approve($order, $order->revision, $this->staff, $order->changeRequests()->sole()->id);
        };
        $corrected = $approve(['customer_phone' => '081200550404']);
        $this->assertSame([null, '081200550404', false], [$corrected->buyer_phone, $corrected->customer_phone, MemberBenefits::numberProven($corrected)]);
        $gift = $approve(['customer_name' => 'UJI Siti', 'customer_phone' => '081277990812']);
        $this->assertSame(['UJI Budi', '6281200550403', true], [$gift->buyer_name, $gift->buyer_phone, MemberBenefits::numberProven($gift)]);
    }

    public function test_another_recipient_does_not_replace_a_buyer_whose_number_is_not_matched_yet(): void
    {
        $other = ['customer_name' => 'UJI Ibu Siti', 'customer_phone' => '081277990812'];
        $checkout = function (): OnlineOrder {
            $order = $this->checkoutOrder('081200550403');

            return app(OnlineOrderFulfillment::class)->confirmWebsiteOrder($order, $order->revision, OrderActor::user($this->staff));
        };
        $check = function (OnlineOrder $order, bool $proven = false): void {
            $order->refresh();
            $this->assertSame(['UJI Penerima Sintetis', '6281200550403', '081277990812', $proven], [$order->buyer_name, $order->buyer_phone, $order->customer_phone, MemberBenefits::numberProven($order)]);
            $this->assertSame(['6281200550403', '6281200550403'], [$this->served($order)->member->phone, $order->customer->phone]);
        };
        $link = fn (OnlineOrder $order, array $recipient) => $this->post(route('orders.customer.submit', $order->customer_token_encrypted),
            $recipient + ['fulfillment' => 'pickup', 'packaging' => 'no_paperbag', 'payment_preference' => 'transfer'])->assertSessionHasNoErrors();

        // The customer on the order link, and after the payment as a request that staff approve.
        $link($order = $checkout(), $other);
        $check($order);
        $requests = app(OnlineOrderChangeRequests::class);
        $order = $requests->submit($this->payInFull($checkout()), $other);
        $check($requests->approve($order, $order->revision, $this->staff, $order->changeRequests()->sole()->id));
        // Staff in Data penerima, also on an order they made: there the number is from the chat.
        $order = $checkout();
        $check(app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, $other));
        $order = $this->v2Order('pickup', ['customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => '081200550403']);
        $check(app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, $other), proven: true);
        // A number the customer typed on the link first, and then somebody else.
        $order = $this->v2Order(null);
        $link($order, ['customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => '081200550403']);
        $link($order, $other);
        $check($order);

        // Staff correct a mistyped number: one person, as on the link.
        foreach ([['customer_phone' => '081277990812'], ['customer_name' => 'UJI Nama Benar', 'customer_phone' => '081200550430']] as $corrected) {
            $order = $checkout();
            $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, $corrected);
            $this->assertSame([null, $corrected['customer_phone']], [$order->buyer_phone, $order->buyerPhone()]);
        }
    }

    public function test_a_number_matched_with_the_chat_stays_the_buyers_also_under_the_same_name(): void
    {
        $order = $this->v2Order('pickup', ['customer_name' => 'UJI Budi', 'customer_phone' => '081200550403']);
        $order = app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, null, '081200550403');
        $this->post(route('orders.customer.submit', $order->customer_token_encrypted), ['customer_name' => 'UJI Budi', 'customer_phone' => '081277990812',
            'fulfillment' => 'pickup', 'packaging' => 'no_paperbag', 'payment_preference' => 'transfer'])->assertSessionHasNoErrors();
        $this->assertSame(['6281200550403', '081277990812', true], [$order->refresh()->buyer_phone, $order->customer_phone, MemberBenefits::numberProven($order)]);
        // One name, so the title does not call them two people.
        $this->assertNull($order->otherBuyerLabel());
    }

    public function test_an_approved_change_asks_the_app_before_the_order_is_locked(): void
    {
        // The order link has used up its few numbers; that limit is the customer's, not of the staff who approve.
        config(['orders.member_benefits.checkout_numbers' => 0]);
        $order = $this->v2Order('pickup', ['customer_name' => 'UJI Pemesan Sintetis', 'customer_phone' => '0800 0000 0109']);
        $order->forceFill(['preparation_status' => 'preparing'])->save();
        $requests = app(OnlineOrderChangeRequests::class);
        $order = $requests->submit($order, ['customer_phone' => self::BUYER, 'packaging' => 'paperbag']);
        $this->assertSame([], $this->asked);
        // `app()` checks for every question that no order is locked.
        $approve = fn (OnlineOrder $order) => $this->actingAs($this->staff)->post(route('admin.orders.v2.change-requests.decide', [$order, $order->changeRequests()->where('status', 'pending')->sole()->id, 'approve']), ['revision' => $order->revision]);
        $approve($order)->assertSessionHas('order_notice.message', 'Perubahan diterapkan ke pesanan. Paperbag gratis.');
        $this->assertSame([[self::BUYER_DIGITS], 'gold'], [$this->asked, $order->refresh()->packaging_benefit]);
        // Free already: the next approval does not say it again.
        $approve($requests->submit($order, ['customer_note' => 'Sintetis']))->assertSessionHas('order_notice.message', 'Perubahan diterapkan ke pesanan.');
    }

    public function test_the_customer_staff_choose_for_a_new_order_is_its_buyer(): void
    {
        $this->v2Order(null);
        $buyer = Customer::create(['name' => 'UJI Pemesan Sintetis', 'phone' => self::BUYER_DIGITS]);
        $create = fn (?array $recipient): OnlineOrder => app(CreateOnlineOrder::class)->handle($this->staff, $this->orderLines, $recipient, null, ['customer_id' => $buyer->id])[0];
        $recipient = ['customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => self::RECIPIENT, 'fulfillment' => 'pickup', 'packaging' => 'paperbag'];

        // Someone else receives it: the points, chats and the tier's free paperbag are the chosen customer's.
        $gift = $create($recipient);
        $this->assertSame(['UJI Pemesan Sintetis', self::BUYER_DIGITS, $buyer->id, 'gold'], [$gift->buyer_name, $gift->buyer_phone, $gift->customer_id, $gift->packaging_benefit]);
        $this->assertSame(self::BUYER_DIGITS, $this->served($gift)->member->phone);
        // For themselves: one person.
        $this->assertFalse($create(['customer_name' => 'UJI Pemesan Sintetis', 'customer_phone' => self::BUYER] + $recipient)->hasOtherBuyer());

        // The recipient comes later through the link; the chat with the link already goes to the customer.
        $link = fn (OnlineOrder $order, array $data) => $this->post(route('orders.customer.submit', $order->customer_token_encrypted), $data + ['payment_preference' => 'transfer'] + $recipient)->assertSessionHasNoErrors();
        $later = $create(null);
        $page = $this->actingAs($this->staff)->get(route('admin.orders.show', $later))->assertOk()->assertSee('Pemesan UJI Pemesan Sintetis · Penerima belum diisi');
        $this->assertStringContainsString('wa.me/'.self::BUYER_DIGITS, $page->getContent());
        $link($later, []);
        $this->assertSame([self::RECIPIENT, self::BUYER_DIGITS, true], [$later->refresh()->customer_phone, $later->buyer_phone, MemberBenefits::numberProven($later)]);
        $own = $create(null);
        $link($own, ['customer_name' => 'UJI Pemesan Sintetis', 'customer_phone' => self::BUYER]);
        $this->assertSame([false, true], [$own->refresh()->hasOtherBuyer(), MemberBenefits::numberProven($own)]);
    }

    public function test_a_chosen_customer_with_a_new_number_is_reached_on_that_one(): void
    {
        $this->v2Order(null);
        $siti = Customer::create(['name' => 'UJI Siti', 'phone' => '6281200550403']);
        $create = fn (?array $recipient): OnlineOrder => app(CreateOnlineOrder::class)->handle($this->staff, $this->orderLines, $recipient, null, ['customer_id' => $siti->id])[0];
        $link = function (OnlineOrder $order, string $name, string $phone): OnlineOrder {
            $this->post(route('orders.customer.submit', $order->customer_token_encrypted), ['customer_name' => $name, 'customer_phone' => $phone,
                'fulfillment' => 'pickup', 'packaging' => 'no_paperbag', 'payment_preference' => 'transfer'])->assertSessionHasNoErrors();

            return $order->refresh();
        };
        $check = function (OnlineOrder $order, bool $proven) use ($siti): void {
            $this->assertSame([null, '081277990812', $siti->id, $proven], [$order->buyer_phone, $order->buyerPhone(), $order->customer_id, MemberBenefits::numberProven($order)]);
        };

        // Staff type it with her own name: only the new number is asked about at the App.
        $check($create(['customer_name' => 'uji siti', 'customer_phone' => '081277990812', 'fulfillment' => 'pickup', 'packaging' => 'paperbag']), true);
        $this->assertSame(['6281277990812'], $this->asked);
        // She types it on the link, where a number proves nothing; or staff do in Data penerima.
        $check($link($create(null), 'UJI Siti Aminah', '081277990812'), false);
        $order = $create(null);
        $check(app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, ['customer_name' => 'UJI Siti', 'customer_phone' => '081277990812']), true);

        // The same when it takes staff two steps, or when somebody else was the recipient before.
        $update = fn (OnlineOrder $order, array $data): OnlineOrder => app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, $data);
        $numberFirst = $update($create(null), ['customer_phone' => '081277990812']);
        $this->assertSame(['6281200550403', '081277990812'], [$numberFirst->buyer_phone, $numberFirst->customer_phone], 'whose number it is, is not known yet');
        $check($update($numberFirst, ['customer_name' => 'UJI Siti']), true);
        $check($link($update($create(null), ['customer_name' => 'UJI Orang Lain', 'customer_phone' => '081299990000']), 'UJI Siti', '081277990812'), false);
        // Her name alone does not take away the only number the order has.
        $nameOnly = $update($create(null), ['customer_name' => 'UJI Siti']);
        $this->assertSame(['6281200550403', null], [$nameOnly->buyer_phone, $nameOnly->customer_phone]);
        $check($update($nameOnly, ['customer_phone' => '081277990812']), true);
        // Her name over somebody else's number: that number is still the other person's, so hers stays the one for the chats.
        $gift = $update($create(null), ['customer_name' => 'UJI Orang Lain', 'customer_phone' => '081299990000']);
        $named = $update($gift, ['customer_name' => 'UJI Siti']);
        $this->assertSame(['6281200550403', '081299990000'], [$named->buyer_phone, $named->customer_phone]);
        $check($update($named, ['customer_phone' => '081277990812']), true);
        foreach (['6281299990000', '81299990000', '+62 812-9999-0000'] as $written) {
            $gift = $update($create(null), ['customer_name' => 'UJI Orang Lain', 'customer_phone' => '081299990000']);
            $this->assertSame('6281200550403', $link($gift, 'UJI Siti', $written)->buyer_phone, 'the same number written as '.$written);
        }

        // Another name is another person, also with a number that looks like hers.
        foreach (['081277990812', '081200550404'] as $phone) {
            $gift = $link($create(null), 'UJI Orang Lain', $phone);
            $this->assertSame(['6281200550403', $phone, true], [$gift->buyer_phone, $gift->customer_phone, MemberBenefits::numberProven($gift)]);
        }
        // Matched with the chat, or with her points on the order: the number stays hers.
        $order = $create(null);
        $matched = app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, 'UJI Siti', '081200550403');
        $this->assertSame('6281200550403', $link($matched, 'UJI Siti', '081277990812')->buyer_phone);
        $member = Customer::create(['name' => 'UJI Pemesan Sintetis', 'phone' => self::BUYER_DIGITS]);
        $order = app(CreateOnlineOrder::class)->handle($this->staff, $this->orderLines, null, null, ['customer_id' => $member->id])[0];
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40])->assertSessionHas('order_notice.type', 'success');
        $order = $link($order->refresh(), 'UJI Pemesan Sintetis', '081277990812');
        $this->assertSame(self::BUYER_DIGITS, $order->buyer_phone);
        // Also after the points went back, until somebody changes the recipient again.
        $order = $update(app(MemberRedemptions::class)->release($order, $order->revision, $this->staff), ['customer_name' => 'UJI Pemesan Sintetis', 'customer_phone' => '081277990812', 'customer_note' => 'Sintetis']);
        $this->assertSame([self::BUYER_DIGITS, 'Sintetis'], [$order->buyer_phone, $order->customer_note]);

        // An ongkir typed in the same save is the new number's member's.
        $renewed = Customer::create(['name' => 'UJI Rina', 'phone' => '6281200550499']);
        $order = app(CreateOnlineOrder::class)->handle($this->staff, $this->orderLines, null, null, ['customer_id' => $renewed->id])[0];
        [$this->asked, $data] = [[], ['customer_name' => 'UJI Rina', 'customer_phone' => self::BUYER, 'fulfillment' => 'local_delivery', 'shipping_fee' => '15000.00', 'shipping_payer' => 'added_to_transfer']];
        Cache::flush();
        $order = $update($order, $data);
        $this->assertSame(['store_free', [self::BUYER_DIGITS]], [$order->shipping_payer, $this->asked]);

        // The first order model knows one person only.
        config(['orders.v2_enabled' => false]);
        $first = $create(['customer_name' => 'UJI Orang Lain', 'customer_phone' => '081277990812', 'fulfillment' => 'pickup', 'packaging' => 'no_paperbag']);
        $this->assertSame([false, null, $siti->id], [$first->isV2(), $first->buyer_phone, $first->customer_id]);
    }

    public function test_the_order_belongs_to_the_buyers_customer_record(): void
    {
        $order = $this->checkoutOrder(self::RECIPIENT);
        $order = app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, 'UJI Pemesan Sintetis', self::BUYER);
        $buyer = $order->customer;
        $this->assertSame([self::BUYER_DIGITS, 'UJI Pemesan Sintetis'], [$buyer->phone, $buyer->name]);
        $this->assertSame(0, Customer::where('phone', self::RECIPIENT_DIGITS)->count(), 'a recipient who did not order is not a customer');
        // Handed over: the recipient's address is not saved as the buyer's.
        $order->forceFill(['fulfillment' => 'intercity', 'address' => 'Jl. Sintetis No. 9'])->save();
        app(RememberCustomer::class)->rememberAddress($order);
        $this->assertSame(0, $buyer->addresses()->count());
        // Nor offered: the buyer's own addresses are not where this parcel goes.
        $buyer->addresses()->create(['type' => 'intercity', 'label' => 'Rumah Sintetis', 'address' => 'Jl. Pemesan No. 1', 'postcode' => '94111']);
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('id="pelanggan"', false)->assertDontSee('Rumah Sintetis')->assertDontSee('Simpan alamat ini sebagai');

        // Known only by number: linked to a customer who has it, never a new one without a name.
        $this->review(425000);
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1', 'buyer_phone' => '080000000303']))->assertSessionHasNoErrors();
        $unknown = OnlineOrder::latest('id')->first();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.confirm-website', $unknown), ['revision' => $unknown->revision])->assertSessionHas('order_notice.type', 'success');
        $this->assertNull($unknown->refresh()->customer_id);
        $this->get(route('admin.orders.show', $unknown))->assertSee('Nama belum diisi · 080000000303')->assertSee('Isi nama pemesan dulu.')->assertDontSee('Simpan sebagai pelanggan baru');
    }

    public function test_removing_a_customers_data_covers_what_they_ordered_and_what_was_sent_to_them(): void
    {
        $order = $this->giftOrder();
        $order->forceFill(['lifecycle' => 'completed', 'stage' => OnlineOrder::STAGE_COMPLETED, 'closed_at' => now()])->save();
        $recipient = Customer::create(['name' => 'UJI Penerima Sintetis', 'phone' => self::RECIPIENT_DIGITS]);

        // The recipient asks: their data goes, the buyer stays.
        app(AnonymizeCustomer::class)->handle($recipient, $this->orderOwner);
        $order->refresh();
        $this->assertSame([null, null, self::BUYER_DIGITS], [$order->customer_phone, $order->address, $order->buyer_phone]);
        // Then the buyer asks.
        app(AnonymizeCustomer::class)->handle($order->customer, $this->orderOwner);
        $this->assertSame([null, null, null], [$order->refresh()->buyer_phone, $order->buyer_name, $order->member_phone_proof]);

        // Someone known only by number when they ordered a gift, and a customer since.
        $this->review(425000);
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1', 'buyer_phone' => '080000000303']))->assertSessionHasNoErrors();
        $unlinked = OnlineOrder::latest('id')->first();
        $later = Customer::create(['name' => 'UJI Pemesan Nomor', 'phone' => '6280000000303']);
        $this->assertThrows(fn () => app(AnonymizeCustomer::class)->handle($later, $this->orderOwner), OrderActionNotAllowed::class, 'masih punya pesanan yang berjalan');
        $unlinked->forceFill(['lifecycle' => 'completed', 'stage' => OnlineOrder::STAGE_COMPLETED, 'closed_at' => now()])->save();
        app(AnonymizeCustomer::class)->handle($later, $this->orderOwner);
        $this->assertSame([null, null], [$unlinked->refresh()->buyer_phone, $unlinked->customer_phone]);
        $this->assertNull($this->served($unlinked)->member->phone);
    }

    public function test_a_recipient_who_was_first_taken_for_the_customer_leaves_no_name_behind(): void
    {
        // The recipient was linked before the buyer was known: the history names nobody, and an older note goes with them.
        $order = $this->v2Order('pickup', ['customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => self::RECIPIENT]);
        $recipient = $order->customer;
        $this->assertSame('Pelanggan baru tersimpan', $order->events()->where('kind', 'customer_linked')->sole()->note);
        $order->events()->where('kind', 'customer_linked')->update(['note' => 'Pelanggan baru tersimpan: UJI Penerima Sintetis']);
        $order = app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, 'UJI Pemesan Sintetis', self::BUYER);
        $order->forceFill(['lifecycle' => 'completed', 'stage' => OnlineOrder::STAGE_COMPLETED, 'closed_at' => now()])->save();

        app(AnonymizeCustomer::class)->handle($recipient, $this->orderOwner);
        $this->assertSame([AnonymizeCustomer::NAME, 'Pelanggan baru tersimpan'], $order->events()->where('kind', 'customer_linked')->pluck('note')->all());
        $this->assertSame([self::BUYER_DIGITS, 'UJI Pemesan Sintetis'], [$order->refresh()->buyer_phone, $order->customer->name]);
    }

    public function test_removing_one_of_two_customers_with_the_same_number_leaves_the_others_order(): void
    {
        $this->v2Order(null);
        [$father, $mother, $moved] = array_map(fn (array $row) => Customer::create($row), [
            ['name' => 'UJI Bapak', 'phone' => self::BUYER_DIGITS], ['name' => 'UJI Ibu', 'phone' => self::BUYER_DIGITS], ['name' => 'UJI Zaki', 'phone' => '6281277990812'],
        ]);
        $gift = function (Customer $chosen): OnlineOrder {
            $order = app(CreateOnlineOrder::class)->handle($this->staff, $this->orderLines, ['customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => self::RECIPIENT,
                'fulfillment' => 'pickup', 'packaging' => 'no_paperbag'], null, ['customer_id' => $chosen->id])[0];
            $this->assertSame(self::BUYER_DIGITS, $order->buyer_phone);
            $order->forceFill(['lifecycle' => 'completed', 'stage' => OnlineOrder::STAGE_COMPLETED, 'closed_at' => now()])->save();

            return $order;
        };
        $hers = $gift($mother);
        $his = $gift($father);
        // Staff moved this one to a customer with another number: the number on it is still the father's.
        $elsewhere = $gift($father);
        $elsewhere = app(OnlineOrderCustomers::class)->link($elsewhere, $elsewhere->revision, $this->staff, $moved->id);
        $this->assertSame([OnlineOrderCustomers::CHOSEN, OnlineOrderCustomers::CHOSEN], $elsewhere->events()->where('kind', 'customer_linked')->pluck('note')->all(), 'the history does not name them');

        app(AnonymizeCustomer::class)->handle($father, $this->orderOwner);
        $this->assertSame([self::BUYER_DIGITS, 'UJI Ibu', self::RECIPIENT], [$hers->refresh()->buyer_phone, $hers->buyer_name, $hers->customer_phone]);
        $this->assertSame([null, null], [$his->refresh()->buyer_phone, $elsewhere->refresh()->buyer_phone]);
        $this->assertSame([OnlineOrderCustomers::CHOSEN], $hers->events()->where('kind', 'customer_linked')->pluck('note')->all());
    }

    /** An order staff made for the buyer from the chat, sent to somebody else. */
    private function giftOrder(): OnlineOrder
    {
        $order = $this->v2Order('pickup', ['customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => self::RECIPIENT]);

        return app(OnlineOrderDetails::class)->setBuyer($order, $order->revision, $this->staff, 'UJI Pemesan Sintetis', self::BUYER);
    }

    /** A website checkout with one number, as the customer typed it. */
    private function checkoutOrder(string $phone): OnlineOrder
    {
        $this->review(425000);
        $this->post(route('cart.checkout'), $this->form(['customer_phone' => $phone]))->assertSessionHasNoErrors();

        return OnlineOrder::latest('id')->first();
    }

    private function url(OnlineOrder $order): string
    {
        return route('admin.orders.v2.buyer', $order);
    }

    private function buyer(OnlineOrder $order, array $overrides = []): array
    {
        return $overrides + ['revision' => $order->revision, '_section' => 'pemesan', 'buyer_name' => 'UJI Pemesan Sintetis', 'buyer_phone' => self::BUYER];
    }

    private function served(OnlineOrder $order): object
    {
        return $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');
    }

    private function review(int $price): void
    {
        $brand = Brand::firstOrCreate(['name' => 'E2E Brand Sintetis'], ['is_active' => true]);
        $category = Category::firstOrCreate(['name' => 'EDP']);
        $product = Product::create([
            'brand_id' => $brand->id, 'category_id' => $category->id, 'name' => 'Oud Sintetis '.uniqid(), 'description' => 'Sintetis.', 'base_price' => $price,
            'gender' => 'Unisex', 'is_active' => true, 'availability_status' => 'available', 'availability_source' => 'qammaris_app',
        ]);
        $id = ProductVariant::create(['product_id' => $product->id, 'volume' => 50, 'price' => $price, 'sku' => 'MEMBER03-'.uniqid(), 'stock' => 5, 'is_active' => true])->id;
        $this->withSession(['cart' => [$id => ['variant_id' => $id, 'quantity' => 1]]])->get(route('cart.checkout.show'))->assertOk();
    }

    private function form(array $overrides = []): array
    {
        return array_replace([
            'customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => self::RECIPIENT, 'delivery' => 'pickup', 'packaging' => 'no_paperbag', 'payment_preference' => 'transfer',
            'checkout_quote' => session('checkout_quote'), 'checkout_key' => session('checkout_key'),
        ], $overrides);
    }

    private function app(HttpRequest $request)
    {
        // Only the test's own transaction: the App is never asked while an order is locked.
        $this->assertSame(1, DB::transactionLevel(), $request->url());
        $body = json_decode($request->body() ?: '[]', true) ?? [];
        $member = ($body['phone'] ?? null) === self::BUYER_DIGITS;
        if (str_ends_with($request->url(), '/members/benefits')) {
            $this->asked[] = $body['phone'];
            if ($body['phone'] === PhoneNumber::normalize(self::UNANSWERED)) {
                return Http::response('', 503);
            }

            return Http::response(['data' => ['member' => $member, 'tier' => $member ? 'gold' : null,
                'free_local_shipping' => ['eligible' => $member, 'min_spend' => $member ? 300000 : null], 'free_paperbag' => ['eligible' => $member, 'min_spend' => $member ? 300000 : null]]]);
        }
        if (str_ends_with($request->url(), '/members/wallet')) {
            return Http::response(['data' => $member ? ['member' => true, 'name' => 'UJI Pemesan Sintetis', 'tier' => 'gold',
                'points' => ['balance' => 200 - $this->held, 'applied' => $this->held, 'rupiah_per_point' => 250], 'vouchers' => []] : ['member' => false]]);
        }
        if (str_ends_with($request->url(), '/member-redemption') && $request->method() === 'PUT') {
            $this->held = $body['points'];

            return Http::response(['data' => ['points' => $body['points'], 'points_discount' => $body['points'] * 250, 'vouchers' => [], 'voucher_discount' => 0,
                'discount' => $body['points'] * 250, 'balance_after' => 200 - $body['points']]]);
        }

        if (str_ends_with($request->url(), '/member-redemption') && $request->method() === 'DELETE') {
            $this->held = 0;

            return Http::response(['data' => ['released' => true, 'balance_after' => 200]]);
        }

        return Http::response('', 503);
    }
}
