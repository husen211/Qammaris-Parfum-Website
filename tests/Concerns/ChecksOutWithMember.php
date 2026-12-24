<?php

namespace Tests\Concerns;

use App\Actions\Orders\CheckoutMember;
use App\Http\Requests\Cart\CheckoutRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\QammarisAppClient;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * MEMBER-03: a two-step website checkout next to a small stand-in for Qammaris App: its codes (App ADR 0058), the wallet, the
 * tier benefits and the redemption of an order. Numbers, names and vouchers are synthetic.
 */
trait ChecksOutWithMember
{
    protected const MEMBER = '6280000000501';

    protected const OTHER_MEMBER = '6280000000502';

    protected const STAMP = '0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d0001';

    protected const SAME_STAMP = '0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d0002';

    protected const TIER = '0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d0003';

    /** The Owner's switch "Pakai poin di website" at the App. */
    protected bool $offersCodes = true;

    /** Answers this instead of the App: null = the App works. Gets the request, returns a response or throws. */
    protected ?Closure $appFails = null;

    /** Runs once while the App answers whether a code came in. */
    protected ?Closure $whileAsked = null;

    /** @var array<string, array{code: string, status: string, phone: ?string, until: int}> the App's codes by id */
    protected array $codes = [];

    /** @var array<string, array<string, mixed>> number => wallet; another number is not a member */
    protected array $wallets = [];

    /** @var list<string> what the App was asked, "POST /members/wallet" */
    protected array $asked = [];

