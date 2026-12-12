<?php

namespace App\Actions\Orders;

use App\Models\OnlineOrder;
use App\Services\PinKecamatan;
use App\Services\QammarisAppClient;
use App\Support\OnlineOrderMoney;
use App\Support\PhoneNumber;
use App\Support\Rupiah;
use App\Support\Wilayah;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * MEMBER-01 (Owner 2026-12-09, ADR-067): one member identity for the Website and Qammaris App, known by the WhatsApp
 * number. The App owns members and tiers; the Website only asks. There is no login and no code by WhatsApp (the Owner
 * forbids automatic WhatsApp), so the tier of a typed number is trusted for the benefit, and nothing else about the
 * member is ever asked for or shown.
 *
 * An unknown number, a tier without the benefit, the switch off, or an App that cannot answer all mean "no benefit":
 * the checkout never stops because of a member lookup.
 */
class MemberBenefits
{
    public const FREE_LOCAL_SHIPPING = 'member_free_local_shipping';

    /** An order staff made for a member: free with every courier, also outside Kota Palu. */
    public const FREE_SHIPPING = 'member_free_shipping';

    /** History kind: the customer typed or changed the order's number on the order link. */
    public const NUMBER_BY_CUSTOMER = 'customer_number_set';

    public function __construct(private readonly QammarisAppClient $app, private readonly PinKecamatan $pins) {}

    public static function enabled(): bool
    {
        return (bool) config('orders.member_benefits.enabled') && app(QammarisAppClient::class)->configured();
    }

    /**
     * The App's answer for a number, reused for a few minutes. The cache key is a keyed hash, so the number itself is
     * not a key in the cache store.
     *
     * @return array{member: bool, tier: ?string, free_local_shipping: array{eligible: bool, min_spend: ?int}}|null
     */
    public function lookup(?string $phone): ?array
    {
        $phone = PhoneNumber::normalize($phone);
        if ($phone === null || ! self::enabled()) {
            return null;
        }
        $key = 'member-benefits:'.self::phoneHash($phone);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached['answer'];
        }
        try {
            $answer = $this->app->memberBenefits($phone);
        } catch (RuntimeException $failure) {
            // Status only: never the number or the App's body.
            Log::warning('Member benefit lookup failed.', ['reason' => $failure->getMessage()]);
            Cache::put($key, ['answer' => null], now()->addSeconds((int) config('orders.member_benefits.retry_seconds', 60)));

            return null;
        }
        Cache::put($key, ['answer' => $answer], now()->addMinutes((int) config('orders.member_benefits.cache_minutes', 10)));

