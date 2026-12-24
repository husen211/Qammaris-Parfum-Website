<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * MEMBER-03: how the checkout page is served for points and vouchers: the card on step 2 (checkout-member.js fills it), which step
 * opens, and where a refused try says why.
 */
class CheckoutMemberCardTest extends TestCase
{
    use RefreshDatabase;

    private const VOUCHER = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        RateLimiter::clear('checkout-min|127.0.0.1');
        config([
            'orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.shipping_quotes.enabled' => true,
            'services.biteship.key' => 'biteship_test.synthetic', 'services.biteship.base_url' => 'https://api.biteship.com',
        ]);
    }

    public function test_the_card_waits_hidden_between_the_recap_and_the_ways_to_pay(): void
    {
        $page = $this->page(['picked' => ['points' => false, 'vouchers' => [self::VOUCHER]]]);

        $this->assertMatchesRegularExpression('/data-step-recap.*<section data-member-card data-state="loading" data-token="token-sintetis" data-start="https:\/\/toko\.test\/poin" data-status="https:\/\/toko\.test\/poin\/status" data-keep="https:\/\/toko\.test\/poin\/isian"[^>]* hidden [^>]*>.*data-payment-methods/s', $page);
        $this->assertStringContainsString('data-picked="'.e(json_encode(['points' => false, 'vouchers' => [self::VOUCHER]])).'"', $page);
        foreach (['offered', 'started', 'kept'] as $known) {
            $this->assertStringNotContainsString('data-'.$known, $this->card($page), $known);
            $this->assertStringContainsString('data-'.$known, $this->card($this->page([$known => true])), $known);
        }
        // Only the script shows a part of the card, and nothing in it is posted before a number is proven.
        $this->assertDoesNotMatchRegularExpression('/data-member-when="(?!loading)[a-z_ ]+"(?! hidden)/', $page);
        $this->assertStringContainsString('<input type="hidden" name="points" value="0" data-member-points disabled>', $page);
        $this->assertStringContainsString('<input type="hidden" name="buyer_typed" value="" data-member-typed disabled>', $page);
        // The discount rows wait for the script too, in the summary and in the phone's bar.
        $this->assertMatchesRegularExpression('/<div hidden class="[^"]*"> <span[^>]*>Poin &amp; voucher member<\/span><span[^>]* data-member-discount><\/span> <\/div>/', $page);
        $this->assertMatchesRegularExpression('/<div hidden class="[^"]*"><dt>Poin &amp; voucher member<\/dt><dd[^>]* data-bar-member><\/dd><\/div>/', $page);
        // The browser scripts look for each of these once.
        foreach (['open', 'use-points', 'change', 'retry', 'error', 'name', 'phone', 'typed', 'discount'] as $name) {
            $this->assertSame(1, preg_match_all('/data-member-'.$name.'[\s>=]/', $page), $name);
        }
    }

    public function test_without_points_on_offer_the_checkout_has_no_card(): void
    {
        $page = $this->page(null);
        foreach (['<section data-member-card', 'data-member-discount>', 'data-bar-member>', 'voucher member'] as $part) {
            $this->assertStringNotContainsString($part, $page);
        }
        $this->assertStringContainsString('data-payment-methods', $page);
    }

    public function test_the_form_kept_for_whatsapp_opens_on_step_2_while_step_1_is_still_right(): void
    {
        $kept = ['checkout_step' => 2, 'customer_name' => 'Siti Sintetis', 'delivery' => 'pickup', 'shipping_option' => 'pickup'];
        $page = $this->page(['started' => true], $kept);
        $this->assertStringContainsString('data-checkout-step="2"', $page);
        $this->assertStringContainsString('value="Siti Sintetis"', $page);
        $this->assertStringNotContainsString('role="alert" class="mt-6', $page, 'nothing went wrong');

        // Staff price the ongkir: still a valid choice. A courier whose price is no longer kept is not.
        $this->assertStringContainsString('data-checkout-step="2"', $this->page([], ['delivery' => 'local_delivery', 'shipping_option' => 'manual'] + $kept));
        $this->assertStringContainsString('data-checkout-step="1"', $this->page([], ['delivery' => 'intercity', 'shipping_option' => str_repeat('a', 20)] + $kept));
        $this->assertStringContainsString('data-checkout-step="1"', $this->page([], $kept, ['customer_phone' => 'Isi nomor HP yang valid.']));
        $this->assertStringContainsString('data-checkout-step="1"', $this->page([], ['checkout_step' => 1] + $kept));
    }

    public function test_a_number_comes_back_as_it_was_typed_without_a_second_prefix(): void
    {
        $page = $this->page([], ['customer_phone' => '+628000000101', 'other_buyer' => '1', 'buyer_phone' => '+628000000501', 'buyer_typed' => '0']);
        $this->assertStringContainsString('name="customer_phone" type="tel" inputmode="tel" value="8000000101"', $page);
        $this->assertStringContainsString('name="buyer_phone" type="tel" inputmode="tel" value="8000000501"', $page);
        // The card had put that buyer there; the customer had typed none.
        $this->assertMatchesRegularExpression('/name="buyer_typed" value="0" data-member-typed ?>/', $page);
        foreach (['0800 0000 101', '+14155550100', '62800 0000 101'] as $typed) {
            $this->assertStringContainsString('name="customer_phone" type="tel" inputmode="tel" value="'.$typed.'"', $this->page([], ['customer_phone' => $typed]));
        }
    }

    public function test_a_refused_try_with_points_says_why_once_on_step_2(): void
    {
        $old = ['delivery' => 'pickup', 'shipping_option' => 'pickup', 'points' => '10', 'vouchers' => [self::VOUCHER]];
        $why = 'Voucher ini sudah terpakai.';

        foreach (['member', 'points', 'vouchers', 'vouchers.0'] as $key) {
            $page = $this->page([], $old, [$key => $why]);
            $this->assertStringContainsString('data-checkout-step="2"', $page, $key);
            $this->assertSame(1, substr_count($page, $why), $key);
            $this->assertMatchesRegularExpression('/<p data-member-error role="alert" tabindex="-1" class="[^"]*" ?>'.preg_quote($why, '/').'<\/p>/', $page);
            $this->assertStringContainsString('data-offered', $this->card($page), 'the reason is seen, whatever the App says about points now');
        }

        // With the way to pay missing too, both are said, each in its place.
        $page = $this->page([], $old, ['member' => $why, 'payment_preference' => 'Pilih metode pembayaran.']);
        $this->assertStringContainsString('Pilih metode pembayaran di bawah.', $page);
        $this->assertSame(1, substr_count($page, $why));
        $this->assertStringContainsString('data-payment-methods data-asked >', $page, 'the ways to pay stay, whatever the points cover');

        // Paying waits for the wallet only when points were on the order.
        $this->assertStringContainsString('data-started', $this->card($this->page(['started' => true], $old, ['member' => $why])));
        $this->assertStringNotContainsString('data-started', $this->card($this->page(['started' => true], Arr::except($old, ['points', 'vouchers']), ['payment_preference' => 'Pilih metode pembayaran.'])));

        // Points were switched off meanwhile, so there is no card to say it in.
        $page = $this->page(null, $old, ['member' => $why]);
        $this->assertStringContainsString('data-checkout-step="2"', $page);
        $this->assertMatchesRegularExpression('/<div role="alert" class="mt-6[^"]*">'.preg_quote($why, '/').'<\/div>/', $page);
    }

    /** The checkout as served with these member points (null: not offered), old input and errors. */
    private function page(?array $points = [], array $old = [], array $errors = []): string
    {
        View::composer('cart.checkout', fn ($view) => $view->with('memberPoints', $points === null ? null : $points + [
            'token' => 'token-sintetis', 'start' => 'https://toko.test/poin', 'status' => 'https://toko.test/poin/status', 'keep' => 'https://toko.test/poin/isian',
            'offered' => false, 'started' => false, 'kept' => false, 'picked' => ['points' => true, 'vouchers' => []],
        ]));
        $variant = $this->variant();
        $response = $this->withSession([
            'cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 1]], '_old_input' => $old,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($errors)),
        ])->get(route('cart.checkout.show'))->assertOk();

        return preg_replace('/\s+/', ' ', $response->getContent());
    }

    private function card(string $page): string
    {
        preg_match('/<section data-member-card.*?<\/section>/', $page, $card);

        return $card[0];
    }

    private function variant(): ProductVariant
    {
        return ProductVariant::first() ?? ProductVariant::create([
            'product_id' => Product::create([
                'brand_id' => Brand::firstOrCreate(['name' => 'E2E Brand Sintetis'], ['is_active' => true])->id,
                'category_id' => Category::firstOrCreate(['name' => 'EDP'])->id, 'name' => 'Oud Sintetis', 'description' => 'Sintetis.',
                'base_price' => 425000, 'gender' => 'Unisex', 'is_active' => true, 'availability_status' => 'available', 'availability_source' => 'qammaris_app',
            ])->id, 'volume' => 50, 'price' => 425000, 'sku' => 'MEMBER03-1', 'stock' => 5, 'is_active' => true,
        ]);
    }
}