    protected function setUpMemberCheckout(): void
    {
        $this->withoutVite();
        Queue::fake();
        foreach (['checkout-min', 'checkout-hour', 'shipping-quote-min', 'shipping-area-min', 'checkout-member-min', 'checkout-member-hour', 'checkout-member-status-min', 'checkout-member-keep-min'] as $limit) {
            RateLimiter::clear($limit.'|127.0.0.1');
        }
        config([
            'orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true,
            'orders.shipping_quotes.enabled' => true, 'orders.member_benefits.enabled' => true, 'orders.member_redeem.enabled' => true,
            'services.biteship.key' => 'biteship_test.synthetic', 'services.biteship.base_url' => 'https://api.biteship.com',
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $this->wallets = [
            self::MEMBER => $this->wallet('UJI Pemesan Sintetis', 'gold', 149, [
                $this->voucher(self::TIER, 'tier', 'Voucher Gold', 50000, 200000, '2027-02-28'),
                $this->voucher(self::STAMP, 'stamp', 'Hadiah stamp', 25000, 100000, '2026-12-31'),
                $this->voucher(self::SAME_STAMP, 'stamp', 'Hadiah stamp', 25000, 100000, '2027-01-15'),
            ]),
            self::OTHER_MEMBER => $this->wallet('UJI Lain Sintetis', null, 40, []),
        ];
        Http::fake(fn (HttpRequest $request) => $this->answer($request));
    }

    protected function wallet(string $name, ?string $tier, int $balance, array $vouchers): array
    {
        return ['member' => true, 'name' => $name, 'tier' => $tier, 'points' => ['balance' => $balance, 'applied' => 0, 'rupiah_per_point' => 250], 'vouchers' => $vouchers];
    }

    protected function voucher(string $id, string $kind, string $label, int $value, int $minimum, string $expires): array
    {
        return ['id' => $id, 'kind' => $kind, 'label' => $label, 'value' => $value, 'min_spend' => $minimum, 'expires_on' => $expires, 'applied' => false];
    }

    /** The chat with this code reaches the App; `null` = WhatsApp hid the sender's number. The first readable sender owns the code. */
    protected function chat(string $code, ?string $phone): void
    {
        foreach ($this->codes as $id => $row) {
            if ($row['code'] === $code && $row['until'] > now()->getTimestamp() && $row['phone'] === null) {
                $this->codes[$id] = ['status' => $phone === null ? 'hidden' : 'verified', 'phone' => $phone] + $row;
            }
        }
    }

    /** Opens the checkout with this cart and returns what the page got for the member card. */
    protected function openCheckout(array $cart): ?array
    {
        $entries = [];
        foreach ($cart as $id => $quantity) {
            $entries[$id] = ['variant_id' => $id, 'quantity' => $quantity];
        }

        return $this->withSession(['cart' => $entries])->get(route('cart.checkout.show'))->assertOk()->viewData('memberPoints');
    }

    /** `$givenUp`: "Ganti nomor" while the card shows this number. */
    protected function startMember(string $token, ?string $givenUp = null): TestResponse
    {
        return $this->postJson(route('cart.checkout.member'), ['token' => $token, 'given_up' => $givenUp]);
    }

    protected function memberStatus(string $token): TestResponse
    {
        return $this->postJson(route('cart.checkout.member.status'), ['token' => $token]);
    }

    protected function keepForm(string $token, array $draft, ?int $at = null): TestResponse
    {
        return $this->postJson(route('cart.checkout.member.keep'), ['token' => $token, 'draft' => $draft, 'at' => $at ?? now()->getTimestampMs()]);
    }

    /** The whole way: a code, the chat from this number, and the page that asks again. */
    protected function prove(string $token, string $phone): array
    {
        $this->chat($this->startMember($token)->assertOk()->json('code'), $phone);
        $this->travel(2)->seconds();

        return $this->memberStatus($token)->assertOk()->json();
    }

    protected function askedFor(string $call): int
    {
        return count(array_keys($this->asked, $call, true));
    }

    /** The form as the page posts it: a proven number that is not the recipient's stands there as the buyer's (checkout-member.js). */
    protected function form(array $overrides = []): array
    {
        $form = array_replace([
            'customer_name' => 'UJI Penerima Sintetis', 'customer_phone' => '0800 0000 0101', 'delivery' => 'pickup',
            'packaging' => 'no_paperbag', 'payment_preference' => 'transfer',
            'checkout_quote' => session('checkout_quote'), 'checkout_key' => session('checkout_key'),
        ], $overrides);
        $proven = CheckoutMember::proven((string) session('checkout_key'));

        return $proven === null || $proven === PhoneNumber::normalize(CheckoutRequest::phone($form['customer_phone']))
            ? $form : $form + ['other_buyer' => '1', 'buyer_phone' => '+'.$proven];
    }

    protected function variant(string $name, int $price): ProductVariant
    {
        $brand = Brand::firstOrCreate(['name' => 'E2E Brand Sintetis'], ['is_active' => true]);
        $category = Category::firstOrCreate(['name' => 'EDP']);
        $product = Product::create([
            'brand_id' => $brand->id, 'category_id' => $category->id, 'name' => $name, 'description' => 'Sintetis.',
            'base_price' => $price, 'gender' => 'Unisex', 'is_active' => true,
            'availability_status' => 'available', 'availability_source' => 'qammaris_app',
        ]);

        return ProductVariant::create(['product_id' => $product->id, 'volume' => 50, 'price' => $price, 'sku' => 'MEMBER03-'.uniqid(), 'stock' => 5, 'is_active' => true]);
    }

    private function answer(HttpRequest $request)
    {
        $url = $request->url();
        if (str_contains($url, 'api.biteship.com/v1/rates')) {
            return Http::response(['success' => true, 'pricing' => [
                ['courier_code' => 'gojek', 'courier_service_code' => 'instant', 'price' => 20500, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'hours'],
            ]]);
        }
        if (str_contains($url, 'api.biteship.com/v1/maps/areas')) {
            return Http::response(['success' => true, 'areas' => [['id' => 'IDPALUBARAT94221', 'name' => 'Palu Barat, Palu, Sulawesi Tengah. 94221']]]);
        }
        if (! str_starts_with($url, 'https://api.qammarisapp.test/api/public/v1/')) {
            return Http::response('', 503);
        }
        $path = substr($url, strlen('https://api.qammarisapp.test/api/public/v1'));
        $this->asked[] = $request->method().' '.$path;
        if ($request->header('X-Api-Key') !== ['synthetic-website-key']) {
            return self::refused(401, 'WEBSITE_API_KEY_INVALID');
        }
        if ($this->appFails) {
            return ($this->appFails)($request);
        }
        $body = json_decode($request->body() ?: '[]', true) ?? [];

        return match (true) {
            $path === '/members/phone-proofs' && $request->method() === 'GET' => Http::response(['data' => ['available' => $this->offersCodes]]),
            $path === '/members/phone-proofs' => Http::response(['data' => $this->offersCodes ? $this->newCode() : ['available' => false]]),
            str_starts_with($path, '/members/phone-proofs/') => $this->codeAnswer(substr($path, strlen('/members/phone-proofs/'))),
            $path === '/members/wallet' => Http::response(['data' => $this->wallets[$body['phone']] ?? ['member' => false]]),
            $path === '/members/benefits' => $this->benefits($body['phone']),
            str_ends_with($path, '/member-redemption') => $this->redemption($request->method(), $body),
            default => Http::response('', 503),
        };
    }

    private static function refused(int $status, string $code)
    {
        return Http::response(['detail' => 'x', 'error' => ['code' => $code, 'message' => 'x']], $status);
    }

    private function newCode(): array
    {
        $half = fn (): string => collect(range(1, 4))->map(fn () => '23456789BCDFGHJKMNPQRSTVWXYZ'[random_int(0, 27)])->join('');
        $id = (string) Str::uuid7();
        $this->codes[$id] = ['code' => 'PAKAI-POIN-'.$half().'-'.$half(), 'status' => 'waiting', 'phone' => null, 'until' => now()->getTimestamp() + 1800];

        return ['available' => true, 'id' => $id, 'code' => $this->codes[$id]['code'], 'expires_at' => now()->addMinutes(30)->utc()->format('Y-m-d\TH:i:s.v\Z')];
    }

    private function codeAnswer(string $id)
    {
        [$hook, $this->whileAsked] = [$this->whileAsked, null];
        $row = $this->codes[$id] ?? null;
        $hook && $hook();
        if ($row === null) {
            return self::refused(404, 'PHONE_PROOF_NOT_FOUND');
        }
        $status = $row['status'] === 'waiting' && $row['until'] <= now()->getTimestamp() ? 'expired' : $row['status'];

        return Http::response(['data' => ['status' => $status, 'phone' => $row['phone'], 'verified_at' => $row['phone'] === null ? null : '2026-12-24T10:00:00.000Z',
            'expires_at' => gmdate('Y-m-d\TH:i:s.000\Z', $row['until'])]]);
    }

    private function benefits(string $phone)
    {
        $gold = ($this->wallets[$phone]['tier'] ?? null) === 'gold';
        $benefit = ['eligible' => $gold, 'min_spend' => $gold ? 300000 : null];

        return Http::response(['data' => ['member' => isset($this->wallets[$phone]), 'tier' => $this->wallets[$phone]['tier'] ?? null, 'free_local_shipping' => $benefit, 'free_paperbag' => $benefit]]);
    }

    private function redemption(string $method, array $body)
    {
        if ($method === 'DELETE') {
            return Http::response(['data' => ['released' => true, 'balance_after' => 149]]);
        }
        $used = collect($this->wallets[$body['phone']]['vouchers'])->whereIn('id', $body['voucher_ids'])
            ->map(fn (array $voucher): array => ['id' => $voucher['id'], 'kind' => $voucher['kind'], 'label' => $voucher['label'], 'discount' => $voucher['value']])->values();
        $points = $body['points'] * QammarisAppClient::RUPIAH_PER_POINT;

        return Http::response(['data' => ['points' => $body['points'], 'points_discount' => $points, 'vouchers' => $used->all(), 'voucher_discount' => $used->sum('discount'),
            'discount' => $points + $used->sum('discount'), 'balance_after' => $this->wallets[$body['phone']]['points']['balance'] - $body['points']]]);
    }
}
