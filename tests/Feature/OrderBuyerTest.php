<?php

namespace Tests\Feature;

use App\Actions\Orders\AnonymizeCustomer;
use App\Actions\Orders\MemberBenefits;
use App\Actions\Orders\MemberRedemptions;
use App\Actions\Orders\OnlineOrderChangeRequests;
use App\Actions\Orders\OnlineOrderDetails;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Actions\Orders\RememberCustomer;
use App\Exceptions\InvalidOrderTransition;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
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
        $this->get(route('cart.checkout.show'))->assertOk()->assertSee('Kirim ke orang lain')
            ->assertSeeInOrder(['id="buyer-number"', 'hidden', 'Nomor WhatsApp Anda'], false);

        // Ticked without a number: refused, and the field stays open with what was typed elsewhere.
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1']))
            ->assertSessionHasErrors(['buyer_phone' => 'Isi nomor WhatsApp Anda sebelum melanjutkan.']);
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
            ->assertSeeInOrder(['Data penerima', 'UJI Penerima Sintetis', self::RECIPIENT, 'Pemesan', '080000000101']);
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
            ->assertSeeInOrder(['id="pemesan"', 'Member Gold', 'UJI Pemesan Sintetis · 080000000101', 'Chat pemesan di WhatsApp', 'Sama dengan penerima', 'id="detail"', 'UJI Penerima Sintetis · '.self::RECIPIENT], false);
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
        $this->assertStringContainsString('Nama: UJI Penerima Sintetis', $messages->staffGroupV2($order, 'https://example.test'));

        // The list names both, and finds the order by the buyer's name or number, typed as 08… or +62….
        foreach (['UJI Pemesan', '0800-0000-0101', '+62 800 0000 0101', self::RECIPIENT] as $search) {
            $this->get(route('admin.orders.index', ['search' => $search]))->assertOk()->assertSee($order->code)->assertSee('Pemesan UJI Pemesan Sintetis');
        }
        $this->get(route('admin.orders.index', ['search' => '080000000999']))->assertDontSee($order->code);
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
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('id="pemesan"', false)->assertDontSee('data-buyer-form', false);
        $this->post($this->url($order), $this->buyer($order, ['buyer_phone' => '080000000303']))
            ->assertSessionHas('order_notice.message', 'Pemesan tidak dapat diubah setelah pesanan diserahkan atau ditutup. Hubungi Super Admin.');
        $this->assertSame(self::BUYER_DIGITS, $order->refresh()->buyer_phone);

        $this->actingAs($this->orderOwner)->get(route('admin.orders.show', $order))->assertSee('data-buyer-form', false);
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
            ->assertSeeInOrder(['Poin &amp; voucher member', 'Customer chat dari', '080000000101', '?', 'Ya', 'Bukan'], false)
            ->assertDontSee('data-member-balance', false)->assertDontSee('name="points"', false);
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 10])
            ->assertSessionHas('order_notice.message', MemberRedemptions::NUMBER_UNPROVEN);

        $this->post($this->url($order), ['revision' => $order->revision, '_section' => 'poin-member', 'buyer_name' => '', 'buyer_phone' => $order->buyerPhone()])
            ->assertRedirect(route('admin.orders.show', $order).'#poin-member')->assertSessionHas('order_notice.message', 'Nomor pemesan cocok.');
        $order->refresh();
        $this->assertFalse($order->hasOtherBuyer());
        $this->assertSame('Nomor pemesan cocok dengan chat', $order->events()->where('kind', 'buyer_updated')->sole()->note);
        $this->get(route('admin.orders.show', $order))->assertSee('data-member-balance', false)->assertDontSee('data-member-ask', false);

        // The checkout is still waiting for its confirmation: points already go on it.
        $this->assertSame('draft', $order->lifecycle);
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('-10000.00', $order->refresh()->memberRedemption()->amount);

        // Somebody who is no member is not asked about.
        $this->get(route('admin.orders.show', $this->checkoutOrder(self::RECIPIENT)))->assertDontSee('data-member-redemption', false);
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
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-member-number-changed', false);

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

        // Not matched with the chat yet: correcting the number corrects whose order it is.
        $typed = $this->checkoutOrder(self::BUYER);
        $typed = app(OnlineOrderDetails::class)->updateByAdmin($typed, $typed->revision, $this->staff, ['customer_phone' => self::RECIPIENT]);
        $this->assertSame([null, self::RECIPIENT], [$typed->buyer_phone, $typed->buyerPhone()]);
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

        // Known only by number: linked to a customer who has it, never a new one without a name.
        $this->review(425000);
        $this->post(route('cart.checkout'), $this->form(['other_buyer' => '1', 'buyer_phone' => '080000000303']))->assertSessionHasNoErrors();
        $unknown = OnlineOrder::latest('id')->first();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.confirm-website', $unknown), ['revision' => $unknown->revision])->assertSessionHas('order_notice.type', 'success');
        $this->assertNull($unknown->refresh()->customer_id);
        $this->get(route('admin.orders.show', $unknown))->assertSee('Nama belum diisi · 080000000303')->assertDontSee('Simpan sebagai pelanggan baru');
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
        $body = json_decode($request->body() ?: '[]', true) ?? [];
        $member = ($body['phone'] ?? null) === self::BUYER_DIGITS;
        if (str_ends_with($request->url(), '/members/benefits')) {
            $this->asked[] = $body['phone'];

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

        return Http::response('', 503);
    }
}
