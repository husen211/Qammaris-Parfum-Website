<?php

namespace Tests\Feature;

use App\Actions\Orders\CheckoutMember;
use App\Http\Middleware\KeepCartBackup;
use App\Models\OnlineOrder;
use App\Services\QammarisAppClient;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\ChecksOutWithMember;
use Tests\TestCase;

/**
 * MEMBER-03 (Owner 2026-12-24, App ADR 0058): on step 2 of the checkout a customer proves their own WhatsApp number by sending a
 * code to the store, and only then sees their points and vouchers. What the order does with them: CheckoutMemberOrderTest.
 */
class CheckoutMemberProofTest extends TestCase
{
    use ChecksOutWithMember, RefreshDatabase;

    private int $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemberCheckout();
        $this->travelTo('2026-12-24 12:00:00');
        $this->variant = $this->variant('Oud Sintetis', 425000)->id;
    }

    private function token(): string
    {
        return $this->openCheckout([$this->variant => 1])['token'];
    }

    public function test_a_code_from_the_customers_whatsapp_opens_their_points_and_vouchers(): void
    {
        $page = $this->openCheckout([$this->variant => 1]);
        $this->assertSame([
            'start' => route('cart.checkout.member'), 'status' => route('cart.checkout.member.status'), 'keep' => route('cart.checkout.member.keep'),
            'offered' => false, 'started' => false, 'kept' => false, 'picked' => ['points' => true, 'vouchers' => []],
        ], Arr::except($page, 'token'));
        $this->assertSame([], $this->asked, 'the page itself never waits for the App');

        $this->memberStatus($page['token'])->assertExactJson(['state' => 'ready'])->assertHeader('Cache-Control', 'no-store, private');
        $start = $this->startMember($page['token'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $code = $start->json('code');
        $this->assertMatchesRegularExpression('/^PAKAI-POIN-[2-9B-Z]{4}-[2-9B-Z]{4}$/', $code);
        $start->assertExactJson(['state' => 'waiting', 'code' => $code, 'expires_in' => 1800, 'url' => 'https://wa.me/6280000000000?text='.rawurlencode(
            "[UAT] Halo Qammaris, saya mau pakai poin saya di website. Setelah ini terkirim, saya kembali ke halaman checkout.\n\n".$code)]);
        $this->travel(2)->seconds();
        $this->memberStatus($page['token'])->assertJson(['state' => 'waiting', 'code' => $code, 'expires_in' => 1798]);
        $this->assertSame(0, $this->askedFor('POST /members/wallet'), 'nothing about a member before the number is proven');

        $this->chat($code, self::MEMBER);
        $this->travel(2)->seconds();
        // The two equal stamp vouchers are one choice, the one that ends first; only one stamp voucher fits an order.
        $this->memberStatus($page['token'])->assertExactJson([
            'state' => 'member', 'phone' => self::MEMBER, 'name' => 'UJI Pemesan Sintetis', 'tier' => 'Gold',
            'points' => ['balance' => 149, 'rupiah' => 250],
            'vouchers' => [
                ['id' => self::STAMP, 'kind' => 'stamp', 'label' => 'Hadiah stamp', 'value' => 25000, 'min_spend' => 100000, 'until' => '31 Des 2026', 'count' => 2],
                ['id' => self::TIER, 'kind' => 'tier', 'label' => 'Voucher Gold', 'value' => 50000, 'min_spend' => 200000, 'until' => '28 Feb 2027', 'count' => 1],
            ],
        ]);

        // It stays proven for this checkout: also after a reload, and `start` answers like `status`.
        $again = $this->openCheckout([$this->variant => 1]);
        $this->assertSame([$page['token'], true, true], [$again['token'], $again['offered'], $again['started']]);
        $this->startMember($page['token'])->assertJson(['state' => 'member', 'phone' => self::MEMBER]);
        $this->assertSame(1, $this->askedFor('POST /members/phone-proofs'));
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/members/wallet') && $request->data() === ['phone' => self::MEMBER]);
        Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'GET' && $request->body() !== '');
        $this->assertStringNotContainsString(self::MEMBER, implode(' ', $this->asked), 'the number is never part of a URL');
    }

    public function test_the_card_exists_only_where_points_can_be_used(): void
    {
        $this->assertNotNull($this->openCheckout([$this->variant => 1]));
        foreach ([
            'the member switch of the site is off' => ['orders.member_redeem.enabled' => false],
            'Qammaris App is not connected' => ['qammaris_app.api_key' => ''],
            'there is no store number' => ['store.whatsapp_test_number' => null],
            'the checkout has one step' => ['orders.shipping_quotes.enabled' => false],
        ] as $why => $change) {
            $token = $this->token();
            $before = array_map(config(...), array_combine(array_keys($change), array_keys($change)));
            config($change);
            $this->assertNull($this->openCheckout([$this->variant => 1]), $why);
            foreach ([$this->memberStatus($token), $this->startMember($token)] as $answer) {
                $answer->assertExactJson(['state' => 'off']);
            }
            $this->keepForm($token, ['customer_name' => 'UJI Penerima Sintetis'])->assertExactJson(['kept' => false]);
            config($before);
        }
        $this->assertSame([], $this->asked);
    }

    public function test_no_card_before_the_owner_turned_it_on_at_the_app(): void
    {
        $token = $this->token();
        $this->offersCodes = false;
        $this->memberStatus($token)->assertExactJson(['state' => 'off']);
        $this->startMember($token)->assertExactJson(['state' => 'off']);
        $this->memberStatus($token)->assertExactJson(['state' => 'off']);
        $this->assertSame(1, $this->askedFor('GET /members/phone-proofs'), 'one answer for everybody, for a minute');
        $this->assertFalse($this->openCheckout([$this->variant => 1])['offered'], 'a page whose own question fails shows nothing either');

        $this->offersCodes = true;
        $this->travel(61)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'ready']);
        $this->assertTrue($this->openCheckout([$this->variant => 1])['offered']);
        $this->offersCodes = false;
        $this->startMember($token)->assertExactJson(['state' => 'off']);
        $this->travel(61)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'off']);
        $this->assertFalse($this->openCheckout([$this->variant => 1])['offered']);
    }

    public function test_the_owners_switch_also_stops_a_number_that_is_proven_already(): void
    {
        $token = $this->token();
        $this->prove($token, self::MEMBER);
        $this->offersCodes = false;
        $this->travel(61)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'off']);

        $this->offersCodes = true;
        $this->travel(61)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'member', 'phone' => self::MEMBER]);

        // Only the App itself says off: with no answer about the switch, the number stays proven.
        $this->travel(61)->seconds();
        $this->appFails = fn (HttpRequest $request) => str_ends_with($request->url(), '/members/wallet')
            ? Http::response(['data' => $this->wallets[self::MEMBER]]) : throw new ConnectionException('timed out');
        $this->memberStatus($token)->assertJson(['state' => 'member', 'phone' => self::MEMBER]);
    }

    public function test_an_app_that_cannot_answer_hides_the_card_until_it_has_offered_points_once(): void
    {
        $token = $this->token();
        foreach ([[404, null], [503, 'MEMBER_BENEFITS_DISABLED'], [503, 'WEBSITE_SYNC_DISABLED'], [401, 'WEBSITE_API_KEY_INVALID'], [429, null], [502, null], [200, null]] as [$status, $code]) {
            $this->appFails = fn () => Http::response($code === null ? '' : ['error' => ['code' => $code]], $status);
            $this->memberStatus($token)->assertExactJson(['state' => 'off']);
            $this->travel(61)->seconds();
        }

        $this->appFails = null;
        $this->memberStatus($token)->assertExactJson(['state' => 'ready']);
        // From now on no answer is a hiccup the customer may try again; "off" is only what the App says itself.
        $this->travel(61)->seconds();
        $this->appFails = fn () => throw new ConnectionException('timed out');
        $this->memberStatus($token)->assertExactJson(['state' => 'unavailable']);
        $this->asked = [];
        $this->memberStatus($token)->assertExactJson(['state' => 'unavailable']);
        $this->assertSame([], $this->asked, 'a failed question is not repeated at once');
        $this->startMember($token)->assertExactJson(['state' => 'unavailable']);
        $this->appFails = null;
        $this->travel(16)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'ready']);
        $this->appFails = fn () => Http::response(['error' => ['code' => 'MEMBER_BENEFITS_DISABLED']], 503);
        $this->travel(61)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'off']);
    }

    public function test_the_running_code_is_given_again_until_its_last_five_minutes(): void
    {
        $token = $this->token();
        $first = $this->startMember($token)->json('code');
        $this->assertSame($first, $this->startMember($token)->json('code'));
        $this->travel(24)->minutes();
        $this->startMember($token)->assertJson(['state' => 'waiting', 'code' => $first, 'expires_in' => 360]);
        $this->travel(1)->minutes();
        $second = $this->startMember($token)->assertJson(['state' => 'waiting', 'expires_in' => 1800])->json('code');
        $this->assertNotSame($first, $second);
        $this->assertSame(2, $this->askedFor('POST /members/phone-proofs'));

        // The customer was just sending the first one: it still counts.
        $this->chat($first, self::MEMBER);
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'member', 'phone' => self::MEMBER]);
    }

    public function test_an_older_code_is_no_longer_asked_after_its_time(): void
    {
        $token = $this->token();
        $this->startMember($token);
        $this->travel(26)->minutes();
        $this->startMember($token);
        $this->travel(2)->seconds();
        $this->asked = [];
        $this->memberStatus($token)->assertJson(['state' => 'waiting']);
        $this->assertCount(2, $this->asked);
        $this->travel(6)->minutes();
        $this->asked = [];
        $this->memberStatus($token)->assertJson(['state' => 'waiting']);
        $this->assertCount(1, preg_grep('~^GET /members/phone-proofs/~', $this->asked));
    }

    public function test_ganti_nomor_forgets_the_number_and_only_the_new_code_counts(): void
    {
        $token = $this->token();
        $this->assertSame('member', $this->prove($token, self::MEMBER)['state']);
        $new = $this->startMember($token, givenUp: self::MEMBER)->assertJson(['state' => 'waiting'])->json('code');
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'waiting', 'code' => $new]);
        $this->assertNull(CheckoutMember::proven(session('checkout_key')));

        $this->chat($new, self::OTHER_MEMBER);
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'member', 'phone' => self::OTHER_MEMBER, 'name' => 'UJI Lain Sintetis', 'tier' => null, 'vouchers' => []]);

        // Also when the App cannot make another code: the customer did not want that number any more.
        $this->appFails = fn () => throw new ConnectionException('timed out');
        $this->startMember($token, givenUp: self::OTHER_MEMBER)->assertExactJson(['state' => 'unavailable']);
        $this->assertNull(CheckoutMember::proven(session('checkout_key')));
        $this->appFails = null;
        $this->memberStatus($token)->assertExactJson(['state' => 'ready']);
    }

    public function test_ganti_nomor_that_comes_in_again_leaves_what_was_done_since(): void
    {
        // On a weak connection the page sends it again, also when another tab is further by then.
        $token = $this->token();
        $this->prove($token, self::MEMBER);
        $new = $this->startMember($token, givenUp: self::MEMBER)->json('code');
        $this->travel(11)->seconds();
        $this->startMember($token, givenUp: self::MEMBER)->assertJson(['state' => 'waiting', 'code' => $new]);

        $this->chat($new, self::OTHER_MEMBER);
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'member', 'phone' => self::OTHER_MEMBER]);
        $this->startMember($token, givenUp: self::MEMBER)->assertJson(['state' => 'member', 'phone' => self::OTHER_MEMBER]);
        $this->assertSame([2, self::OTHER_MEMBER], [$this->askedFor('POST /members/phone-proofs'), CheckoutMember::proven(session('checkout_key'))]);
    }

    public function test_a_question_that_was_under_way_does_not_bring_back_the_old_number(): void
    {
        $token = $this->token();
        $this->chat($this->startMember($token)->json('code'), self::MEMBER);
        $this->travel(2)->seconds();
        $new = null;
        // While the App is slow to say "yes, sent by the member", another tab knows it already and presses "Ganti nomor".
        $this->whileAsked = function () use ($token, &$new): void {
            $this->travel(16)->seconds();
            $this->memberStatus($token)->assertJson(['state' => 'member']);
            $new = $this->startMember($token, givenUp: self::MEMBER)->json('code');
        };
        $this->memberStatus($token)->assertJson(['state' => 'waiting', 'code' => $new]);
        $this->assertNull(CheckoutMember::proven(session('checkout_key')));

        // The same, and the App cannot make another code just then: the card is there to try again.
        $this->chat($new, self::MEMBER);
        $this->travel(2)->seconds();
        $this->whileAsked = function () use ($token): void {
            $this->travel(16)->seconds();
            $this->memberStatus($token)->assertJson(['state' => 'member']);
            $this->appFails = fn () => throw new ConnectionException('timed out');
            $this->startMember($token, givenUp: self::MEMBER)->assertExactJson(['state' => 'unavailable']);
            $this->appFails = null;
        };
        $this->memberStatus($token)->assertExactJson(['state' => 'ready']);
        $this->assertNull(CheckoutMember::proven(session('checkout_key')));
    }

    public function test_tabs_share_one_answer_of_the_app(): void
    {
        $token = $this->token();
        $this->startMember($token);
        $this->asked = [];
        $this->memberStatus($token)->assertJson(['state' => 'waiting']);
        $this->assertSame([], $this->asked, 'the code was only just made');
        $this->travel(2)->seconds();
        $this->whileAsked = fn () => $this->memberStatus($token)->assertJson(['state' => 'waiting']);
        $this->memberStatus($token)->assertJson(['state' => 'waiting']);
        $this->memberStatus($token)->assertJson(['state' => 'waiting']);
        $this->assertCount(1, $this->asked);
        $this->travel(2)->seconds();
        $this->memberStatus($token);
        $this->assertCount(2, $this->asked);
    }

    public function test_a_hidden_number_is_said_and_the_same_code_works_from_another_number(): void
    {
        $token = $this->token();
        $code = $this->startMember($token)->json('code');
        $this->chat($code, null);
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'hidden', 'code' => $code, 'expires_in' => 1798])->assertJsonStructure(['url']);
        // A new code because the first one nearly ran out does not hide what happened to the message.
        $this->travel(26)->minutes();
        $next = $this->startMember($token)->json('code');
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'hidden', 'code' => $next]);
        $this->chat($next, self::MEMBER);
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'member']);
    }

    public function test_a_code_that_ran_out_or_is_gone_at_the_app_asks_for_a_new_one(): void
    {
        $token = $this->token();
        $this->startMember($token);
        $this->travel(31)->minutes();
        $this->memberStatus($token)->assertExactJson(['state' => 'expired']);
        $this->asked = [];
        $this->memberStatus($token)->assertExactJson(['state' => 'expired']);
        $this->assertSame([], $this->asked, 'nothing can come of that code any more');
        $code = $this->startMember($token)->assertJson(['state' => 'waiting'])->json('code');

        // Hidden and then out of time: that code cannot be sent again.
        $this->chat($code, null);
        $this->travel(31)->minutes();
        $this->memberStatus($token)->assertExactJson(['state' => 'expired']);

        // The App no longer knows the code (another database, cleaned up).
        $this->startMember($token)->assertJson(['state' => 'waiting']);
        $this->codes = [];
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'expired']);
        $this->startMember($token)->assertJson(['state' => 'waiting', 'expires_in' => 1800]);
    }

    public function test_a_message_sent_at_the_last_second_still_counts(): void
    {
        $token = $this->token();
        $code = $this->startMember($token)->json('code');
        $this->travel(1799)->seconds();
        $this->chat($code, self::MEMBER);
        $this->travel(10)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'member']);
    }

    public function test_one_missed_answer_is_no_news_but_a_silent_app_is(): void
    {
        $token = $this->token();
        $code = $this->startMember($token)->json('code');
        $this->appFails = fn () => throw new ConnectionException('timed out');
        $this->travel(3)->seconds();
        $this->memberStatus($token)->assertJson(['state' => 'waiting', 'code' => $code]);
        $this->travel(13)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'unavailable']);

        $this->appFails = null;
        $this->chat($code, self::MEMBER);
        $this->memberStatus($token)->assertJson(['state' => 'member']);
        // Without the wallet there is nothing to show, but the number stays proven.
        $this->travel(15)->seconds();
        $this->appFails = fn () => Http::response('', 502);
        $this->memberStatus($token)->assertExactJson(['state' => 'unavailable']);
        $this->appFails = null;
        $this->memberStatus($token)->assertJson(['state' => 'member', 'phone' => self::MEMBER]);
    }

    public function test_one_answer_about_the_wallet_serves_the_card_for_15_seconds(): void
    {
        $token = $this->token();
        $this->prove($token, self::MEMBER);
        $this->wallets[self::MEMBER]['points']['balance'] = 100;
        $this->travel(14)->seconds();
        $this->memberStatus($token)->assertJson(['points' => ['balance' => 149]]);
        $this->assertSame(1, $this->askedFor('POST /members/wallet'));
        $this->travel(1)->seconds();
        $this->memberStatus($token)->assertJson(['points' => ['balance' => 100]]);
        $this->assertSame(2, $this->askedFor('POST /members/wallet'));
        $this->assertStringNotContainsString('UJI Pemesan Sintetis', serialize(Cache::getStore()), 'nothing readable stays in the cache');
    }

    public function test_the_log_says_why_once_a_minute_and_never_who(): void
    {
        $token = $this->token();
        $this->prove($token, self::MEMBER);
        $this->travel(15)->seconds();
        Log::spy();
        $this->appFails = fn () => throw new ConnectionException('timed out for '.self::MEMBER.' with synthetic-website-key');
        $this->memberStatus($token);
        $this->memberStatus($token);
        Log::shouldHaveReceived('warning')->once()->with('Member points at the checkout: no answer from Qammaris App.', ['reason' => 'qammaris_app_members_unavailable']);
    }

    public function test_a_number_that_is_no_member_and_a_number_from_abroad(): void
    {
        $token = $this->token();
        $this->assertSame(['state' => 'not_member', 'phone' => '6281299990000'], $this->prove($token, '6281299990000'));
        $this->chat($this->startMember($token, givenUp: '6281299990000')->json('code'), '14155550100');
        $this->travel(2)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'not_member', 'phone' => '14155550100']);
        // Debt from a returned order is nothing to use, not a negative number.
        $this->wallets['14155550100'] = $this->wallet('', null, -20, []);
        $this->travel(15)->seconds();
        $this->memberStatus($token)->assertExactJson(['state' => 'member', 'phone' => '14155550100', 'name' => '', 'tier' => null,
            'points' => ['balance' => 0, 'rupiah' => 250], 'vouchers' => []]);
    }

    public function test_a_token_opens_only_its_own_checkout(): void
    {
        $token = $this->token();
        $key = Str::before($token, '.');
        $this->assertSame(session('checkout_key'), $key);
        foreach ([null, '', $key, $key.'.', Str::uuid().'.'.Str::after($token, '.'), substr($token, 0, -1).'x', strtoupper($token), ['a'], 7, str_repeat('a', 5000)] as $guess) {
            foreach (['cart.checkout.member', 'cart.checkout.member.status'] as $route) {
                $this->postJson(route($route), ['token' => $guess])->assertOk()->assertExactJson(['state' => 'off']);
            }
            $this->postJson(route('cart.checkout.member.keep'), ['token' => $guess, 'draft' => ['customer_name' => 'UJI Orang Lain']])->assertOk()->assertExactJson(['kept' => false]);
        }
        $this->postJson(route('cart.checkout.member'))->assertExactJson(['state' => 'off']);
        $this->assertSame([[], null], [$this->asked, CheckoutMember::draft($key)]);
    }

    public function test_the_endpoints_use_no_session_and_no_cookie(): void
    {
        foreach (['cart.checkout.member', 'cart.checkout.member.status', 'cart.checkout.member.keep'] as $name) {
            $middleware = app('router')->gatherRouteMiddleware(Route::getRoutes()->getByName($name));
            foreach ([StartSession::class, EncryptCookies::class, AddQueuedCookiesToResponse::class, ValidateCsrfToken::class, KeepCartBackup::class] as $unwanted) {
                $this->assertNotContains($unwanted, $middleware, $name);
            }
            $this->assertCount(1, $middleware, 'only its limiter');
        }

        $token = $this->token();
        $handler = new class(120) extends ArraySessionHandler
        {
            public array $calls = [];

            public function read($sessionId): string|false
            {
                $this->calls[] = 'read';

                return parent::read($sessionId);
            }

            public function write($sessionId, $data): bool
            {
                $this->calls[] = 'write';

                return parent::write($sessionId, $data);
            }
        };
        Session::extend('counted', fn () => $handler);
        config(['session.driver' => 'counted']);
        Session::forgetDrivers();
        $this->app->forgetInstance('session.store');
        foreach ([$this->startMember($token), $this->memberStatus($token), $this->keepForm($token, [])] as $answer) {
            $this->assertSame([], $answer->assertOk()->assertHeader('Cache-Control', 'no-store, private')->headers->getCookies());
        }
        $this->assertSame([], $handler->calls);
        $this->get(route('cart.index'))->assertOk();
        $this->assertSame(['read', 'write'], $handler->calls, 'a page does');
    }

    public function test_one_checkout_cannot_ask_without_end(): void
    {
        $token = $this->token();
        foreach (range(1, 12) as $ignored) {
            $this->startMember($token)->assertOk();
        }
        $this->startMember($token)->assertTooManyRequests();
        foreach (range(1, 40) as $ignored) {
            $this->memberStatus($token)->assertOk();
        }
        $this->memberStatus($token)->assertTooManyRequests();
        // What is typed has its own share: a slow typist never stops the questions.
        foreach (range(1, 80) as $ignored) {
            $this->keepForm($token, [])->assertOk();
        }
        $this->keepForm($token, [])->assertTooManyRequests();

        // Another customer behind the same IP goes on.
        $this->flushSession();
        $other = $this->token();
        $this->assertNotSame($token, $other);
        $this->startMember($other)->assertOk();
        $this->memberStatus($other)->assertOk();
    }

    public function test_the_form_comes_back_as_it_was_last_after_the_phone_dropped_the_page(): void
    {
        $token = $this->token();
        $draft = [
            'customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => '0800 0000 0101', 'other_buyer' => true, 'buyer_phone' => '0800 0000 0501',
            'delivery' => 'local_delivery', 'customer_address' => str_repeat('a', 600), 'delivery_area_id' => 'IDPALUBARAT94221', 'delivery_area_label' => 'Lere, Palu Barat',
            'delivery_area_kode' => '72.71.02.1009', 'pin_latitude' => -0.8951, 'pin_longitude' => 119.8561, 'shipping_option' => 'manual', 'shipping_payment' => 'transfer',
            'packaging' => 'no_paperbag', 'payment_preference' => 'transfer', 'customer_note' => null, 'points' => 0, 'vouchers' => [self::STAMP, 'bukan-uuid', ['x']],
            '_token' => 'x', 'checkout_quote' => 'x', 'checkout_key' => 'x', 'checkout_step' => '2', 'role' => 'super_admin', 'customer_postcode' => ['x'],
        ];
        $this->keepForm($token, $draft)->assertExactJson(['kept' => true]);
        $this->assertStringNotContainsString('Penerima Sintetis', serialize(Cache::getStore()), 'nothing readable stays in the cache');

        $filled = null;
        view()->composer('cart.checkout', function () use (&$filled): void {
            $filled = session()->getOldInput();
        });
        $response = $this->get(route('cart.checkout.show'))->assertOk();
        $this->assertSame([
            'checkout_step' => 2,
            'customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => '0800 0000 0101', 'other_buyer' => '1', 'buyer_phone' => '0800 0000 0501',
            'delivery' => 'local_delivery', 'customer_address' => str_repeat('a', 500), 'delivery_area_id' => 'IDPALUBARAT94221', 'delivery_area_label' => 'Lere, Palu Barat',
            'delivery_area_kode' => '72.71.02.1009', 'pin_latitude' => '-0.8951', 'pin_longitude' => '119.8561', 'shipping_option' => 'manual', 'shipping_payment' => 'transfer',
            'packaging' => 'no_paperbag', 'payment_preference' => 'transfer', 'points' => '0', 'vouchers' => [self::STAMP],
        ], $filled);
        $points = $response->viewData('memberPoints');
        $this->assertSame([true, ['points' => false, 'vouchers' => [self::STAMP]]], [$points['kept'], $points['picked']]);
        $response->assertSee('value="UJI Penerima Sintetis"', false);

        // What a refused form says is newer, once.
        $this->post(route('cart.checkout'), ['customer_name' => 'UJI Lebih Baru', 'checkout_key' => session('checkout_key')])->assertSessionHasErrors();
        $this->get(route('cart.checkout.show'))->assertSee('value="UJI Lebih Baru"', false);
        $this->get(route('cart.checkout.show'))->assertSee('value="UJI Penerima Sintetis"', false);

        // Changed after WhatsApp was opened, back on step 1: never the older address, and what was emptied stays empty.
        $this->keepForm($token, ['customer_address' => 'Jl. Baru No. 2', 'customer_note' => '', 'checkout_step' => '1'] + $draft)->assertExactJson(['kept' => true]);
        $this->get(route('cart.checkout.show'))->assertSee('Jl. Baru No. 2')->assertDontSee(str_repeat('a', 500))->assertSee('data-checkout-step="1"', false);
        $this->assertSame([1, 'Jl. Baru No. 2'], [$filled['checkout_step'], $filled['customer_address']]);
        $this->keepForm($token, ['customer_name' => 'UJI Penerima Sintetis', 'checkout_step' => ['1']]);
        $this->get(route('cart.checkout.show'));
        $this->assertSame(['checkout_step' => 2, 'customer_name' => 'UJI Penerima Sintetis'], $filled, 'the whole form each time, not a mix');
        foreach ([null, 'x', 7] as $garbage) {
            $this->postJson(route('cart.checkout.member.keep'), ['token' => $token, 'draft' => $garbage])->assertExactJson(['kept' => false]);
        }

        // After two hours it is gone.
        $this->travel(121)->minutes();
        $this->get(route('cart.checkout.show'))->assertDontSee('UJI Penerima Sintetis');
    }

    public function test_an_older_form_that_comes_in_late_does_not_count(): void
    {
        $token = $this->token();
        $address = fn (): ?string => CheckoutMember::draft(session('checkout_key'))['customer_address'] ?? null;
        $now = now()->getTimestampMs();
        $this->keepForm($token, ['customer_address' => 'Jl. Baru No. 2'], $now);
        $this->keepForm($token, ['customer_address' => 'Jl. Lama No. 1'], $now - 3000)->assertExactJson(['kept' => true]);
        $this->assertSame('Jl. Baru No. 2', $address());
        $this->keepForm($token, ['customer_address' => 'Jl. Terakhir No. 3'], $now + 1);
        $this->assertSame('Jl. Terakhir No. 3', $address());

        // A clock that was put back, or a page that names no time: what comes in counts.
        $this->keepForm($token, ['customer_address' => 'Jl. Jam Mundur No. 4'], $now - 3600000);
        $this->assertSame('Jl. Jam Mundur No. 4', $address());
        $this->postJson(route('cart.checkout.member.keep'), ['token' => $token, 'draft' => ['customer_address' => 'Jl. Tanpa Jam No. 5'], 'at' => ['x']])->assertExactJson(['kept' => true]);
        $this->assertSame('Jl. Tanpa Jam No. 5', $address());
    }

    public function test_two_forms_that_come_in_together_do_not_overwrite_each_other(): void
    {
        $token = $this->token();
        $now = now()->getTimestampMs();
        $this->keepForm($token, ['customer_address' => 'Jl. Awal No. 0'], $now);
        // The newer one comes in just when the older one has read what is there. It waits, and the page sends a refused one again.
        Sleep::fake(syncWithCarbon: true);
        $newer = null;
        Event::listen(CacheHit::class, function (CacheHit $read) use ($token, $now, &$newer): void {
            if ($newer === null && str_starts_with($read->key, 'checkout-member:')) {
                $newer = 'on its way';
                $newer = $this->keepForm($token, ['customer_address' => 'Jl. Baru No. 2'], $now + 2);
            }
        });
        $this->keepForm($token, ['customer_address' => 'Jl. Lama No. 1'], $now + 1)->assertExactJson(['kept' => true]);
        $newer->assertServerError();
        $this->keepForm($token, ['customer_address' => 'Jl. Baru No. 2'], $now + 2)->assertExactJson(['kept' => true]);
        $this->assertSame('Jl. Baru No. 2', CheckoutMember::draft(session('checkout_key'))['customer_address']);
    }

    public function test_every_field_of_the_page_is_kept(): void
    {
        $token = $this->token();
        preg_match_all('/<(?:input|textarea|select)\b[^>]*\bname="([a-z_]+)(?:\[\])?"/', $this->get(route('cart.checkout.show'))->getContent(), $found);
        $this->assertContains('customer_note', $found[1]);
        // The last two are the member card's own; its boxes come from the script.
        $fields = array_values(array_unique([...array_diff($found[1], ['_token', 'checkout_quote', 'checkout_key']), 'points', 'vouchers']));
        $this->keepForm($token, ['vouchers' => [self::STAMP]] + array_fill_keys($fields, '1'));
        $this->assertEqualsCanonicalizing([...$fields, 'checkout_step'], array_keys(CheckoutMember::draft(session('checkout_key'))));
    }

    public function test_everything_is_gone_after_the_order(): void
    {
        $token = $this->token();
        $this->prove($token, self::MEMBER);
        $this->keepForm($token, ['customer_name' => 'UJI Penerima Sintetis']);
        $key = session('checkout_key');
        $this->post(route('cart.checkout'), $this->form(['points' => 10]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($key, OnlineOrder::sole()->checkout_key);
        $this->assertSame([null, null], [CheckoutMember::proven($key), CheckoutMember::draft($key)]);
        foreach ([$this->memberStatus($token), $this->startMember($token)] as $answer) {
            $answer->assertExactJson(['state' => 'off']);
        }
        // A page that is still open in another tab does not bring it back.
        $this->keepForm($token, ['customer_name' => 'UJI Lagi'])->assertExactJson(['kept' => false]);
        $names = array_keys((fn (): array => $this->storage)->call(Cache::getStore()));
        $this->assertSame([], preg_grep('/checkout-member:/', $names), 'no code, number, wallet or form stays behind');

        // The next cart is a new checkout: nobody is known yet.
        $next = $this->openCheckout([$this->variant => 1]);
        $this->assertNotSame($token, $next['token']);
        $this->assertSame([false, false], [$next['started'], $next['kept']]);
        $this->memberStatus($next['token'])->assertExactJson(['state' => 'ready']);
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function nonsense(): array
    {
        $code = ['available' => true, 'id' => '0b9f6f0e-5d1c-7c7a-9a43-3f0f2c1d0009', 'code' => 'PAKAI-POIN-2345-6789', 'expires_at' => '2026-12-24T12:30:00.000Z'];

        return [
            'offer without a yes or no' => ['offer', ['available' => 'ya']],
            'offer that is a list' => ['offer', 'ya'],
            'code without an id' => ['code', ['id' => '7'] + $code],
            'code in another form' => ['code', ['code' => 'PAKAI-POIN-1OIL-0000'] + $code],
            'code with a tail' => ['code', ['code' => "PAKAI-POIN-2345-6789\n"] + $code],
            'code without an end' => ['code', ['expires_at' => 'besok'] + $code],
            'code with an impossible end' => ['code', ['expires_at' => '2026-13-41T12:30:00.000Z'] + $code],
            'unknown status' => ['status', ['status' => 'mungkin', 'phone' => null]],
            'verified without a number' => ['status', ['status' => 'verified', 'phone' => null]],
            'verified with a written number' => ['status', ['status' => 'verified', 'phone' => '0812-3456-7890']],
            'verified with a list' => ['status', ['status' => 'verified', 'phone' => ['6281234567890']]],
        ];
    }

    #[DataProvider('nonsense')]
    public function test_an_answer_in_another_form_is_no_answer(string $question, mixed $data): void
    {
        $this->appFails = fn () => Http::response(['data' => $data]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^qammaris_app_(invalid_proof|members_unavailable)$/');
        $app = app(QammarisAppClient::class);
        match ($question) {
            'offer' => $app->phoneProofsAvailable(),
            'code' => $app->createPhoneProof(),
            'status' => $app->phoneProof('0b9f6f0e-5d1c-7c7a-9a43-3f0f2c1d0009'),
        };
    }
}
