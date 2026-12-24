<?php

namespace Tests\Feature;

use App\Actions\Orders\CheckoutMember;
use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\MemberBenefits;
use App\Exceptions\CheckoutChanged;
use App\Exceptions\PaymentMethodMissing;
use App\Models\OnlineOrder;
use App\Support\Wilayah;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ChecksOutWithMember;
use Tests\TestCase;

/**
 * MEMBER-03 (Owner 2026-12-24): "Pesan" with a number proven on step 2 (CheckoutMemberProofTest). That number is the buyer, its
 * points and vouchers are checked again at that moment, and the order is never made at another price than the page showed.
 * What the order itself does with them is CreateOnlineOrder's; these tests read what it is given.
 */
class CheckoutMemberOrderTest extends TestCase
{
    use ChecksOutWithMember, RefreshDatabase;

    private const LERE = '72.71.02.1009';

    private int $variant;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemberCheckout();
        $this->travelTo('2026-12-24 12:00:00');
        RecordingCreateOnlineOrder::$details = [];
        RecordingCreateOnlineOrder::$instead = null;
        $this->app->bind(CreateOnlineOrder::class, RecordingCreateOnlineOrder::class);
        $this->variant = $this->variant('Oud Sintetis', 425000)->id;
        $this->token = $this->openCheckout([$this->variant => 1])['token'];
    }

    private function pesan(array $overrides = []): TestResponse
    {
        return $this->post(route('cart.checkout'), $this->form($overrides));
    }

    /** No order, and the checkout again on step 2 with this one sentence and everything typed. */
    private function assertRefusedOnStepTwo(TestResponse $response, string $message, array $typed): void
    {
        $response->assertRedirect(route('cart.checkout.show'))->assertSessionHasErrors(['member' => $message])->assertSessionMissing('error');
        foreach (['customer_name' => 'UJI Penerima Sintetis', 'checkout_step' => 2] + $typed as $field => $value) {
            $this->assertSame($value, session()->getOldInput($field), $field);
        }
        $this->assertSame(0, OnlineOrder::count());
        $this->assertSame([], RecordingCreateOnlineOrder::$details);
    }

    public function test_the_proven_number_is_the_buyer_and_its_picks_go_with_the_order(): void
    {
        $this->prove($this->token, self::MEMBER);
        // 425.000 − 25.000 − 50.000 = 350.000 for points; 149 points are 37.250.
        $this->pesan(['points' => '149', 'vouchers' => [self::STAMP, self::TIER]])->assertSessionHasNoErrors()->assertSessionMissing('member_refused')->assertSessionHas('checkout_placed', true);
        $order = OnlineOrder::sole();
        $given = RecordingCreateOnlineOrder::$details[0];
        $this->assertSame(self::MEMBER, $given['buyer_phone']);
        $this->assertSame(['phone' => self::MEMBER, 'name' => 'UJI Pemesan Sintetis', 'points' => 149, 'voucher_ids' => [self::STAMP, self::TIER], 'discount' => 112250], $given['member']);
        $this->assertSame([self::MEMBER, 'UJI Penerima Sintetis'], [$order->buyerPhone(), $order->customer_name]);
    }

    public function test_the_recipients_own_number_written_another_way_is_one_person(): void
    {
        foreach (['0800 0000 0501', '+62 800-0000-0501', '6280000000501', '8000 0000 501'] as $index => $typed) {
            $token = $index === 0 ? $this->token : $this->openCheckout([$this->variant => 1])['token'];
            $this->prove($token, self::MEMBER);
            $this->pesan(['customer_phone' => $typed, 'points' => 10] + ($index === 3 ? ['other_buyer' => '1', 'buyer_phone' => '0800 0000 0501'] : []))->assertSessionHasNoErrors();
            $given = RecordingCreateOnlineOrder::$details[$index];
            $this->assertSame([null, 10, 2500], [$given['buyer_phone'], $given['member']['points'], $given['member']['discount']], $typed);
        }
        $this->assertSame(4, OnlineOrder::count());
    }

    public function test_a_proven_number_without_picks_still_says_who_ordered(): void
    {
        $this->prove($this->token, self::MEMBER);
        $this->asked = [];
        $this->pesan(['points' => 0])->assertSessionHasNoErrors();
        $given = RecordingCreateOnlineOrder::$details[0];
        $this->assertSame([self::MEMBER, ['phone' => self::MEMBER, 'name' => 'UJI Pemesan Sintetis', 'points' => 0, 'voucher_ids' => [], 'discount' => 0]], [$given['buyer_phone'], $given['member']]);

        // The name is only worth asking for: without an answer the order is made all the same.
        $this->prove($this->openCheckout([$this->variant => 1])['token'], self::MEMBER);
        $this->appFails = fn () => throw new ConnectionException('timed out');
        $this->pesan()->assertSessionHasNoErrors();
        $this->assertSame([self::MEMBER, null], [RecordingCreateOnlineOrder::$details[1]['buyer_phone'], RecordingCreateOnlineOrder::$details[1]['member']['name']]);
        $this->appFails = null;

        // Their own parcel: the name was typed, nothing to ask.
        $this->prove($this->openCheckout([$this->variant => 1])['token'], self::MEMBER);
        $this->asked = [];
        $this->pesan(['customer_phone' => '0800 0000 0501'])->assertSessionHasNoErrors();
        $this->assertSame([null, self::MEMBER], [RecordingCreateOnlineOrder::$details[2]['buyer_phone'], RecordingCreateOnlineOrder::$details[2]['member']['phone']]);
        $this->assertSame(0, $this->askedFor('POST /members/wallet'));

        // A longer name than an order can hold is cut, never a failed order.
        $this->wallets[self::MEMBER]['name'] = str_repeat('Nama ', 24);
        $this->prove($this->openCheckout([$this->variant => 1])['token'], self::MEMBER);
        $this->pesan()->assertSessionHasNoErrors();
        $this->assertSame(100, mb_strlen(RecordingCreateOnlineOrder::$details[3]['member']['name']));

        // Somebody who is no member proved a number too.
        $this->prove($this->openCheckout([$this->variant => 1])['token'], '6281299990000');
        $this->pesan()->assertSessionHasNoErrors();
        $this->assertSame(['6281299990000', null], [RecordingCreateOnlineOrder::$details[4]['buyer_phone'], RecordingCreateOnlineOrder::$details[4]['member']['name']]);
    }

    public function test_an_order_for_another_buyer_goes_without_the_proven_number(): void
    {
        // "Ganti nomor" whose request was lost, or another tab: the page names who was typed, the server still has the old number.
        $this->prove($this->token, self::MEMBER);
        $this->asked = [];
        $other = ['other_buyer' => '1', 'buyer_phone' => '0800 0000 0202'];
        foreach ([['points' => 10], ['vouchers' => [self::STAMP]]] as $picked) {
            $this->assertRefusedOnStepTwo($this->pesan($picked + $other), 'Poin atau voucher berubah. Periksa lagi.', $picked);
        }
        $this->assertRefusedOnStepTwo($this->pesan(['points' => 10, 'other_buyer' => null]), 'Poin atau voucher berubah. Periksa lagi.', ['points' => 10]);
        $this->pesan(['points' => 0] + $other)->assertSessionHasNoErrors();
        $given = RecordingCreateOnlineOrder::$details[0];
        $this->assertSame(['080000000202', null, 0], [$given['buyer_phone'], $given['member'], $this->askedFor('POST /members/wallet')]);
        $this->assertNull(OnlineOrder::sole()->member_phone_proof);
    }

    public function test_without_a_proven_number_the_typed_buyer_counts_and_the_app_is_not_asked(): void
    {
        $this->startMember($this->token);
        $this->asked = [];
        $this->pesan(['other_buyer' => '1', 'buyer_phone' => '0800 0000 0202'])->assertSessionHasNoErrors();
        $given = RecordingCreateOnlineOrder::$details[0];
        $this->assertSame(['080000000202', null], [$given['buyer_phone'], $given['member']]);
        $this->assertSame(0, $this->askedFor('POST /members/wallet'));
    }

    public function test_points_without_a_proven_number_are_refused_with_everything_typed_kept(): void
    {
        // The member's number is only typed, as anyone can.
        $typed = ['points' => 149, 'vouchers' => [self::STAMP], 'payment_preference' => 'transfer', 'packaging' => 'no_paperbag'];
        $this->assertRefusedOnStepTwo($this->pesan(['customer_phone' => '0800 0000 0501', 'other_buyer' => '1', 'buyer_phone' => '0800 0000 0501'] + $typed),
            'Kirim kode WhatsApp lagi untuk pakai poin.', $typed);
        $this->assertSame(0, $this->askedFor('POST /members/wallet'));

        // The page shows them picked again.
        $page = $this->get(route('cart.checkout.show'))->assertOk()->assertSee('value="UJI Penerima Sintetis"', false)->viewData('memberPoints');
        $this->assertSame(['points' => true, 'vouchers' => [self::STAMP]], $page['picked']);

        // A number proven in another checkout is worth nothing here.
        $this->prove($this->token, self::MEMBER);
        $this->flushSession();
        $this->openCheckout([$this->variant => 1]);
        $this->assertRefusedOnStepTwo($this->pesan($typed), 'Kirim kode WhatsApp lagi untuk pakai poin.', $typed);
    }

    public function test_an_app_that_does_not_answer_makes_no_order_with_points(): void
    {
        $this->prove($this->token, self::MEMBER);
        $typed = ['points' => 10];
        foreach ([fn () => throw new ConnectionException('timed out'), fn () => Http::response('', 502), fn () => Http::response(['data' => ['member' => 'ya']])] as $fails) {
            $this->appFails = $fails;
            $this->assertRefusedOnStepTwo($this->pesan($typed), 'Poin belum bisa dicek. Coba lagi.', $typed);
        }
        // Nothing is lost: the number is still proven, and without points the order goes on.
        $this->pesan(['points' => 0])->assertSessionHasNoErrors();
        $this->assertSame(1, OnlineOrder::count());
    }

    /** @return array<string, array{0: array{points?: int, vouchers?: list<string>}, 1: Closure}> */
    public static function wallets(): array
    {
        $vouchers = fn (int $count, string $kind) => array_map(fn (int $number): string => sprintf('0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d1%03d', $number), range(1, $count));

        return [
            'fewer points than before' => [['points' => 149], fn (array $wallet) => array_replace_recursive($wallet, ['points' => ['balance' => 148]])],
            'points below zero' => [['points' => 1], fn (array $wallet) => array_replace_recursive($wallet, ['points' => ['balance' => -5]])],
            'a voucher that was used at the kasir' => [['vouchers' => [self::STAMP]], fn (array $wallet) => ['vouchers' => [$wallet['vouchers'][0]]] + $wallet],
            'no member any more' => [['points' => 1], fn () => ['member' => false]],
            'two stamp vouchers' => [['vouchers' => [self::STAMP, self::SAME_STAMP]], fn (array $wallet) => $wallet],
            'four tier vouchers' => [['vouchers' => $vouchers(4, 'tier')], fn (array $wallet) => ['vouchers' => array_map(
                fn (string $id): array => ['id' => $id, 'kind' => 'tier', 'min_spend' => 0] + $wallet['vouchers'][0], $vouchers(4, 'tier'))] + $wallet],
            'goods below the minimum' => [['vouchers' => [self::TIER]], fn (array $wallet) => array_replace_recursive($wallet, ['vouchers' => [0 => ['min_spend' => 425001]]])],
            'more points than the goods leave' => [['points' => 1601, 'vouchers' => [self::STAMP]], fn (array $wallet) => array_replace_recursive($wallet, ['points' => ['balance' => 5000]])],
        ];
    }

    #[DataProvider('wallets')]
    public function test_a_wallet_that_changed_makes_no_order(array $picked, Closure $change): void
    {
        $this->prove($this->token, self::MEMBER);
        $this->wallets[self::MEMBER] = $change($this->wallets[self::MEMBER]);
        $this->assertRefusedOnStepTwo($this->pesan($picked), 'Poin atau voucher berubah. Periksa lagi.', $picked);
    }

    public function test_after_a_refusal_the_card_shows_the_wallet_that_was_read_for_the_order(): void
    {
        $this->prove($this->token, self::MEMBER);
        $this->wallets[self::MEMBER]['points']['balance'] = 120;
        $this->memberStatus($this->token)->assertJson(['points' => ['balance' => 149]]);
        $this->assertRefusedOnStepTwo($this->pesan(['points' => 149]), 'Poin atau voucher berubah. Periksa lagi.', ['points' => 149]);
        $this->memberStatus($this->token)->assertJson(['points' => ['balance' => 120]]);
        $this->pesan(['points' => 120])->assertSessionHasNoErrors();
        $this->assertSame(120, RecordingCreateOnlineOrder::$details[0]['member']['points']);
    }

    public function test_as_many_points_as_the_goods_leave_are_accepted(): void
    {
        $this->wallets[self::MEMBER]['points']['balance'] = 5000;
        $this->prove($this->token, self::MEMBER);
        // 425.000 − 25.000 = 400.000 = 1.600 points.
        $this->pesan(['points' => 1600, 'vouchers' => [self::STAMP]])->assertSessionHasNoErrors();
        $this->assertSame(425000, RecordingCreateOnlineOrder::$details[0]['member']['discount']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function garbage(): array
    {
        $ids = array_map(fn (int $number): string => sprintf('0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d2%03d', $number), range(1, 9));

        return [
            'words' => [['points' => 'banyak'], 'points'], 'below zero' => [['points' => '-1'], 'points'], 'half a point' => [['points' => '1.5'], 'points'],
            'another notation' => [['points' => '1e3'], 'points'], 'too many digits' => [['points' => '99999999999999999999'], 'points'], 'a list of points' => [['points' => ['149']], 'points'],
            'a voucher that is no list' => [['vouchers' => self::STAMP], 'vouchers'], 'nine vouchers' => [['vouchers' => $ids], 'vouchers'],
            'a voucher that is no id' => [['vouchers' => ['bukan-uuid']], 'vouchers.0'], 'a voucher in a voucher' => [['vouchers' => [[self::STAMP]]], 'vouchers.0'],
            'the same voucher twice' => [['vouchers' => [self::STAMP, self::STAMP]], 'vouchers.0'], 'an empty voucher' => [['vouchers' => [self::STAMP, '']], 'vouchers.1'],
        ];
    }

    #[DataProvider('garbage')]
    public function test_garbage_is_an_error_on_step_two(array $posted, string $field): void
    {
        $this->prove($this->token, self::MEMBER);
        $this->pesan($posted)->assertRedirect(route('cart.checkout.show'))->assertSessionHasErrors([$field => 'Pilih poin atau voucher lagi.']);
        $this->assertSame([], array_filter(session('errors')->keys(), fn (string $key): bool => ! str_starts_with($key, 'points') && ! str_starts_with($key, 'vouchers')));
        $picked = $this->get(route('cart.checkout.show'))->assertOk()->viewData('memberPoints')['picked'];
        $this->assertIsBool($picked['points']);
        $this->assertSame($picked['vouchers'], array_values(array_filter($picked['vouchers'], Str::isUuid(...))));
        $this->assertSame(0, OnlineOrder::count());
    }

    public function test_the_way_to_pay_may_be_open_only_with_points_or_vouchers(): void
    {
        $this->prove($this->token, self::MEMBER);
        foreach ([[], ['points' => 0], ['points' => '0', 'vouchers' => []]] as $none) {
            $this->pesan(['payment_preference' => null] + $none)->assertSessionHasErrors(['payment_preference' => 'Pilih metode pembayaran.']);
        }
        $this->pesan(['payment_preference' => 'tunai', 'points' => 149])->assertSessionHasErrors(['payment_preference' => 'Pilih metode pembayaran yang tersedia.']);
        $this->assertSame([], RecordingCreateOnlineOrder::$details);

        // The order knows what is left to pay; when something is, it asks for the way to pay and the customer picks it on step 2.
        RecordingCreateOnlineOrder::$instead = fn () => throw new PaymentMethodMissing;
        $typed = ['points' => 149, 'vouchers' => [self::TIER]];
        $this->pesan(['payment_preference' => null] + $typed)->assertRedirect(route('cart.checkout.show'))
            ->assertSessionHasErrors(['payment_preference' => 'Pilih metode pembayaran.'])->assertSessionMissing('error');
        $this->assertNull(RecordingCreateOnlineOrder::$details[0]['payment_preference']);
        $this->assertSame([2, 149, [self::TIER]], array_map(session()->getOldInput(...), ['checkout_step', 'points', 'vouchers']));
        $this->assertSame([0, self::MEMBER], [OnlineOrder::count(), CheckoutMember::proven(session('checkout_key'))]);
    }

    public function test_other_reasons_for_no_order_stay_at_the_top_of_the_page(): void
    {
        $this->prove($this->token, self::MEMBER);
        RecordingCreateOnlineOrder::$instead = fn () => throw new CheckoutChanged('Harga produk berubah. Periksa ringkasan terbaru, lalu kirim lagi.');
        $this->pesan(['points' => 10])->assertRedirect(route('cart.checkout.show'))->assertSessionHasNoErrors()
            ->assertSessionHas('error', 'Harga produk berubah. Periksa ringkasan terbaru, lalu kirim lagi.');
        $this->assertSame([10, null], [session()->getOldInput('points'), session()->getOldInput('checkout_step')]);

    }

    public function test_points_that_were_switched_off_meanwhile_make_no_order_at_a_price_nobody_saw(): void
    {
        $this->prove($this->token, self::MEMBER);
        $off = 'Poin tidak bisa dipakai sekarang. Periksa total, lalu pesan lagi.';
        config(['orders.member_redeem.enabled' => false]);
        $this->assertRefusedOnStepTwo($this->pesan(['points' => 10]), $off, ['points' => 10]);
        config(['orders.member_redeem.enabled' => true]);
        $this->offersCodes = false;
        $this->travel(61)->seconds();
        $this->assertRefusedOnStepTwo($this->pesan(['points' => 10]), $off, ['points' => 10]);

        // Without points the order goes on, for the same buyer.
        $this->pesan(['points' => 0])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(self::MEMBER, OnlineOrder::sole()->buyerPhone());
    }

    public function test_why_points_were_not_used_reaches_the_order_page(): void
    {
        $this->prove($this->token, self::MEMBER);
        RecordingCreateOnlineOrder::$instead = fn (Closure $create): array => array_replace($create(), [3 => 'Poin member tidak cukup.']);
        $this->pesan(['points' => 10])->assertRedirect(route('orders.customer.show', OnlineOrder::sole()->customer_token_encrypted))
            ->assertSessionHas('member_refused', 'Poin member tidak cukup.')->assertSessionHas('checkout_placed', true);
    }

    public function test_pressed_twice_is_one_order_and_the_wallet_is_read_once(): void
    {
        $this->prove($this->token, self::MEMBER);
        $form = $this->form(['points' => 10]);
        $first = $this->post(route('cart.checkout'), $form)->headers->get('Location');
        $this->asked = [];
        $this->post(route('cart.checkout'), $form)->assertRedirect($first);
        $this->assertSame([1, []], [OnlineOrder::count(), $this->asked]);
    }

    public function test_the_slower_of_two_presses_shows_the_order_that_took_the_points(): void
    {
        $this->prove($this->token, self::MEMBER);
        $form = $this->form(['points' => 149]);
        // While the second press reads the wallet, the first one makes the order and the App holds its points.
        $this->appFails = function () use ($form) {
            $this->appFails = null;
            $this->post(route('cart.checkout'), $form)->assertSessionHasNoErrors();
            $this->wallets[self::MEMBER]['points']['balance'] = 0;

            return Http::response(['data' => $this->wallets[self::MEMBER]]);
        };
        $second = $this->post(route('cart.checkout'), $form);
        $second->assertRedirect(route('orders.customer.show', OnlineOrder::sole()->customer_token_encrypted))->assertSessionMissing('error');
    }

    public function test_a_second_checkout_starts_without_a_number(): void
    {
        $this->prove($this->token, self::MEMBER);
        $this->pesan(['points' => 10])->assertSessionHasNoErrors();
        $next = $this->openCheckout([$this->variant => 1]);
        $this->assertFalse($next['started']);
        $this->pesan(['points' => 10])->assertSessionHasErrors(['member' => 'Kirim kode WhatsApp lagi untuk pakai poin.']);
        $this->assertSame(1, OnlineOrder::count());
    }

    public function test_free_ongkir_belongs_to_the_proven_buyer(): void
    {
        DB::table(Wilayah::TABLE)->insert(['kode' => self::LERE, 'kelurahan' => 'Lere', 'kecamatan' => 'Palu Barat', 'kota' => 'Palu', 'provinsi' => 'Sulawesi Tengah',
            'kodepos' => '94221', 'search' => Wilayah::normalize('Lere Palu Barat Palu Sulawesi Tengah 94221')]);
        $place = ['delivery_area_id' => 'IDPALUBARAT94221', 'delivery_area_label' => 'Lere, Palu Barat', 'delivery_area_kode' => self::LERE];
        $quote = fn (string $phone): array => $this->postJson(route('cart.checkout.shipping'), ['mode' => 'instant', 'latitude' => -0.8951, 'longitude' => 119.8561,
            'phone' => $phone, 'area_kode' => self::LERE])->assertOk()->json('options.0');
        $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->assertOk();
        $delivery = ['delivery' => 'local_delivery', 'customer_address' => 'Jl. Sintetis No. 1, patokan uji'] + $place;

        // Free for the Gold recipient, but somebody else turns out to be the buyer.
        $gold = $quote('0800 0000 0501');
        $this->assertSame(0, $gold['charged']);
        $this->prove($this->token, self::OTHER_MEMBER);
        $this->pesan(['customer_phone' => '0800 0000 0501', 'shipping_option' => $gold['id']] + $delivery)->assertSessionHas('error', 'Nomor HP atau daerah berubah. Pilih kurir lagi.');
        $this->assertSame(0, OnlineOrder::count());

        // Ganti nomor: the Gold member buys for somebody else.
        $this->chat($this->startMember($this->token, givenUp: self::OTHER_MEMBER)->json('code'), self::MEMBER);
        $this->travel(2)->seconds();
        $this->memberStatus($this->token)->assertJson(['state' => 'member']);
        $this->pesan(['shipping_option' => $gold['id']] + $delivery)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $order = OnlineOrder::sole();
        $this->assertSame(['0.00', self::MEMBER, 'gold'], [$order->shipping_fee, $order->buyerPhone(), $order->shipping_quote['benefit']['tier']]);
    }

    public function test_a_proven_number_does_not_count_as_one_of_the_three(): void
    {
        $key = session('checkout_key');
        $benefits = app(MemberBenefits::class);
        $this->prove($this->token, self::MEMBER);
        $this->assertTrue($benefits->checkoutMayAsk('0800 0000 0501', $key));
        foreach (['080000000601', '080000000602', '080000000603'] as $typed) {
            $this->assertTrue($benefits->checkoutMayAsk($typed, $key), $typed);
        }
        $this->assertFalse($benefits->checkoutMayAsk('080000000604', $key), 'typed numbers keep their limit');
        $this->assertTrue($benefits->checkoutMayAsk('+62 800-0000-0501', $key), 'also after the three are used');
        $this->assertSame('Benefit Gold', $this->postJson(route('cart.checkout.paperbag'), ['phone' => '0800 0000 0501'])->json('benefit'));

        // Dropped again, it is a typed number like any other.
        $this->startMember($this->token, givenUp: self::MEMBER);
        $this->assertFalse($benefits->checkoutMayAsk('0800 0000 0501', $key));
    }

    public function test_the_order_does_not_need_the_cache_to_keep_the_number(): void
    {
        $this->prove($this->token, self::MEMBER);
        Cache::flush();
        $this->assertRefusedOnStepTwo($this->pesan(['points' => 10]), 'Kirim kode WhatsApp lagi untuk pakai poin.', ['points' => 10]);
        $this->pesan()->assertSessionHasNoErrors();
        $this->assertNull(RecordingCreateOnlineOrder::$details[0]['member']);
    }
}

/** The real thing, with a record of what the checkout gave it and, where a test asks, another answer. */
class RecordingCreateOnlineOrder extends CreateOnlineOrder
{
    /** @var list<array<string, mixed>> */
    public static array $details = [];

    public static ?Closure $instead = null;

    public function fromWebsiteCheckout(array $lines, array $details, string $checkoutKey): array
    {
        self::$details[] = $details;
        $create = fn (): array => parent::fromWebsiteCheckout($lines, $details, $checkoutKey);

        return self::$instead ? (self::$instead)($create) : $create();
    }
}
