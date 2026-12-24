<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderAdjustments;
use App\Actions\Orders\OnlineOrderDetails;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\InquiryWhatsApp;
use App\Support\OnlineOrderMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * PAPERBAG-01 (Owner 2026-12-24): as at the kasir, the paperbag is free for a member whose tier has it (Gold and up)
 * once the goods reach that tier's minimum. Both come from the App's tier settings.
 */
class MemberPaperbagTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    /** Synthetic numbers. */
    private const GOLD = '080000000101';

    private const PLATINUM = '080000000102';

    private const DIAMOND = '080000000103';

    private const GOLD_TOO = '080000000104';

    private const SILVER = '080000000105';

    private const STRANGER = '080000000199';

    private User $staff;

    /** What the App says about a free paperbag; `false` = an App that does not send it yet, null = the App is down. */
    private array|false|null $paperbag = ['eligible' => true, 'min_spend' => 300000];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        foreach (['checkout-min', 'shipping-quote-min'] as $limit) {
            RateLimiter::clear($limit.'|127.0.0.1');
        }
        config([
            'orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true, 'orders.member_benefits.enabled' => true,
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        $tiers = ['6280000000101' => 'gold', '6280000000102' => 'platinum', '6280000000103' => 'diamond', '6280000000104' => 'gold', '6280000000105' => 'silver'];
        Http::fake(function (HttpRequest $request) use ($tiers) {
            if (! str_contains($request->url(), '/members/benefits') || $this->paperbag === null) {
                return Http::response('', 503);
            }
            $tier = $tiers[$request->data()['phone']] ?? null;
            $has = $tier !== null && $tier !== 'silver';

            return Http::response(['data' => [
                'member' => $tier !== null, 'tier' => $tier, 'free_local_shipping' => ['eligible' => false, 'min_spend' => null],
            ] + ($this->paperbag === false ? [] : ['free_paperbag' => $has ? $this->paperbag : ['eligible' => false, 'min_spend' => null]])]);
        });
    }

    public function test_a_gold_members_paperbag_is_free_at_the_checkout_and_everywhere_the_order_is_shown(): void
    {
        // Alpha 2 × 150.000 + Beta 1 × 100.000 = Rp400.000, minimum Rp300.000.
        $this->checkout();
        $this->get(route('cart.checkout.show'))->assertSee('data-benefit-url="'.route('cart.checkout.paperbag').'"', false)->assertSee('+ Rp 4.000');
        $answer = $this->benefit('0800 0000 0101');
        $this->assertSame(['benefit' => 'Benefit Gold'], $answer->json());
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));

        $order = $this->order(['customer_phone' => self::GOLD]);
        $this->assertSame(['paperbag', '0.00', 'gold', '400000.00'], [$order->packaging, $order->packaging_fee, $order->packaging_benefit, $order->customerTotal()]);
        $this->assertSame(1, $this->lookups(), 'the order uses the answer the page showed');

        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()->assertSeeInOrder(['Paperbag', 'Benefit Gold', 'Gratis', 'Rp 400.000']);
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()->assertSee('Gratis (Benefit Gold)');
        $this->assertStringContainsString('Paperbag: Gratis (Benefit Gold)', app(InquiryWhatsApp::class)->websiteOrderMessage($order));
        $this->assertStringContainsString('Paperbag: Gratis (Benefit Gold)', app(OnlineOrderMessages::class)->paymentInstructions($order));
    }

    public function test_the_minimum_the_tier_and_the_app_decide(): void
    {
        // Exactly the minimum is enough; one rupiah more in the App's setting is not reached.
        foreach ([[400000, 'Benefit Platinum', '0.00'], [400001, null, '4000.00']] as [$minimum, $benefit, $fee]) {
            Cache::flush();
            $this->paperbag = ['eligible' => true, 'min_spend' => $minimum];
            $this->checkout();
            $this->assertSame(['benefit' => $benefit], $this->benefit(self::PLATINUM)->json());
            $this->assertSame($fee, $this->order(['customer_phone' => self::PLATINUM])->packaging_fee);
        }

        $this->paperbag = ['eligible' => true, 'min_spend' => 0];
        foreach ([self::SILVER, self::STRANGER] as $phone) {
            $this->checkout();
            $this->assertSame(['benefit' => null], $this->benefit($phone)->json());
            $order = $this->order(['customer_phone' => $phone]);
            $this->assertSame(['4000.00', null, '404000.00'], [$order->packaging_fee, $order->packaging_benefit, $order->customerTotal()]);
        }

        // An App that is down, does not send it yet, or sends something else: the usual price, and the order is made.
        foreach ([null, false, ['eligible' => true, 'min_spend' => null], ['eligible' => true, 'min_spend' => '0'], ['eligible' => 'yes', 'min_spend' => 0]] as $index => $answer) {
            Cache::flush();
            $this->paperbag = $answer;
            $this->checkout();
            $this->assertSame(['benefit' => null], $this->benefit(self::GOLD)->json(), 'answer '.$index);
            $this->assertSame('4000.00', $this->order(['customer_phone' => self::GOLD])->packaging_fee, 'answer '.$index);
        }
    }

    public function test_without_a_paperbag_nothing_is_free_and_nothing_is_kept(): void
    {
        $this->checkout();
        $order = $this->order(['customer_phone' => self::GOLD, 'packaging' => 'no_paperbag']);
        $this->assertSame(['0.00', null, null], [$order->packaging_fee, $order->packaging_benefit, $order->packagingBenefitLabel()]);
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()->assertDontSee('Benefit Gold');
    }

    public function test_a_paperbag_shown_as_free_stays_free_for_this_checkout_only(): void
    {
        $this->checkout();
        $this->assertSame('Benefit Gold', $this->benefit(self::GOLD)->json('benefit'));

        // The App's answer changes while the customer fills in the rest: the order costs what the page said.
        $this->paperbag = ['eligible' => true, 'min_spend' => 900000];
        $this->travel(11)->minutes();
        $this->assertSame('0.00', $this->order(['customer_phone' => self::GOLD])->packaging_fee);
        $this->assertSame(1, $this->lookups());

        // Another checkout asks again.
        $this->checkout();
        $this->assertNull($this->benefit(self::GOLD)->json('benefit'));
        $this->assertSame('4000.00', $this->order(['customer_phone' => self::GOLD])->packaging_fee);
    }

    public function test_one_checkout_asks_for_three_numbers(): void
    {
        $this->checkout();
        $answers = array_map(fn (string $phone) => $this->benefit($phone)->json('benefit'), [self::GOLD, self::PLATINUM, self::DIAMOND, self::GOLD_TOO, self::GOLD]);
        $this->assertSame(['Benefit Gold', 'Benefit Platinum', 'Benefit Diamond', null, 'Benefit Gold'], $answers);
        $this->assertSame(3, $this->lookups());
        $this->assertSame('4000.00', $this->order(['customer_phone' => self::GOLD_TOO])->packaging_fee);
        $this->assertSame(3, $this->lookups());
    }

    public function test_the_check_needs_a_number_a_cart_and_the_switch(): void
    {
        $this->postJson(route('cart.checkout.paperbag'), ['phone' => self::GOLD])->assertStatus(409)->assertExactJson(['benefit' => null]);
        $this->checkout();
        $this->postJson(route('cart.checkout.paperbag'))->assertStatus(422);
        $this->assertNull($this->benefit('12')->json('benefit'));
        $this->assertSame(0, $this->lookups());

        config(['orders.member_benefits.enabled' => false]);
        $this->benefit(self::GOLD)->assertNotFound();
        $this->get(route('cart.checkout.show'))->assertOk()->assertDontSee('data-benefit-url', false)->assertSee('+ Rp 4.000');
        $this->assertSame('4000.00', $this->order(['customer_phone' => self::GOLD])->packaging_fee);
        $this->assertSame(0, $this->lookups());
    }

    public function test_an_order_staff_make_has_it_and_a_later_change_can_reach_the_minimum(): void
    {
        $order = $this->memberOrder();
        $this->assertSame(['0.00', 'gold', '400000.00'], [$order->packaging_fee, $order->packaging_benefit, $order->customerTotal()]);

        // Minimum Rp500.000: the paperbag is charged, until Ubah pesanan brings the goods there.
        Cache::flush();
        $this->paperbag = ['eligible' => true, 'min_spend' => 500000];
        $order = $this->memberOrder();
        $this->assertSame(['4000.00', null, '404000.00'], [$order->packaging_fee, $order->packaging_benefit, $order->customerTotal()]);
        $this->actingAs($this->staff)->get(route('admin.orders.v2.edit', $order))->assertOk()->assertViewHas('paperbag', ['goods' => 400000, 'free_from' => 500000]);

        $this->change($order, ['API Beta' => 2]);
        $this->assertSame(['0.00', 'gold', '500000.00'], [$order->refresh()->packaging_fee, $order->packaging_benefit, $order->customerTotal()]);
        $this->assertStringContainsString('total Rp 404.000 → Rp 500.000', $order->events()->where('kind', 'order_changed')->value('note'));
        $this->assertSame('Paperbag gratis (Benefit Gold)', $order->events()->reorder('id', 'desc')->value('note'));

        // Like a free ongkir it is not charged again when the goods go down; choosing it anew starts over.
        $this->get(route('admin.orders.v2.edit', $order))->assertOk()->assertViewHas('paperbag', null);
        $this->change($order, ['API Beta' => 1]);
        $this->assertSame(['0.00', '400000.00'], [$order->refresh()->packaging_fee, $order->customerTotal()]);
        $order = $this->save($order, ['packaging' => 'no_paperbag']);
        $this->assertSame(['0.00', null], [$order->packaging_fee, $order->packaging_benefit]);
        $order = $this->save($order, ['packaging' => 'paperbag']);
        $this->assertSame(['4000.00', null], [$order->packaging_fee, $order->packaging_benefit]);
    }

    public function test_the_goods_are_counted_after_discounts(): void
    {
        // Rp400.000 less Rp150.000 = Rp250.000, below the minimum: the paperbag chosen then is charged.
        $order = $this->memberOrder(['packaging' => 'no_paperbag']);
        $order = app(OnlineOrderAdjustments::class)->request($order, $order->revision, $this->staff, '-150000', 'Potongan uji sintetis');
        $order = $this->save($order, ['packaging' => 'paperbag']);
        $this->assertSame(['4000.00', '254000.00'], [$order->packaging_fee, $order->customerTotal()]);
        $this->actingAs($this->staff)->get(route('admin.orders.v2.edit', $order))->assertViewHas('paperbag', ['goods' => 250000, 'free_from' => 300000]);

        // A discount given after the paperbag was free leaves it free.
        $order = $this->memberOrder();
        $order = app(OnlineOrderAdjustments::class)->request($order, $order->revision, $this->staff, '-150000', 'Potongan uji sintetis');
        $this->assertSame(['0.00', 'gold', '250000.00'], [$order->packaging_fee, $order->packaging_benefit, $order->customerTotal()]);
    }

    public function test_the_number_on_the_order_decides_also_after_staff_correct_it(): void
    {
        $order = $this->memberOrder(['customer_phone' => self::STRANGER]);
        $this->assertSame('4000.00', $order->packaging_fee);
        // Staff ask as many numbers as they need.
        foreach (['080000000196', '080000000197', '080000000198', self::STRANGER] as $phone) {
            $order = $this->save($order, ['customer_phone' => $phone]);
            $this->assertSame('4000.00', $order->packaging_fee, $phone);
        }
        $order = $this->save($order, ['customer_phone' => self::DIAMOND]);
        $this->assertSame(['0.00', 'Benefit Diamond'], [$order->packaging_fee, $order->packagingBenefitLabel()]);
        // A free paperbag is not charged again for a corrected number.
        $order = $this->save($order, ['customer_phone' => self::STRANGER]);
        $this->assertSame(['0.00', 'Benefit Diamond'], [$order->packaging_fee, $order->packagingBenefitLabel()]);
    }

    public function test_a_customer_fills_in_the_order_link(): void
    {
        $order = $this->v2Order(null);
        $this->fillIn($order, self::GOLD);
        $this->assertSame(['paperbag', '0.00', 'gold'], [$order->refresh()->packaging, $order->packaging_fee, $order->packaging_benefit]);

        // Three different numbers for one order, like one checkout.
        $order = $this->v2Order(null);
        foreach (['080000000196', '080000000197', '080000000198'] as $phone) {
            $this->fillIn($order, $phone);
        }
        $before = $this->lookups();
        $this->fillIn($order, self::GOLD);
        $this->assertSame([self::GOLD, '4000.00'], [$order->refresh()->customer_phone, $order->packaging_fee]);
        $this->assertSame($before, $this->lookups());
    }

    public function test_once_money_came_in_only_another_paperbag_choice_moves_the_price(): void
    {
        $order = $this->paidV2Order('pickup', ['packaging' => 'paperbag', 'customer_phone' => self::STRANGER]);
        $this->assertSame(['4000.00', 'paid'], [$order->packaging_fee, $order->payment_status]);
        $order = $this->save($order, ['customer_phone' => self::GOLD]);
        $this->assertSame(['4000.00', null, 'paid'], [$order->packaging_fee, $order->packaging_benefit, $order->payment_status]);

        // A paperbag a Super Admin adds for a member who already paid costs nothing more.
        $paid = $this->paidV2Order('pickup', ['customer_phone' => self::GOLD]);
        $paid = app(OnlineOrderDetails::class)->updateByAdmin($paid, $paid->revision, $this->orderOwner, ['packaging' => 'paperbag']);
        $this->assertSame(['0.00', 'gold', 'paid'], [$paid->packaging_fee, $paid->packaging_benefit, $paid->payment_status]);
    }

    public function test_an_app_that_does_not_answer_leaves_a_free_paperbag_free(): void
    {
        $order = $this->memberOrder();
        Cache::flush();
        $this->paperbag = null;
        $order = $this->save($order, ['customer_phone' => self::PLATINUM]);
        $this->change($order, ['API Beta' => 3]);
        $this->assertSame(['0.00', 'gold'], [$order->refresh()->packaging_fee, $order->packaging_benefit]);
    }

    /** Opens a new checkout for the synthetic cart: 2 × Rp150.000 + 1 × Rp100.000. */
    private function checkout(): void
    {
        RateLimiter::clear('checkout-min|127.0.0.1');
        RateLimiter::clear('shipping-quote-min|127.0.0.1');
        if ($this->orderLines === []) {
            $this->v2Order(null);
        }
        $cart = [];
        foreach ($this->orderLines as $id => $quantity) {
            $cart[$id] = ['variant_id' => $id, 'quantity' => $quantity];
        }
        $this->flushSession();
        $this->withSession(['cart' => $cart])->get(route('cart.checkout.show'))->assertOk();
    }

    private function benefit(string $phone)
    {
        return $this->postJson(route('cart.checkout.paperbag'), ['phone' => $phone]);
    }

    private function order(array $overrides = []): OnlineOrder
    {
        $this->post(route('cart.checkout'), array_replace([
            'customer_name' => 'UJI Member Sintetis', 'customer_phone' => self::GOLD, 'delivery' => 'pickup', 'packaging' => 'paperbag',
            'payment_preference' => 'transfer', 'checkout_quote' => session('checkout_quote'), 'checkout_key' => session('checkout_key'),
        ], $overrides))->assertRedirect()->assertSessionHasNoErrors();

        return OnlineOrder::latest('id')->firstOrFail();
    }

    /** An order staff made from chat, with every detail filled in. */
    private function memberOrder(array $details = []): OnlineOrder
    {
        return $this->v2Order('pickup', $details + ['customer_name' => 'UJI Member Sintetis', 'customer_phone' => self::GOLD, 'packaging' => 'paperbag']);
    }

    private function save(OnlineOrder $order, array $data): OnlineOrder
    {
        return app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, $data);
    }

    /** @param  array<string, int>  $quantities  product name => new quantity */
    private function change(OnlineOrder $order, array $quantities): void
    {
        $lines = $order->items()->get()->map(fn ($item) => ['line_id' => $item->line_id, 'variant_id' => $item->variant_id, 'quantity' => $quantities[$item->product_name] ?? $item->quantity])->all();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.change', $order), ['revision' => $order->revision, 'fulfillment' => 'pickup', 'items' => $lines])
            ->assertSessionHas('order_change');
    }

    private function fillIn(OnlineOrder $order, string $phone): void
    {
        $this->post(route('orders.customer.submit', $order->customer_token_encrypted), [
            'customer_name' => 'UJI Member Sintetis', 'customer_phone' => $phone, 'delivery' => 'pickup', 'fulfillment' => 'pickup', 'address' => '', 'customer_address' => '',
            'packaging' => 'paperbag', 'customer_note' => '', 'payment_preference' => 'transfer',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function lookups(): int
    {
        return Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), '/members/benefits'))->count();
    }
}