        return $answer;
    }

    /**
     * WEB-05 (Owner 2026-12-12): one checkout asks the member benefit for at most a few different numbers (config
     * `checkout_numbers`, 3), so typing number after number cannot find members or read their tier. Later numbers are
     * priced like any other number, without saying why; a number already asked stays allowed, and 0812…, 62812… and
     * +62 812… are one number. The count belongs to the checkout key (a new one after an order is placed) and is
     * kept under a lock, so parallel price requests cannot pass it. No checkout key: no member lookup at all.
     */
    public function checkoutMayAsk(?string $phone, mixed $checkout): bool
    {
        $phone = PhoneNumber::normalize($phone);
        if ($phone === null || ! is_string($checkout) || $checkout === '') {
            return false;
        }
        $hash = self::phoneHash($phone);
        $key = 'member-benefit-numbers:'.hash('sha256', $checkout);
        $limit = max(0, (int) config('orders.member_benefits.checkout_numbers', 3));
        try {
            return Cache::lock($key.':lock', 5)->block(3, function () use ($key, $hash, $limit): bool {
                $asked = array_values(array_filter((array) Cache::get($key, []), 'is_string'));
                $allowed = in_array($hash, $asked, true) || count($asked) < $limit;
                if ($allowed && ! in_array($hash, $asked, true)) {
                    $asked[] = $hash;
                }
                Cache::put($key, $asked, now()->addMinutes(max(1, (int) config('session.lifetime', 120))));

                return $allowed;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /**
     * Free ongkir for an instant courier: the number's tier has the benefit, the goods (after discounts, without
     * paperbag and ongkir) reach the tier's minimum, the kelurahan the customer chose lies in a covered area, and
     * the pin the courier is priced to is in that city too (the kelurahan alone is only what the customer said).
     * The number (as a keyed hash) and kelurahan are kept with the priced option, so the order can only use it for
     * the same two; the pin of an instant option is the order's pin already.
     *
     * @return array{kind: string, tier: string, label: string, min_spend: int, phone_hash: string, kode: string}|null
     */
    public function freeLocalShipping(?string $phone, int $goods, ?string $kode, float $latitude, float $longitude): ?array
    {
        $place = Wilayah::find($kode);
        if ($place === null || ! self::coversArea($place)) {
            return null;
        }
        $answer = $this->lookup($phone);
        $shipping = $answer['free_local_shipping'] ?? null;
        if (! $shipping || ! $shipping['eligible'] || $goods < $shipping['min_spend'] || ! $this->pinInCity($latitude, $longitude)) {
            return null;
        }

        return [
            'kind' => self::FREE_LOCAL_SHIPPING, 'tier' => $answer['tier'], 'label' => self::label($answer['tier']),
            'min_spend' => $shipping['min_spend'], 'phone_hash' => self::phoneHash((string) PhoneNumber::normalize($phone)), 'kode' => $place['kode'],
        ];
    }

    /**
     * MEMBER-01 step 4 (Owner 2026-12-09): an order staff make from chat is free with every courier priced for it,
     * instant or J&T and also outside Kota Palu, when the number staff entered on the order is a member whose tier
     * has free ongkir and the goods reach the tier's minimum. The goods are the lines being priced, less the order's
     * approved discounts, without paperbag and ongkir. An order from the website checkout keeps the checkout's own
     * rule (`freeLocalShipping`), and an order without a number yet has no member.
     *
     * QC review 2026-12-09: only the number staff entered counts. Once the customer typed or changed the number on
     * the order link, nothing is free automatically for that order any more (staff can still make it free by hand);
     * otherwise the link's holder could take any member's number. An order with a payment keeps its total.
     *
     * @param  list<array{price: string, quantity: int}>  $items  the lines being priced (ShippingQuotes::orderItems)
     * @return array{kind: string, tier: string, label: string, min_spend: int, phone_hash: string}|null
     */
    public function forStaffOrder(OnlineOrder $order, array $items): ?array
    {
        if ($order->created_by === null || ! self::enabled() || PhoneNumber::normalize($order->customer_phone) === null
            || $order->events()->where('kind', self::NUMBER_BY_CUSTOMER)->exists() || OnlineOrderMoney::totals($order)['received'] > 0) {
            return null;
        }
        $shipping = ($answer = $this->lookup($order->customer_phone))['free_local_shipping'] ?? null;
        if (! $shipping || ! $shipping['eligible']) {
            return null;
        }
        $cents = min(0, $order->approvedAdjustmentCents());
        foreach ($items as $item) {
            $cents += Rupiah::minorUnits($item['price']) * (int) $item['quantity'];
        }
        if (intdiv($cents, 100) < $shipping['min_spend']) {
            return null;
        }

        return [
            'kind' => self::FREE_SHIPPING, 'tier' => $answer['tier'], 'label' => self::label($answer['tier']),
            'min_spend' => $shipping['min_spend'], 'phone_hash' => self::phoneHash((string) PhoneNumber::normalize($order->customer_phone)),
        ];
    }

    /**
     * MEMBER-01 step 4: an ongkir staff typed for such an order is not charged either. The order becomes "Gratis
     * ongkir (ditanggung toko)", the store's own free delivery, since a typed fee has no priced option to carry the
     * benefit; the tier is written in the order's history. Ongkir the customer pays the driver directly stays as
     * staff set it.
     *
     * @param  list<array{price: string, quantity: int}>  $items
     * @return string|null "Benefit Gold" when the fee was waived
     */
    public function waiveTypedFee(OnlineOrder $order, array $items): ?string
    {
        if ($order->shipping_payer !== 'added_to_transfer' || $order->shipping_fee === null || Rupiah::minorUnits((string) $order->shipping_fee) === 0
            || ($benefit = $this->forStaffOrder($order, $items)) === null) {
            return null;
        }
        $order->shipping_payer = 'store_free';

        return $benefit['label'];
    }

    /**
     * "Member Gold" for the staff pages (Pelanggan, the order): the tier only. Null for a number that is not a member,
     * a member without a tier yet, the switch off, or an App that does not answer.
     */
    public function tierLabel(?string $phone): ?string
    {
        $name = config('orders.member_benefits.tiers')[$this->lookup($phone)['tier'] ?? ''] ?? null;

        return $name !== null ? 'Member '.$name : null;
    }

    /** "Benefit Gold": how the benefit is named wherever the ongkir is shown. */
    public static function label(?string $tier): string
    {
        return 'Benefit '.(config('orders.member_benefits.tiers')[$tier] ?? 'member');
    }

    /** Whether an order's number is the one a free option was priced for. */
    public static function sameNumber(array $benefit, ?string $phone): bool
    {
        $phone = PhoneNumber::normalize($phone);

        return $phone !== null && is_string($benefit['phone_hash'] ?? null) && hash_equals($benefit['phone_hash'], self::phoneHash($phone));
    }

    /** A keyed hash of a normalized number: the number itself is never a cache key or kept with a priced option. */
    private static function phoneHash(string $phone): string
    {
        return hash_hmac('sha256', $phone, (string) config('app.key'));
    }

    /**
     * The pin is in Kota Palu: OpenStreetMap names its kecamatan (the lookup behind the checkout's pin warning,
     * cached per pin) and it is one of Palu's. Without an answer, the pin lies within 5 km of one of their centres
     * (the ORD-19 rule). A pin OpenStreetMap places in Sigi or Donggala pays the usual ongkir, even when a Palu
     * kelurahan was chosen; staff can still waive it by hand.
     */
    private function pinInCity(float $latitude, float $longitude): bool
    {
        $centres = (array) config('orders.shipping_quotes.kecamatan', []);
        $kecamatan = $this->pins->find($latitude, $longitude);
        if ($kecamatan !== null) {
            return in_array(mb_strtolower($kecamatan), array_map('mb_strtolower', array_keys($centres)), true);
        }
        foreach ($centres as [$centreLatitude, $centreLongitude]) {
            if (ShippingQuotes::distanceKm(['latitude' => $centreLatitude, 'longitude' => $centreLongitude], $latitude, $longitude) <= 5) {
                return true;
            }
        }

        return false;
    }

    /** @param  array{kota?: ?string, provinsi?: ?string}  $place  a row from Wilayah::find */
    private static function coversArea(array $place): bool
    {
        foreach ((array) config('orders.member_benefits.free_shipping_areas', []) as $area) {
            if (($place['kota'] ?? null) === ($area['kota'] ?? false) && ($place['provinsi'] ?? null) === ($area['provinsi'] ?? false)) {
                return true;
            }
        }

        return false;
    }
}
