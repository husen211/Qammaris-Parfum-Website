<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderPayment;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderApi\OrderApiSchema;
use App\Support\OrderApi\OrderSerializer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/** POS-02 (Owner 2026-12-02, ADR-063): Majoo leaves the payment flow when `orders.majoo_cashier` is turned off. */
class MajooCutoverSwitchTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_the_switch_defaults_to_off_after_the_move_to_qammaris_pos(): void
    {
        $this->assertFalse(config('orders.majoo_cashier'));
    }

    public function test_switch_on_still_requires_the_majoo_check_and_records_majoo(): void
    {
        config(['orders.majoo_cashier' => true]);
        $order = $this->v2Order('pickup');
        $this->actingAs($this->orderOwner);
        $this->get(route('admin.orders.show', $order))->assertSee('data-paid-open', false)->assertSee('Sudah dicatat di kasir (Majoo)');

        $this->pay($order)->assertSessionHasErrors(['recorded_in_majoo' => 'Catat dulu pembayaran ini di kasir (Majoo), lalu tandai lunas.']);
        $this->assertSame(0, OnlineOrderPayment::count());

        $this->pay($order, ['recorded_in_majoo' => '1'])->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame(['paid', 'majoo', true], [$order->payment_status, $order->payment_confirmation_source, $order->recorded_in_majoo]);
        // The finished Pembayaran step shows its one-line summary.
        $this->get(route('admin.orders.show', $order))->assertSee('Lunas Rp 400.000 · Transfer bank · Majoo');
    }

    public function test_switch_off_marks_paid_without_majoo_and_never_sets_the_flag(): void
    {
        config(['orders.majoo_cashier' => false]);
        $order = $this->v2Order('pickup');
        $this->actingAs($this->orderOwner);

        $page = $this->get(route('admin.orders.show', $order))->assertOk();
        $page->assertSee('data-paid-open', false)->assertSee('Bukti pembayaran sudah dicek')->assertDontSee('Majoo');
        $this->assertSame(1, substr_count($page->getContent(), 'required data-paid-check'), 'Only the proof check is left in the dialog');

        // A page opened before the cutover may still post the old checkbox: it is ignored, never stored.
        $this->pay($order, ['recorded_in_majoo' => '1'])->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame(['paid', 'proof_in_chat', false], [$order->payment_status, $order->payment_confirmation_source, $order->recorded_in_majoo]);
        $this->assertSame('proof_in_chat', OnlineOrderPayment::sole()->confirmation_source);
        $this->get(route('admin.orders.show', $order))->assertSee('Lunas')->assertDontSee('Majoo');

        // The API still sends the field the App reads for orders paid before the switch.
        $api = OrderSerializer::order($order->fresh());
        $this->assertFalse($api['payment']['recorded_in_majoo']);
        $this->assertSame('proof_in_chat', $api['payment']['confirmation_source']);
        $this->assertSame([], OrderApiSchema::errors(json_decode(json_encode($api)), 'Order'));
    }

    public function test_switch_off_refuses_majoo_as_a_new_confirmation_source(): void
    {
        config(['orders.majoo_cashier' => false]);
        $order = $this->v2Order('pickup');

        $this->actingAs($this->orderOwner)->pay($order, ['confirmation_source' => 'majoo'])->assertSessionHasErrors('confirmation_source');
        $this->assertSame(0, OnlineOrderPayment::count());
    }

    public function test_an_order_paid_in_majoo_before_the_switch_keeps_its_flag_and_history(): void
    {
        config(['orders.majoo_cashier' => true]); // the Majoo cashier flow (before the move to Qammaris POS)
        $order = $this->v2Order('pickup');
        $this->actingAs($this->orderOwner);
        $this->pay($order, ['recorded_in_majoo' => '1'])->assertSessionHas('order_notice.type', 'success');

        config(['orders.majoo_cashier' => false]);
        $page = $this->get(route('admin.orders.show', $order))->assertOk();
        // The "already in Majoo" hints are gone; the old ledger entry keeps its Majoo source.
        $page->assertSee('Lunas Rp 400.000 · Transfer bank')->assertDontSee('Majoo')->assertDontSee('name="recorded_in_majoo"', false);
        $this->assertSame('majoo', OnlineOrderPayment::sole()->confirmation_source);

        // Saving the recipient form no longer posts the flag and must not clear it.
        $order->refresh();
        $this->patch(route('admin.orders.v2.details', $order), [
            'revision' => $order->revision, '_section' => 'detail', 'customer_name' => 'E2E Siti Rahma', 'customer_phone' => '081234567890',
            'fulfillment' => 'pickup', 'address' => '', 'postcode' => '', 'packaging' => 'no_paperbag', 'customer_note' => '', 'staff_note' => 'Ambil sore',
        ])->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame(['Ambil sore', true], [$order->staff_note, $order->recorded_in_majoo]);
        $this->assertTrue(OrderSerializer::order($order)['payment']['recorded_in_majoo']);
    }

    public function test_the_legacy_order_form_hides_majoo_and_keeps_the_flag_after_the_switch(): void
    {
        config(['orders.majoo_cashier' => true]); // the Majoo cashier flow (before the move to Qammaris POS)
        config(['orders.v2_enabled' => false]);
        $super = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        $this->actingAs($super)->post(route('admin.orders.store'), ['items' => [['variant_id' => $this->legacyOffer()->id, 'quantity' => 1]], 'fill_customer' => 1] + $this->legacyDetails())
            ->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame(OnlineOrder::STATE_LEGACY, $order->state_model);
        $order->forceFill(['recorded_in_majoo' => true])->save();

        $this->get(route('admin.orders.show', $order))->assertSee('Tercatat di Majoo')->assertSee('Sudah dicatat di Majoo');

        config(['orders.majoo_cashier' => false]);
        $this->get(route('admin.orders.show', $order))->assertOk()->assertDontSee('Majoo');
        $this->patch(route('admin.orders.update', $order), $this->legacyDetails(['revision' => $order->fresh()->revision, 'courier_booked_by' => 'admin', 'staff_note' => 'Catatan baru']))
            ->assertSessionHas('success');
        $this->assertSame(['Catatan baru', true], [$order->fresh()->staff_note, $order->fresh()->recorded_in_majoo]);
    }

    private function pay(OnlineOrder $order, array $extra = [])
    {
        return $this->post(route('admin.orders.v2.payments', $order), ['revision' => $order->fresh()->revision, 'amount' => '400000', 'payment_method' => 'transfer'] + $extra);
    }

    private function legacyOffer()
    {
        $brand = Brand::create(['name' => 'Legacy brand', 'is_active' => true]);
        $category = Category::create(['name' => 'EDP']);
        $product = Product::create([
            'name' => 'Legacy scent', 'brand_id' => $brand->id, 'category_id' => $category->id, 'description' => 'Synthetic',
            'fragrance_notes' => ['top' => [], 'middle' => [], 'base' => []], 'gender' => 'Unisex', 'base_price' => 200000,
            'publication_status' => 'published', 'is_active' => true, 'availability_source' => 'manual', 'availability_status' => 'available',
            'availability_checked_at' => now(),
        ]);

        return $product->variants()->create(['volume' => 100, 'price' => 200000, 'stock' => 0, 'is_active' => true]);
    }

    private function legacyDetails(array $overrides = []): array
    {
        return array_merge(['customer_name' => 'Synthetic Customer', 'customer_phone' => '081234567890', 'fulfillment' => 'local_delivery',
            'address' => 'Patokan sintetis', 'packaging' => 'no_paperbag', 'customer_note' => ''], $overrides);
    }
}
