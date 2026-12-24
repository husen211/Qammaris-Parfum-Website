<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOnlineOrder;
use App\Actions\Orders\MemberRedemptions;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Models\ProductVariant;
use App\Models\RestockRequest;
use App\Models\StorePaymentAccount;
use App\Models\User;
use App\Support\RestockRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** STOCK-01 (Owner 2026-12-18): the cart and checkout refuse a quantity above Qammaris App stock. Synthetic data. */
class CheckoutStockTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://api.qammarisapp.test/api/public/v1';

    /** @var array<string, ?int> App UUID => shelf stock the fake App answers */
    private array $shelf = [];

    private bool $appDown = false;

    private ?array $rawAnswer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        RateLimiter::clear('checkout-min|127.0.0.1');
        config([
            'orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true, 'orders.stock_check' => true,
            'qammaris_app.base_url' => self::BASE, 'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        Http::fake([self::BASE.'/products/stock' => function (Request $request) {
            if ($this->appDown) {
                return Http::response(['message' => 'down'], 500);
            }
            if ($this->rawAnswer !== null) {
                return Http::response($this->rawAnswer);
            }

            return Http::response(['data' => array_map(fn ($id) => ['id' => $id, 'stock_qty' => $this->shelf[$id] ?? null], $request['ids'])]);
        }]);
    }

    public function test_adding_above_stock_is_refused_without_showing_the_number(): void
    {
        $variant = $this->variant('Oud Sintetis', 5);

        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 5])->assertOk();
        $refused = $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 1])
            ->assertStatus(422)->assertJson(['success' => false, 'message' => 'Stok tidak cukup.']);
        $this->assertStringNotContainsString('5', (string) $refused->json('message'));
        $this->assertSame(5, session("cart.{$variant->id}.quantity"));
        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Api-Key', 'synthetic-website-key')
            && $request['ids'] === [$this->uuid($variant)]);
    }

    public function test_stock_zero_says_sold_out(): void
    {
        $variant = $this->variant('Musk Sintetis', 0);

        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 1])
            ->assertStatus(422)->assertJson(['message' => 'Stok habis.']);
        $this->assertNull(session('cart'));
    }

    public function test_raising_above_stock_is_refused_and_lowering_is_always_allowed(): void
    {
        $variant = $this->variant('Amber Sintetis', 5);
        $this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 6]]]);

        // Stock fell below what is already in the cart: the page marks it and checkout stays closed.
        $this->get(route('cart.index'))->assertOk()->assertSee('Stok tidak cukup')->assertSee('Kurangi jumlah produk yang stoknya tidak cukup.')
            ->assertDontSee(route('cart.checkout.show'));
        $this->putJson(route('cart.update', $variant->id), ['quantity' => 7])->assertStatus(422)->assertJson(['message' => 'Stok tidak cukup.']);
        $this->get(route('cart.checkout.show'))->assertRedirect(route('cart.index'))->assertSessionHas('error', 'Stok tidak cukup. Kurangi jumlah di keranjang.');

        $this->putJson(route('cart.update', $variant->id), ['quantity' => 5])->assertOk();
        $this->get(route('cart.index'))->assertOk()->assertDontSee('Stok tidak cukup')->assertSee(route('cart.checkout.show'));
        $this->putJson(route('cart.update', $variant->id), ['quantity' => 6])->assertStatus(422);
    }

    public function test_the_order_is_refused_when_stock_falls_after_the_review(): void
    {
        $variant = $this->variant('Citrus Sintetis', 5);
        $this->review([$variant->id => 5]);
        $this->shelf[$this->uuid($variant)] = 4;

        $this->post(route('cart.checkout'), $this->form())->assertRedirect(route('cart.index'))
            ->assertSessionHas('error', 'Stok tidak cukup. Kurangi jumlah di keranjang.');
        $this->assertSame(0, OnlineOrder::count());

        $this->shelf[$this->uuid($variant)] = 5;
        $this->post(route('cart.checkout'), $this->form())->assertRedirect();
        $this->assertSame(5, OnlineOrder::sole()->items->sole()->quantity);
    }

    public function test_what_the_customer_typed_comes_back_after_they_fixed_the_cart(): void
    {
        $variant = $this->variant('Neroli Sintetis', 2);
        $this->review([$variant->id => 2]);
        $this->shelf[$this->uuid($variant)] = 1;
        $typed = ['customer_name' => 'Pembeli Balik Lagi', 'delivery' => 'intercity', 'customer_address' => 'Jl. Uji Sintetis No. 7, dekat masjid', 'customer_note' => 'Titip di satpam'];
        $this->post(route('cart.checkout'), $typed + $this->form())->assertRedirect(route('cart.index'));
        $this->assertSame(0, OnlineOrder::count());

        // The cart is fixed over several requests, and the checkout still opens on what was typed; the way to pay too.
        $this->get(route('cart.index'))->assertOk()->assertDontSee('Pembeli Balik Lagi');
        $this->get(route('cart.checkout.show'))->assertRedirect(route('cart.index'));
        $this->putJson(route('cart.update', $variant->id), ['quantity' => 1])->assertOk();
        $this->get(route('cart.checkout.show'))->assertOk()->assertSee('value="Pembeli Balik Lagi"', false)->assertSee('Jl. Uji Sintetis No. 7, dekat masjid')
            ->assertSee('Titip di satpam')->assertSee('name="delivery" value="intercity" checked', false);

        // Once only: a later visit starts empty again, and nothing is left behind after an order.
        $this->get(route('cart.checkout.show'))->assertOk()->assertDontSee('Pembeli Balik Lagi');
        $this->post(route('cart.checkout'), $typed + $this->form())->assertRedirect();
        $this->assertSame('Pembeli Balik Lagi', OnlineOrder::sole()->customer_name);
        $this->assertNull(session('checkout_typed'));
    }

    public function test_a_product_taken_off_sale_during_checkout_keeps_what_was_typed(): void
    {
        $gone = $this->variant('Vetiver Sintetis', 5);
        $other = $this->variant('Iris Sintetis', 5);
        $this->review([$gone->id => 1, $other->id => 1]);
        $gone->product->update(['availability_status' => 'sold_out']);

        $this->post(route('cart.checkout'), ['customer_name' => 'Pembeli Balik Lagi'] + $this->form())->assertRedirect(route('cart.index'))
            ->assertSessionHas('error', 'Tinjau keranjang: hanya produk Tersedia yang dapat dipesan.');
        session()->forget("cart.{$gone->id}");
        $this->get(route('cart.checkout.show'))->assertOk()->assertSee('value="Pembeli Balik Lagi"', false);
    }

    public function test_confirmed_orders_and_checked_drafts_hold_their_quantity_unchecked_drafts_and_packed_orders_do_not(): void
    {
        $this->payNow();
        $variant = $this->variant('Rose Sintetis', 5);
        $this->review([$variant->id => 3]);
        $this->post(route('cart.checkout'), $this->payForm())->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertTrue($order->items->sole()->stock_checked);

        // STOCK-02: a draft the customer may pay before Konfirmasi holds 3: 2 left.
        $this->assertCanAdd($variant, 2);

        // Held a little past the ORD-15 deadline (the sweep runs every 5 minutes), then no longer, even if never cancelled.
        $order->forceFill(['created_at' => now()->subHours(49), 'payment_due_at' => now()->subMinute()])->save();
        $this->assertCanAdd($variant, 2);
        $order->forceFill(['payment_due_at' => now()->subMinutes(20)])->save();
        $this->assertCanAdd($variant, 5);
        $order->forceFill(['created_at' => now(), 'lifecycle' => 'cancelled'])->save();
        $this->assertCanAdd($variant, 5);

        // Without a deadline (sweep off, or ongkir still open) a checked draft holds for 48 hours from its creation.
        $order->forceFill(['lifecycle' => 'draft', 'payment_due_at' => null, 'shipping_fee' => null])->save();
        $this->assertCanAdd($variant, 2);
        $order->forceFill(['created_at' => now()->subHours(49)])->save();
        $this->assertCanAdd($variant, 5);

        // Money came in (paid, or part of it): held until staff confirm; refunded in full: no longer.
        $order->forceFill(['payment_status' => 'paid'])->save();
        $this->assertCanAdd($variant, 2);
        $order->forceFill(['payment_status' => 'refund_pending'])->save();
        $order->payments()->create(['type' => 'payment', 'amount' => 100000, 'basis' => 'manual', 'method' => 'transfer', 'recorded_by' => User::factory()->create()->id]);
        $this->assertCanAdd($variant, 2);
        $order->payments()->create(['type' => 'refund', 'amount' => 100000, 'basis' => 'manual', 'method' => 'transfer', 'recorded_by' => User::factory()->create()->id]);
        $this->assertCanAdd($variant, 5);

        // A draft nobody checked that cannot be paid yet holds nothing; Konfirmasi checks it.
        $order->forceFill(['payment_status' => 'unpaid', 'created_at' => now()])->save();
        $order->items()->update(['stock_checked' => false, 'quantity' => 3]);
        $this->assertFalse($order->fresh()->customerCanPay());
        $this->assertCanAdd($variant, 5);
        // MEMBER-03: unless Qammaris App is still asked about its points; then the goods wait for this customer.
        $order->forceFill(['member_redemption_pending' => MemberRedemptions::customerRequest(40, [])])->save();
        $this->assertCanAdd($variant, 2);
        $order->forceFill(['member_redemption_pending' => null])->save();

        // Confirmed by staff, still on the shelf: 3 held, 2 left.
        $order->forceFill(['lifecycle' => 'active', 'preparation_status' => 'not_started', 'handover_status' => 'pending'])->save();
        $this->assertCanAdd($variant, 2);
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 3])->assertStatus(422);

        // Keep with goods set aside: the App already took them off the shelf.
        $order->forceFill(['keep_status' => 'active', 'keep_stock_confirmed_at' => now()])->save();
        $this->assertCanAdd($variant, 5);

        // Packed: the App already took them off the shelf, so the shelf count alone decides.
        $order->forceFill(['keep_status' => null, 'keep_stock_confirmed_at' => null, 'preparation_status' => 'packed'])->save();
        $this->assertCanAdd($variant, 5);

        // W3: a legacy (ORD-01) order left "active" never holds bottles.
        $order->forceFill(['preparation_status' => 'not_started'])->save();
        $this->assertCanAdd($variant, 2);
        OnlineOrder::query()->whereKey($order->id)->update(['state_model' => OnlineOrder::STATE_LEGACY]);
        $this->assertCanAdd($variant, 5);
    }

    public function test_when_the_app_cannot_answer_or_the_switch_is_off_nothing_is_refused(): void
    {
        $variant = $this->variant('Vanilla Sintetis', 1);
        $this->appDown = true;
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 3])->assertOk();
        $this->get(route('cart.checkout.show'))->assertOk();

        $this->appDown = false;
        config(['orders.stock_check' => false]);
        $sent = count(Http::recorded());
        $this->putJson(route('cart.update', $variant->id), ['quantity' => 4])->assertOk();
        $this->get(route('cart.index'))->assertOk()->assertDontSee('Stok tidak cukup');
        $this->assertCount($sent, Http::recorded(), 'switch off: the App is not asked');
    }

    public function test_products_not_linked_to_the_app_are_not_checked(): void
    {
        $variant = $this->variant('Manual Sintetis', null, linked: false);

        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 9])->assertOk();
        Http::assertNothingSent();
    }

    public function test_an_app_answer_in_another_shape_is_not_trusted_and_refuses_nothing(): void
    {
        $variant = $this->variant('Kayu Sintetis', 1);
        $this->rawAnswer = ['data' => [['id' => $this->uuid($variant), 'stock_qty' => -3]]];

        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 2])->assertOk();
    }

    public function test_a_cart_of_more_than_fifty_linked_products_is_still_checked(): void
    {
        $cart = [];
        foreach (range(1, 51) as $n) {
            $variant = $this->variant('Sintetis '.$n, 2);
            $cart[$variant->id] = ['variant_id' => $variant->id, 'quantity' => 1];
        }
        $cart[$variant->id]['quantity'] = 3;

        $this->withSession(['cart' => $cart])->get(route('cart.checkout.show'))->assertRedirect(route('cart.index'));
        Http::assertSentCount(2);
    }

    public function test_checked_quantities_of_two_or_more_are_paid_without_an_admin_stock_check(): void
    {
        $this->payNow();
        $variant = $this->variant('Bayar Sintetis', 5);
        $this->review([$variant->id => 3]);
        $page = $this->get(route('cart.checkout.show'))->assertOk()->getContent();
        $this->assertStringContainsString('data-needs-check="0"', $page);
        $this->assertStringNotContainsString('Stok dicek admin dulu', $page);

        $this->post(route('cart.checkout'), $this->payForm())->assertSessionHasNoErrors()->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertTrue($order->payableBeforeConfirmation());
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()
            ->assertSee('0123-01-000000-50-1')->assertDontSee('Menunggu admin cek stok');
    }

    public function test_manual_products_and_the_switch_off_keep_the_admin_stock_check_for_two_or_more(): void
    {
        $this->payNow();
        $manual = $this->variant('Manual Bayar Sintetis', null, linked: false);
        $this->review([$manual->id => 2]);
        $this->assertStringContainsString('data-needs-check="1"', $this->get(route('cart.checkout.show'))->getContent());
        $this->post(route('cart.checkout'), $this->payForm())->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertFalse($order->payableBeforeConfirmation());
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()->assertSee('Menunggu admin cek stok');

        config(['orders.stock_check' => false]);
        $linked = $this->variant('Saklar Mati Sintetis', 5);
        $this->review([$linked->id => 2]);
        $this->assertStringContainsString('data-needs-check="1"', $this->get(route('cart.checkout.show'))->getContent());
    }

    public function test_two_customers_cannot_both_be_offered_payment_for_the_last_bottles(): void
    {
        $this->payNow();
        $variant = $this->variant('Terakhir Sintetis', 5);
        $this->review([$variant->id => 5]);
        $this->post(route('cart.checkout'), $this->payForm())->assertRedirect();
        $this->assertTrue(OnlineOrder::sole()->payableBeforeConfirmation());

        // The second customer's cart already refuses the same bottles; the order is refused as well.
        session()->forget(['cart', 'checkout_quote', 'checkout_key']);
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 1])->assertStatus(422)->assertJson(['message' => 'Stok habis.']);
        $this->assertSame(1, OnlineOrder::count());
    }

    /** STOCK-04 (Owner 2026-12-24): the last bottle is in someone else's order while the catalog still says Tersedia. */
    public function test_a_customer_refused_the_last_bottle_can_ask_to_be_told(): void
    {
        config(['orders_api.waitlist_enabled' => true]);
        $variant = $this->variant('Oud Sintetis', 1);
        $this->actingAs($this->staff());
        $order = $this->activeOrder($variant, 1);
        auth()->logout();
        $page = route('products.show', $variant->product->slug);
        $ask = fn () => $this->post(route('products.restock-request', $variant->product->slug), ['name' => 'Sandi', 'whatsapp' => '080000000188']);
        $this->get($page)->assertOk()->assertSee('data-add-to-cart', false)->assertSee('Tersedia juga di')->assertDontSee('Kabari saya jika sudah ready');
        $ask()->assertSessionHas('restock_status', 'available');

        // Refused: this browser reads the sold-out page, also while the App cannot answer.
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 1])->assertStatus(422)->assertExactJson(['success' => false, 'message' => 'Stok habis.', 'sold_out' => true]);
        foreach ([false, true] as $this->appDown) {
            $this->get($page)->assertOk()->assertSee('data-detail-availability="sold_out"', false)->assertSeeInOrder(['Habis', 'Kabari saya jika sudah ready'])
                ->assertDontSee('data-add-to-cart', false)->assertDontSee('data-sticky-cart', false)->assertDontSee('data-detail-store', false);
        }
        $ask()->assertSessionHas('restock_status', 'saved');
        $this->assertSame(RestockRequests::LAST_BOTTLE_TAKEN, json_decode(RestockRequest::sole()->body, true)['data']['note'], 'the App still counts the bottle, so staff read why');
        $this->get($page)->assertSee('Permintaan tercatat')->assertSee('data-detail-availability="sold_out"', false);

        // Another browser was not refused; the product itself is unchanged.
        $this->appDown = false;
        $this->flushSession();
        $this->get($page)->assertSee('data-add-to-cart', false);

        // Refused again, then the other order is cancelled: the bottle is offered as before.
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 1])->assertStatus(422);
        $order->forceFill(['lifecycle' => 'cancelled'])->save();
        $this->get($page)->assertSee('data-add-to-cart', false)->assertDontSee('Kabari saya jika sudah ready');
        $ask()->assertSessionHas('restock_status', 'available');

        // Some left, only not enough: nothing to wait for, so the page keeps its button.
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 2])->assertStatus(422)->assertJson(['message' => 'Stok tidak cukup.', 'sold_out' => false]);
        $this->get($page)->assertSee('data-add-to-cart', false);
    }

    public function test_an_order_placed_while_the_app_is_down_keeps_the_admin_stock_check(): void
    {
        $this->payNow();
        $variant = $this->variant('App Mati Sintetis', 2);
        $this->appDown = true;
        $this->review([$variant->id => 16]);
        $this->assertStringContainsString('data-needs-check="1"', $this->get(route('cart.checkout.show'))->getContent());
        $this->post(route('cart.checkout'), $this->payForm())->assertRedirect();

        $order = OnlineOrder::sole();
        $this->assertFalse($order->items->sole()->stock_checked);
        $this->assertFalse($order->payableBeforeConfirmation());
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()
            ->assertSee('Menunggu admin cek stok')->assertDontSee('0123-01-000000-50-1');

        // The App coming back, or the switch changing later, never re-decides an order already made.
        $this->appDown = false;
        config(['orders.stock_check' => false]);
        $this->assertFalse($order->fresh()->payableBeforeConfirmation());
    }

    public function test_the_decision_is_saved_on_the_order_and_survives_a_switch_change(): void
    {
        $this->payNow();
        $variant = $this->variant('Tetap Bayar Sintetis', 5);
        $this->review([$variant->id => 2]);
        $this->post(route('cart.checkout'), $this->payForm())->assertRedirect();

        config(['orders.stock_check' => false]);
        $variant->product->externalIdentities()->delete();
        $this->assertTrue(OnlineOrder::sole()->fresh()->payableBeforeConfirmation());
    }

    public function test_staff_raising_a_checked_quantity_brings_the_admin_stock_check_back(): void
    {
        $this->payNow();
        $variant = $this->variant('Naik Sintetis', 5);
        $this->review([$variant->id => 2]);
        $this->post(route('cart.checkout'), $this->payForm())->assertRedirect();
        $order = OnlineOrder::sole();
        $line = $order->items->sole();
        $staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();

        app(ChangeOnlineOrder::class)->handle($order, $order->revision, $staff, [['line_id' => $line->line_id, 'variant_id' => $variant->id, 'quantity' => 1]], ['fulfillment' => 'pickup']);
        $this->assertTrue($line->fresh()->stock_checked);

        $order = $order->fresh();
        app(ChangeOnlineOrder::class)->handle($order, $order->revision, $staff, [['line_id' => $line->line_id, 'variant_id' => $variant->id, 'quantity' => 6]], ['fulfillment' => 'pickup']);
        $this->assertFalse($line->fresh()->stock_checked);
        $this->assertFalse($order->fresh()->payableBeforeConfirmation());
    }

    /** Owner 2026-12-24: the shelf can hold more than the system says, so staff get a number and are never stopped. */
    public function test_staff_read_the_app_stock_and_an_order_above_it_is_still_made(): void
    {
        $variant = $this->variant('Rak Lebih Sintetis', 2);
        $soldOut = $this->variant('Rak Kosong Sintetis', 0);
        $manual = $this->variant('Rak Manual Sintetis', null, linked: false);
        $asked = route('admin.orders.product-stock', ['variants' => [$variant->id, $soldOut->id, $manual->id]]);
        $this->getJson($asked)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'customer']))->getJson($asked)->assertForbidden();

        $this->actingAs($this->staff());
        $answer = $this->getJson($asked)->assertOk()->assertExactJson(['stock' => [
            (string) $variant->id => ['stock' => 2, 'held' => 0, 'free' => 2],
            (string) $soldOut->id => ['stock' => 0, 'held' => 0, 'free' => 0],
        ]]);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->get(route('admin.orders.create'))->assertOk()->assertSee('data-stock-url="'.route('admin.orders.product-stock').'"', false);

        $this->post(route('admin.orders.store'), ['items' => [['variant_id' => $variant->id, 'quantity' => 3], ['variant_id' => $soldOut->id, 'quantity' => 1]]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([3, 1], OnlineOrder::sole()->items->pluck('quantity')->all());
    }

    public function test_the_staff_number_counts_other_orders_and_never_the_order_being_changed(): void
    {
        $variant = $this->variant('Rak Bersama Sintetis', 5);
        $this->actingAs($this->staff());
        $orders = array_map(fn (int $quantity) => $this->activeOrder($variant, $quantity), [3, 1]);
        $numbers = fn (?OnlineOrder $order = null) => $this->getJson(route('admin.orders.product-stock', array_filter(['variants' => [$variant->id], 'order' => $order?->id])))
            ->assertOk()->json('stock.'.$variant->id);

        // A new order: 4 of the 5 are promised to the two orders.
        $this->assertSame(['stock' => 5, 'held' => 4, 'free' => 1], $numbers());
        // Changing the first one: only the other order counts.
        $this->assertSame(['stock' => 5, 'held' => 1, 'free' => 4], $numbers($orders[0]));
        $this->get(route('admin.orders.v2.edit', $orders[0]))->assertOk()
            ->assertSee('data-stock-url="'.route('admin.orders.product-stock', ['order' => $orders[0]->id]).'"', false);

        // Packed: its 3 bottles left the App shelf (5 became 2) and stay its own.
        $orders[0]->forceFill(['preparation_status' => 'packed'])->save();
        $this->shelf[$this->uuid($variant)] = 2;
        $this->assertSame(['stock' => 2, 'held' => 1, 'free' => 4], $numbers($orders[0]->fresh()));
    }

    public function test_staff_get_no_number_when_the_app_cannot_answer_or_the_switch_is_off(): void
    {
        $variant = $this->variant('Rak Diam Sintetis', 1);
        $this->actingAs($this->staff());
        $url = route('admin.orders.product-stock', ['variants' => [$variant->id]]);

        $this->appDown = true;
        $this->assertSame('{"stock":{}}', $this->getJson($url)->assertOk()->getContent());
        $this->appDown = false;
        config(['orders.stock_check' => false]);
        $this->assertSame('{"stock":{}}', $this->getJson($url)->assertOk()->getContent());
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
    }

    private function activeOrder(ProductVariant $variant, int $quantity): OnlineOrder
    {
        $this->post(route('admin.orders.store'), ['items' => [['variant_id' => $variant->id, 'quantity' => $quantity]], 'fill_customer' => 1,
            'customer_name' => 'Pembeli Sintetis', 'customer_phone' => '080000000101', 'fulfillment' => 'pickup', 'packaging' => 'no_paperbag'])->assertSessionHasNoErrors();
        $order = OnlineOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('active', $order->lifecycle);

        return $order;
    }

    private function payNow(): void
    {
        config([
            'orders.shipping_quotes.enabled' => true,
            'services.biteship.key' => 'biteship_test.synthetic', 'services.biteship.base_url' => 'https://api.biteship.com',
        ]);
        StorePaymentAccount::create(['bank_name' => 'BRI', 'account_number' => '0123-01-000000-50-1', 'account_holder' => 'Qammaris Perfumes', 'created_by' => User::factory()->create()->id])
            ->forceFill(['verified_at' => now()])->save();
    }

    private function payForm(): array
    {
        return [
            'customer_name' => 'Pembeli Sintetis', 'customer_phone' => '080000000101', 'delivery' => 'pickup', 'shipping_option' => 'pickup',
            'packaging' => 'paperbag', 'payment_preference' => 'transfer',
            'checkout_quote' => session('checkout_quote'), 'checkout_key' => session('checkout_key'),
        ];
    }

    private function assertCanAdd(ProductVariant $variant, int $quantity): void
    {
        session()->forget('cart');
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => $quantity])->assertOk();
        session()->forget('cart');
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => $quantity + 1])->assertStatus(422);
        session()->forget('cart');
    }

    private function review(array $lines): void
    {
        $cart = [];
        foreach ($lines as $id => $quantity) {
            $cart[$id] = ['variant_id' => $id, 'quantity' => $quantity];
        }
        $this->withSession(['cart' => $cart])->get(route('cart.checkout.show'))->assertOk();
    }

    private function form(): array
    {
        return [
            'customer_name' => 'Pembeli Sintetis', 'customer_phone' => '080000000101', 'delivery' => 'pickup',
            'customer_address' => 'Tidak dipakai', 'packaging' => 'paperbag', 'payment_preference' => 'qris',
            'shipping_payment' => 'added_to_transfer', 'checkout_quote' => session('checkout_quote'), 'checkout_key' => session('checkout_key'),
        ];
    }

    private function uuid(ProductVariant $variant): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $variant->product_id);
    }

    private function variant(string $name, ?int $shelf, bool $linked = true): ProductVariant
    {
        $brand = Brand::firstOrCreate(['name' => 'Brand Sintetis'], ['is_active' => true]);
        $category = Category::firstOrCreate(['name' => 'EDP']);
        $product = Product::create([
            'brand_id' => $brand->id, 'category_id' => $category->id, 'name' => $name, 'description' => 'Sintetis.',
            'base_price' => 100000, 'gender' => 'Unisex', 'is_active' => true, 'publication_status' => Product::PUBLICATION_PUBLISHED,
            'availability_status' => 'available', 'availability_source' => $linked ? 'qammaris_app' : null,
            'availability_checked_at' => now(),
        ]);
        $variant = ProductVariant::create(['product_id' => $product->id, 'volume' => 50, 'price' => 100000, 'sku' => 'STK-'.uniqid(), 'stock' => 5, 'is_active' => true]);
        if ($linked) {
            $product->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => $this->uuid($variant)]);
            $this->shelf[$this->uuid($variant)] = $shelf;
        }

        return $variant;
    }
}
