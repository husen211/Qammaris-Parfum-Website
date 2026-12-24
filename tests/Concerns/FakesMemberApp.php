<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/** A small stand-in for Qammaris App's wallet and redemption endpoints (App plan 0040), for one synthetic member and one order. */
trait FakesMemberApp
{
    /** Synthetic number and its App form. */
    protected const PHONE = '0800 0000 0101';

    protected const MEMBER = '6280000000101';

    protected const STAMP = '0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d0001';

    protected const TIER = '0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d0002';

    /** What the fake App holds for the order: points and voucher ids. */
    protected array $held = ['points' => 0, 'vouchers' => []];

    protected int $balance = 200;

    /**
     * Next answer for PUT/DELETE: null = normal; 'timeout', 'bad_gateway' or 'malformed' (the App applied it, the answer
     * is lost or broken); 'switched_off' (the App's own 503, nothing applied); or an App error code (409). One answer for
     * both, or one per method: ['PUT' => 'POINTS_INSUFFICIENT', 'DELETE' => 'timeout'].
     *
     * @var string|array<string, ?string>|null
     */
    protected string|array|null $fail = null;

    protected bool $member = true;

    protected bool $walletDown = false;

    /** @var list<array{method: string, url: string, body: array}> */
    protected array $calls = [];

    protected function fakeMemberApp(): void
    {
        config([
            'orders.member_redeem.enabled' => true, 'orders.member_benefits.enabled' => false,
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        Http::fake(fn (HttpRequest $request) => $this->memberApp($request));
    }

    private function memberApp(HttpRequest $request)
    {
        $body = json_decode($request->body() ?: '[]', true) ?? [];
        $this->calls[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => $body];
        $vouchers = [
            self::STAMP => ['kind' => 'stamp', 'label' => 'Hadiah stamp', 'value' => 100000, 'min_spend' => 300000, 'expires_on' => '2027-01-31'],
            self::TIER => ['kind' => 'tier', 'label' => 'Voucher Platinum', 'value' => 50000, 'min_spend' => 300000, 'expires_on' => '2027-02-10'],
        ];
        if (str_ends_with($request->url(), '/members/wallet')) {
            if ($this->walletDown) {
                return Http::response('', 503);
            }

            return Http::response(['data' => $this->member ? [
                'member' => true, 'name' => 'UJI Member Sintetis', 'tier' => 'gold',
                'points' => ['balance' => $this->balance, 'applied' => $this->held['points'], 'rupiah_per_point' => 250],
                'vouchers' => collect($vouchers)->map(fn ($voucher, $id) => ['id' => $id] + $voucher + ['applied' => in_array($id, $this->held['vouchers'], true)])->values()->all(),
            ] : ['member' => false]]);
        }
        if (str_ends_with($request->url(), '/member-redemption')) {
            $fail = is_array($this->fail) ? ($this->fail[$request->method()] ?? null) : $this->fail;
            if (in_array($fail, ['timeout', 'bad_gateway', 'malformed'], true)) {
                // The App applies it, but no clear answer arrives.
                $this->hold($request->method() === 'PUT' ? $body : []);

                return match ($fail) {
                    'timeout' => throw new ConnectionException('timed out'),
                    'bad_gateway' => Http::response('<html>Bad gateway</html>', 502),
                    'malformed' => Http::response(['data' => ['points' => 'banyak']]),
                };
            }
            if ($fail === 'switched_off') {
                return Http::response(['error' => ['code' => 'MEMBER_BENEFITS_DISABLED', 'message' => 'x']], 503);
            }
            if ($fail !== null) {
                return Http::response(['error' => ['code' => $fail, 'message' => 'x']], 409);
            }
            if ($request->method() === 'DELETE') {
                $released = $this->held['points'] > 0 || $this->held['vouchers'] !== [];
                $this->hold([]);

                return Http::response(['data' => ['released' => $released, 'balance_after' => $this->balance]]);
            }
            $this->hold($body);
            $used = collect($body['voucher_ids'])->map(fn ($id) => ['id' => $id, 'kind' => $vouchers[$id]['kind'], 'label' => $vouchers[$id]['label'], 'discount' => $vouchers[$id]['value']])->values()->all();
            $voucherDiscount = (int) collect($used)->sum('discount');

            return Http::response(['data' => [
                'points' => $body['points'], 'points_discount' => $body['points'] * 250, 'vouchers' => $used, 'voucher_discount' => $voucherDiscount,
                'discount' => $body['points'] * 250 + $voucherDiscount, 'balance_after' => $this->balance,
            ]]);
        }

        return Http::response('', 503);
    }

    /** @param  array{points?: int, voucher_ids?: list<string>}  $asked  empty: everything goes back */
    private function hold(array $asked): void
    {
        $this->balance += $this->held['points'] - ($asked['points'] ?? 0);
        $this->held = ['points' => $asked['points'] ?? 0, 'vouchers' => $asked['voucher_ids'] ?? []];
    }
}
