<?php

namespace App\Services;

use App\Exceptions\QammarisAppRefused;
use App\Support\QammarisAppUrl;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class QammarisAppClient
{
    /** W2: at most this many invalid product rows are skipped in one page; more refuses the page. */
    private const MAX_SKIPPED_PER_PAGE = 10;

    private const PRODUCT_FIELDS = ['id', 'sku', 'name', 'brand', 'department_code', 'price', 'normal_price', 'source',
        'availability', 'restock_eta', 'stock_status_at', 'active', 'merged_into', 'hidden', 'revision', 'change_seq'];

    public function configured(): bool
    {
        $base = (string) config('qammaris_app.base_url');
        $url = parse_url($base);

        return QammarisAppUrl::allowed($base) && is_array($url)
            && ! isset($url['query']) && ! isset($url['fragment'])
            && trim((string) config('qammaris_app.api_key')) !== ''
            && trim((string) config('qammaris_app.webhook_secret')) !== '';
    }

    public function changes(int $checkpoint): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('qammaris_app_not_configured');
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-Api-Key' => config('qammaris_app.api_key')])
                ->connectTimeout(3)->timeout(8)
                ->withOptions(['allow_redirects' => false])
                ->get(rtrim(config('qammaris_app.base_url'), '/').'/products/changes', [
                    'after_seq' => $checkpoint, 'limit' => 200,
                ]);
            if (! $response->successful() || strlen($response->body()) > 2 * 1024 * 1024) {
                throw new RuntimeException('invalid_response');
            }
            $payload = $response->json();
        } catch (Throwable) {
            // Do not retain HTTP exceptions: they can contain credentials or response bodies.
            throw new RuntimeException('qammaris_app_feed_unavailable');
        }

        if (! is_array($payload) || ! isset($payload['data'], $payload['meta'])
            || ! is_array($payload['data']) || ! array_is_list($payload['data'])
            || count($payload['data']) > 200 || ! is_array($payload['meta'])
            || ! is_int($payload['meta']['next_seq'] ?? null)
            || ! is_bool($payload['meta']['has_more'] ?? null)) {
            throw new RuntimeException('qammaris_app_invalid_feed');
        }

        $next = $payload['meta']['next_seq'];
        $more = $payload['meta']['has_more'];
        if ($next < $checkpoint || $next > 9007199254740991 || ($more && $next === $checkpoint)) {
            throw new RuntimeException('qammaris_app_invalid_checkpoint');
        }

        $previous = $checkpoint;
        $data = [];
        $skipped = [];
        foreach ($payload['data'] as $index => $row) {
            // Order is the feed's own structure: a row that is not an object or has no usable change_seq makes the
            // page untrustworthy as a whole (refused, checkpoint kept, error shown); W2 skips only rows in order.
            $seq = is_array($row) ? ($row['change_seq'] ?? null) : null;
            if (! is_int($seq) || $seq <= $previous || $seq > $next) {
                throw new RuntimeException('qammaris_app_invalid_checkpoint');
            }
            $previous = $seq;
            $problems = $this->productProblems($row);
            $id = is_string($row['id'] ?? null) && Str::isUuid($row['id']) ? Str::lower($row['id']) : null;
            if ($problems !== []) {
                // W2: one bad product must not hold every price and stock behind it; it is skipped and reported.
                // A broken row may still hide its product, never show it: showing needs a valid row (price, stock).
                // An older valid row of the same product in this page is superseded by this one and not applied,
                // except that a hide it carried still holds (tombstone fields are never ignored).
                $hides = $id !== null && (self::saysHidden($row) || (isset($data[$id]) && self::saysHidden($data[$id])));
                $skipped[] = ['index' => $index, 'id' => $id, 'change_seq' => $seq, 'fields' => $problems,
                    'hidden' => $hides ? true : null];
                unset($data[$id]);

                continue;
            }
            // The same product twice in one page: only its newest row counts (rows are in change_seq order).
            $row['normal_price'] = self::normalPrice($row);
            $data[Str::lower($row['id'])] = Arr::only($row, self::PRODUCT_FIELDS);
        }
        $data = array_values($data);

        // Many bad rows means the feed's shape changed, not one odd product: refuse the page and keep the checkpoint.
        if (count($skipped) > self::MAX_SKIPPED_PER_PAGE) {
            throw new RuntimeException('qammaris_app_invalid_product');
        }
        if ($more && $data === [] && $skipped === []) {
            throw new RuntimeException('qammaris_app_empty_continuation');
        }
        if ($more && $next !== $previous) {
            throw new RuntimeException('qammaris_app_invalid_checkpoint');
        }

        return ['data' => $data, 'next_seq' => $next, 'has_more' => $more, 'skipped' => $skipped];
    }

    /**
     * Names of the fields that make a feed row unusable (empty = valid). Values are never returned: they come from
     * outside and may be large.
     *
     * @return list<string>
     */
    private function productProblems(array $row): array
    {
        $rules = [
            'id' => ['required', 'uuid'],
            'sku' => ['present', 'nullable', 'string', 'max:4096'],
            'name' => ['required', 'string', 'max:4096'],
            'brand' => ['present', 'nullable', 'string', 'max:4096'],
            'department_code' => ['present', 'nullable', 'string', 'max:191'],
            'price' => ['present', 'nullable', 'integer', 'min:0', 'max:9007199254740991'],
            'source' => ['required', Rule::in(['majoo', 'app'])],
            'availability' => ['required', Rule::in(['available', 'sold_out', 'unknown'])],
            'restock_eta' => ['present', 'nullable', 'date_format:Y-m-d'],
            'stock_status_at' => ['present', 'nullable', 'date'],
            'active' => ['required', 'boolean'],
            'merged_into' => ['present', 'nullable', 'uuid'],
            'hidden' => ['required', 'boolean'],
            'revision' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
            'change_seq' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
        ];
        $problems = Validator::make($row, $rules)->errors()->keys();
        foreach (['revision', 'change_seq', 'active', 'hidden'] as $field) {
            $strict = in_array($field, ['active', 'hidden'], true) ? is_bool($row[$field] ?? null) : is_int($row[$field] ?? null);
            if (! $strict) {
                $problems[] = $field;
            }
        }
        if (array_key_exists('price', $row) && $row['price'] !== null && ! is_int($row['price'])) {
            $problems[] = 'price';
        }
        $problems = array_values(array_unique($problems));
        if ($problems !== []) {
            return $problems;
        }
        if ($row['revision'] !== $row['change_seq']) {
            return ['revision'];
        }
        if ($row['hidden'] !== (! $row['active'] || $row['merged_into'] !== null || $row['department_code'] === 'lainnya')) {
            return ['hidden'];
        }

        return [];
    }

    /**
     * APP-DISCOUNT-01: the price before the App's discount, sent only while one runs. It is shown struck through and
     * nothing is charged from it, so an odd value is dropped instead of holding back the row's price and stock.
     */
    private static function normalPrice(array $row): ?int
    {
        $normal = $row['normal_price'] ?? null;

        return is_int($normal) && is_int($row['price']) && $normal > $row['price'] && $normal <= 99999999 ? $normal : null;
    }

    /**
     * W2: whether a row says its product is hidden through any one field that can be read (BUSINESS_RULES: active,
     * merged_into and hidden are never ignored). Only hiding is taken from a broken row, so one clear signal is enough.
     */
    private static function saysHidden(array $row): bool
    {
        $merged = $row['merged_into'] ?? null;

        return ($row['hidden'] ?? null) === true || ($row['active'] ?? null) === false
            || (is_string($merged) && Str::isUuid($merged)) || ($row['department_code'] ?? null) === 'lainnya';
    }

    /**
     * STOCK-01 (Owner 2026-12-18): shelf stock per App product, to refuse a cart above it. Server to server only; the
     * number is never shown to a customer. `null` = the App does not sell that product (unknown, inactive or merged).
     *
     * @param  list<string>  $ids  App product UUIDs (at most 50)
     * @return array<string, ?int> UUID => stock
     *
     * @throws RuntimeException when the App is not configured, cannot answer, or answers something else
     */
    public function stock(array $ids): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('qammaris_app_not_configured');
        }
        $ids = array_values(array_unique($ids));
        if ($ids === [] || count($ids) > 50) {
            throw new RuntimeException('qammaris_app_invalid_stock_request');
        }

        try {
            $response = Http::acceptJson()->asJson()
                ->withHeaders(['X-Api-Key' => config('qammaris_app.api_key')])
                ->connectTimeout(2)->timeout(4)
                ->withOptions(['allow_redirects' => false])
                ->post(rtrim(config('qammaris_app.base_url'), '/').'/products/stock', ['ids' => $ids]);
            if (! $response->successful() || strlen($response->body()) > 16384) {
                throw new RuntimeException('invalid_response');
            }
            $data = $response->json('data');
        } catch (Throwable) {
            // Do not retain HTTP exceptions: they can contain the key.
            throw new RuntimeException('qammaris_app_stock_unavailable');
        }

        $stock = [];
        foreach (is_array($data) ? $data : [] as $row) {
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            $quantity = is_array($row) && array_key_exists('stock_qty', $row) ? $row['stock_qty'] : false;
            if (! is_string($id) || ! in_array($id, $ids, true) || ! ($quantity === null || (is_int($quantity) && $quantity >= 0))) {
                throw new RuntimeException('qammaris_app_invalid_stock');
            }
            $stock[$id] = $quantity;
        }
        if (count($stock) !== count($ids)) {
            throw new RuntimeException('qammaris_app_invalid_stock');
        }

        return $stock;
    }

    /**
     * MEMBER-01: the member tier of a WhatsApp number and whether that tier has free local ongkir and (PAPERBAG-01) a
     * free paperbag (contract: docs/integrations/MEMBER_BENEFITS_V1_DRAFT.md). The number goes in the body, never in a
     * URL. The App answers `member: false` for a number it does not know; it never sends a name, points or spend.
     *
     * @return array{member: bool, tier: ?string, free_local_shipping: array{eligible: bool, min_spend: ?int}, free_paperbag: array{eligible: bool, min_spend: ?int}}
     *
     * @throws RuntimeException when the App is not configured, cannot answer, or answers something else
     */
    public function memberBenefits(string $phone): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('qammaris_app_not_configured');
        }

        try {
            $response = Http::acceptJson()->asJson()
                ->withHeaders(['X-Api-Key' => config('qammaris_app.api_key')])
                ->connectTimeout(3)->timeout(5)
                ->withOptions(['allow_redirects' => false])
                ->post(rtrim(config('qammaris_app.base_url'), '/').'/members/benefits', ['phone' => $phone]);
            if (! $response->successful() || strlen($response->body()) > 4096) {
                throw new RuntimeException('invalid_response');
            }
            $data = $response->json('data');
        } catch (Throwable) {
            // Do not retain HTTP exceptions: they can contain the key or the number.
            throw new RuntimeException('qammaris_app_members_unavailable');
        }

        $shipping = is_array($data) ? ($data['free_local_shipping'] ?? null) : null;
        $tier = is_array($data) ? ($data['tier'] ?? null) : null;
        $minimum = is_array($shipping) ? ($shipping['min_spend'] ?? null) : null;
        if (! is_array($data) || ! is_bool($data['member'] ?? null) || ! is_array($shipping) || ! is_bool($shipping['eligible'] ?? null)
            || ($tier !== null && ! array_key_exists((string) (is_string($tier) ? $tier : ''), (array) config('orders.member_benefits.tiers')))
            || ($minimum !== null && (! is_int($minimum) || $minimum < 0 || $minimum > 1_000_000_000))
            // A benefit always belongs to a member with a tier and a known minimum (0 = no minimum).
            || ($shipping['eligible'] && (! $data['member'] || $tier === null || $minimum === null))) {
            throw new RuntimeException('qammaris_app_invalid_member');
        }

        // PAPERBAG-01: added later. An App that does not send it yet, or sends something else, means the usual price for
        // the paperbag and leaves the free ongkir as it is.
        $paperbag = is_array($data['free_paperbag'] ?? null) ? $data['free_paperbag'] : [];
        $paperbagMinimum = $paperbag['min_spend'] ?? null;
        $freePaperbag = ($paperbag['eligible'] ?? null) === true && $data['member'] && $tier !== null
            && is_int($paperbagMinimum) && $paperbagMinimum >= 0 && $paperbagMinimum <= 1_000_000_000;

        return [
            'member' => $data['member'], 'tier' => $tier,
            'free_local_shipping' => ['eligible' => $shipping['eligible'], 'min_spend' => $minimum],
            'free_paperbag' => ['eligible' => $freePaperbag, 'min_spend' => $freePaperbag ? $paperbagMinimum : null],
        ];
    }

    /**
     * MEMBER-02 step 4 (App plan 0040): a member's points and the App vouchers usable today, only for a number known to be
     * that member's own: by staff on the order page, or proven at the checkout (`phoneProof`). Never for a number a visitor
     * only typed. With `$orderId`, what that order already holds comes back with `applied`. The number goes in the body.
     * `member: false` for a number the App does not know.
     *
     * @return array{member: bool, name: ?string, tier: ?string, points: array{balance: int, applied: int, rupiah_per_point: int}|null,
     *     vouchers: list<array{id: string, kind: string, label: string, value: int, min_spend: int, expires_on: string, applied: bool}>}
     *
     * @throws RuntimeException when the App is not configured, cannot answer, or answers something else
     */
    public function memberWallet(string $phone, ?string $orderId = null): array
    {
        // Somebody is looking at the page this is for: a hanging App must not hold it long.
        $data = $this->memberCall('post', '/members/wallet', array_filter(['phone' => $phone, 'order_id' => $orderId], fn ($value) => $value !== null), 16384, false, 2, 4);
        if (! is_bool($data['member'] ?? null)) {
            throw new RuntimeException('qammaris_app_invalid_wallet');
        }
        if (! $data['member']) {
            return ['member' => false, 'name' => null, 'tier' => null, 'points' => null, 'vouchers' => []];
        }
        $points = $data['points'] ?? null;
        $tier = $data['tier'] ?? null;
        if (! is_string($data['name'] ?? null) || ! is_array($points) || ! is_int($points['balance'] ?? null) || ! is_int($points['applied'] ?? null)
            || $points['applied'] < 0 || ($points['rupiah_per_point'] ?? null) !== self::RUPIAH_PER_POINT
            || ($tier !== null && ! array_key_exists((string) (is_string($tier) ? $tier : ''), (array) config('orders.member_benefits.tiers')))
            || ! is_array($data['vouchers'] ?? null) || ! array_is_list($data['vouchers']) || count($data['vouchers']) > 50) {
            throw new RuntimeException('qammaris_app_invalid_wallet');
        }
        $vouchers = [];
        foreach ($data['vouchers'] as $voucher) {
            if (! is_array($voucher) || Validator::make($voucher, [
                'id' => ['required', 'uuid'], 'kind' => ['required', Rule::in(['stamp', 'tier'])], 'label' => ['required', 'string', 'max:60'],
                'value' => ['required', 'integer', 'min:0', 'max:1000000000'], 'min_spend' => ['required', 'integer', 'min:0', 'max:1000000000'],
                'expires_on' => ['required', 'date_format:Y-m-d'], 'applied' => ['required', 'boolean'],
            ])->fails() || ! is_int($voucher['value']) || ! is_int($voucher['min_spend']) || ! is_bool($voucher['applied'])) {
                throw new RuntimeException('qammaris_app_invalid_wallet');
            }
            $vouchers[] = Arr::only($voucher, ['id', 'kind', 'label', 'value', 'min_spend', 'expires_on', 'applied']);
        }

        return ['member' => true, 'name' => mb_substr($data['name'], 0, 120), 'tier' => $tier,
            'points' => ['balance' => $points['balance'], 'applied' => $points['applied'], 'rupiah_per_point' => self::RUPIAH_PER_POINT], 'vouchers' => $vouchers];
    }

    /**
     * MEMBER-03 (App ADR 0058): whether a customer can prove their WhatsApp number now: the Owner's switch at the App is on
     * and the App reads the chats that come in. An older App that does not know the question cannot.
     *
     * @throws RuntimeException when the App is not configured, cannot answer, or answers something else
     */
    public function phoneProofsAvailable(): bool
    {
        return $this->phoneProofOffer('get') !== null;
    }

    /**
     * MEMBER-03: a new code for the customer to send from their own WhatsApp to the store's number; `phoneProof` then tells
     * whose number it came from. Null when that is not possible now.
     *
     * @return array{id: string, code: string, until: int}|null `until`: when it runs out, in unix seconds
     *
     * @throws RuntimeException when the App is not configured, cannot answer, or answers something else
     */
    public function createPhoneProof(): ?array
    {
        $data = $this->phoneProofOffer('post');
        if ($data === null) {
            return null;
        }
        if (! Str::isUuid($data['id'] ?? null) || ! is_string($data['code'] ?? null) || preg_match(self::PROOF_CODE, $data['code']) !== 1
            || ! is_string($data['expires_at'] ?? null) || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d{1,6})?Z$/D', $data['expires_at']) !== 1
            || ($until = strtotime($data['expires_at'])) === false) {
            throw new RuntimeException('qammaris_app_invalid_proof');
        }

        return ['id' => $data['id'], 'code' => $data['code'], 'until' => $until];
    }

    /**
     * MEMBER-03: whether a code came in, and from which number (digits with the country code, only when `verified`).
     * `hidden`: it came, but WhatsApp did not show the sender's number; until it runs out the same code can still be sent
     * from another number. Null when the App does not have this code any more.
     *
     * @return array{status: string, phone: ?string}|null
     *
     * @throws RuntimeException when the App is not configured, cannot answer, or answers something else
     */
    public function phoneProof(string $id): ?array
    {
        try {
            $data = $this->memberCall('get', '/members/phone-proofs/'.rawurlencode($id), null, 1024, true, 2, 4);
        } catch (QammarisAppRefused $refused) {
            return $refused->appCode === 'PHONE_PROOF_NOT_FOUND' ? null : throw $refused;
        }
        $status = $data['status'] ?? null;
        $phone = $status === 'verified' ? ($data['phone'] ?? null) : null;
        if (! in_array($status, ['waiting', 'verified', 'hidden', 'expired'], true)
            || ($status === 'verified' && (! is_string($phone) || preg_match('/^[1-9][0-9]{7,14}$/D', $phone) !== 1))) {
            throw new RuntimeException('qammaris_app_invalid_proof');
        }

        return ['status' => $status, 'phone' => $phone];
    }

    /** @return array<string, mixed>|null the App's answer about codes, or null when it does not make them now */
    private function phoneProofOffer(string $method): ?array
    {
        try {
            $data = $this->memberCall($method, '/members/phone-proofs', null, 1024, true, 2, 4);
        } catch (QammarisAppRefused $refused) {
            // Members switched off there, or an older App. Any other refusal (wrong key, too many requests) says nothing about it.
            return $refused->status === 404 || in_array($refused->appCode, self::SWITCHED_OFF, true) ? null : throw $refused;
        }
        if (! is_bool($data['available'] ?? null)) {
            throw new RuntimeException('qammaris_app_invalid_proof');
        }

        return $data['available'] ? $data : null;
    }

    /**
     * MEMBER-02 step 4: asks the App to hold exactly these points and vouchers for the order (declarative: what is not
     * asked any more goes back). The App checks the balance and the vouchers and keeps the ledger.
     *
     * @param  array{order_number: string, phone: string, goods_total: int, points: int, voucher_ids: list<string>, actor_name: string}  $request
     * @return array{points: int, points_discount: int, vouchers: list<array{id: string, kind: string, label: string, discount: int}>, voucher_discount: int, discount: int, balance_after: int}
     *
     * @throws QammarisAppRefused when the App answered with a 4xx and changed nothing
     * @throws RuntimeException when there is no usable answer: the App may or may not have applied it
     */
    public function putMemberRedemption(string $orderId, array $request): array
    {
        $data = $this->memberCall('put', '/orders/'.rawurlencode($orderId).'/member-redemption', $request, 8192, true);
        $vouchers = $data['vouchers'] ?? null;
        foreach (['points', 'points_discount', 'voucher_discount', 'discount', 'balance_after'] as $field) {
            if (! is_int($data[$field] ?? null) || ($field !== 'balance_after' && $data[$field] < 0)) {
                throw new RuntimeException('qammaris_app_invalid_redemption');
            }
        }
        if (! is_array($vouchers) || ! array_is_list($vouchers) || count($vouchers) > 8
            || $data['points_discount'] !== $data['points'] * self::RUPIAH_PER_POINT
            || $data['discount'] !== $data['points_discount'] + $data['voucher_discount']) {
            throw new RuntimeException('qammaris_app_invalid_redemption');
        }
        $sum = 0;
        $clean = [];
        foreach ($vouchers as $voucher) {
            if (! is_array($voucher) || Validator::make($voucher, [
                'id' => ['required', 'uuid'], 'kind' => ['required', Rule::in(['stamp', 'tier'])], 'label' => ['required', 'string', 'max:60'],
                'discount' => ['required', 'integer', 'min:0'],
            ])->fails() || ! is_int($voucher['discount'])) {
                throw new RuntimeException('qammaris_app_invalid_redemption');
            }
            $sum += $voucher['discount'];
            $clean[] = Arr::only($voucher, ['id', 'kind', 'label', 'discount']);
        }
        if ($sum !== $data['voucher_discount']) {
            throw new RuntimeException('qammaris_app_invalid_redemption');
        }

        return ['points' => $data['points'], 'points_discount' => $data['points_discount'], 'vouchers' => $clean,
            'voucher_discount' => $data['voucher_discount'], 'discount' => $data['discount'], 'balance_after' => $data['balance_after']];
    }

    /**
     * MEMBER-02 step 4: everything the order holds goes back to the member (idempotent).
     *
     * @return array{released: bool, balance_after: ?int}
     *
     * @throws QammarisAppRefused when the App answered with a 4xx and changed nothing
     * @throws RuntimeException when there is no usable answer
     */
    public function deleteMemberRedemption(string $orderId, string $actorName): array
    {
        $data = $this->memberCall('delete', '/orders/'.rawurlencode($orderId).'/member-redemption', ['actor_name' => $actorName], 1024, true);
        if (! is_bool($data['released'] ?? null) || (($data['balance_after'] ?? null) !== null && ! is_int($data['balance_after']))) {
            throw new RuntimeException('qammaris_app_invalid_redemption');
        }

        return ['released' => $data['released'], 'balance_after' => $data['balance_after'] ?? null];
    }

    /** The App's own 503 codes for a feature that is off: nothing was applied. */
    private const SWITCHED_OFF = ['MEMBER_BENEFITS_DISABLED', 'WEBSITE_SYNC_DISABLED'];

    /** One rupiah value per App point (POS rule §54); an App answering another value is not trusted. */
    public const RUPIAH_PER_POINT = 250;

    /** The code a customer sends by WhatsApp: the App's alphabet has no letters or digits that look alike. */
    private const PROOF_CODE = '/^PAKAI-POIN(-[2-9BCDFGHJKMNPQRSTVWXYZ]{4}){2}$/D';

    /**
     * @param  array<string, mixed>|null  $body  null sends none
     * @return array<string, mixed> the `data` of the App's answer
     *
     * @throws QammarisAppRefused for a 4xx with an error code, when `$refusals` is on
     */
    private function memberCall(string $method, string $path, ?array $body, int $maxBytes, bool $refusals, int $connect = 3, int $timeout = 8): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('qammaris_app_not_configured');
        }
        try {
            /** @var Response $response */
            $response = Http::acceptJson()->asJson()
                ->withHeaders(['X-Api-Key' => config('qammaris_app.api_key')])
                ->connectTimeout($connect)->timeout($timeout)
                ->withOptions(['allow_redirects' => false])
                ->send(strtoupper($method), rtrim(config('qammaris_app.base_url'), '/').$path, $body === null ? [] : ['json' => $body]);
        } catch (Throwable) {
            // Do not retain HTTP exceptions: they can contain the key or the number.
            throw new RuntimeException('qammaris_app_members_unavailable');
        }
        $status = $response->status();
        $code = $status >= 400 ? $response->json('error.code') : null;
        $code = is_string($code) && preg_match('/^[A-Z][A-Z0-9_]{1,40}$/', $code) ? $code : null;
        // A 4xx: the App rejected the request before changing anything. A 503 counts only with the App's own "switched
        // off" codes; any other 5xx (also a proxy's) may come after the App applied it, so it stays unknown.
        if ($refusals && (($status >= 400 && $status < 500) || ($status === 503 && in_array($code, self::SWITCHED_OFF, true)))) {
            throw new QammarisAppRefused($code ?? 'HTTP_'.$status, $status);
        }
        if (! $response->successful() || strlen($response->body()) > $maxBytes) {
            throw new RuntimeException('qammaris_app_members_unavailable');
        }
        $data = $response->json('data');
        if (! is_array($data)) {
            throw new RuntimeException('qammaris_app_members_unavailable');
        }

        return $data;
    }
}
