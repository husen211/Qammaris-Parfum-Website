<?php

namespace App\Actions\Orders;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderItem;
use App\Services\PinKecamatan;
use App\Services\QammarisAppClient;
use App\Support\OnlineOrderMoney;
use App\Support\OnlineOrderV2State;
use App\Support\PhoneNumber;
use App\Support\Rupiah;
use App\Support\Wilayah;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * MEMBER-01 (Owner 2026-12-09, ADR-067): one member identity for the Website and Qammaris App, known by the WhatsApp
 * number. The App owns members and tiers; the Website only asks. There is no login, so the tier of a typed number is trusted
 * for these benefits, and nothing else about that member is asked for or shown. Points and vouchers need a number that is
 * known to be the member's own: `numberProven`, and at the checkout the code of CheckoutMember.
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
     * The number whose member tier, points and vouchers count for an order: the buyer's (MEMBER-03), never a recipient who
     * did not order. Every benefit an order gets asks here, so whose it is stays decided in one place.
     */
    public static function memberPhone(OnlineOrder $order): ?string
    {
        return PhoneNumber::normalize($order->buyerPhone());
    }

    /**
     * MEMBER-03: whether that number is known to be the buyer's. Either it was proven (`numberMatched`), or staff typed it
     * on an order they made. A number the customer typed on the checkout or the order link proves nothing: anyone can type
     * a member's number.
     */
    public static function numberProven(OnlineOrder $order): bool
    {
        return self::memberPhone($order) !== null && (self::numberMatched($order)
            || ($order->created_by !== null && ! $order->events()->where('kind', self::NUMBER_BY_CUSTOMER)->exists()));
    }

    /** Sent from that WhatsApp with a code, or matched with the chat by staff ("Ya", the Pemesan card). */
    private static function numberMatched(OnlineOrder $order): bool
    {
        $phone = self::memberPhone($order);

        return $phone !== null && $order->member_phone_proof !== null && hash_equals($order->member_phone_proof, self::phoneHash($phone));
    }

    /**
     * MEMBER-03: fills what a form says about the recipient, and decides whose the number before it was. One rule for the
     * order link, a change request, Data penerima and Buat pesanan. Someone else receives the parcel: that number stays the
     * buyer's, proven or not as it was. The same person: the new number replaces it, or a stranger would keep getting this
     * order's chats and points. A matched number, and one with points on the order, stays the buyer's either way.
     *
     * @param  array<string, mixed>  $changes  the fields to fill; what is missing stays as it is
     */
    public static function changeRecipient(OnlineOrder $order, array $changes): void
    {
        $holdsPoints = self::holdsBuyersPoints($order);
        $mayBeCorrected = ! $holdsPoints && ! self::numberMatched($order);
        $another = $holdsPoints || self::someoneElse($order->customer_name, self::memberPhone($order),
            $changes['customer_name'] ?? $order->customer_name, $changes['customer_phone'] ?? $order->customer_phone);
        $order->fill($changes);
        // The buyer is somebody else and known by name, like the customer staff chose in Buat pesanan. When the recipient
        // becomes them, only the name tells: under their own name, another number is their new one. Not a number that was
        // there under somebody else's name: that one is still the other person's.
        [$number, $before] = array_map(PhoneNumber::normalize(...), [$order->customer_phone, $order->getOriginal('customer_phone')]);
        $newNumber = $number !== null && ($number !== $before
            || ($order->isDirty('customer_name') && blank($order->getOriginal('customer_name'))));
        if ($mayBeCorrected && $newNumber && self::sameName($order->buyer_name, $order->customer_name)) {
            $order->fill(['buyer_name' => null, 'buyer_phone' => null]);
        }
        $order->keepBuyerApart($another);
    }

    /**
     * MEMBER-03: points or vouchers of the order's own member number are on it (or asked for), so that member stays the
     * buyer whoever receives the parcel. Asked before the recipient changes.
     */
    private static function holdsBuyersPoints(OnlineOrder $order): bool
    {
        $row = $order->memberRedemption();

        return $row === null ? $order->member_redemption_pending !== null : self::sameNumber($row->details ?? [], $order->buyerPhone());
    }

    /**
     * Two people, or one whose data was corrected: the same name or a number at most two digits away is one person. A name
     * that is not known says nothing; then only the number counts.
     */
    private static function someoneElse(?string $name, ?string $phone, ?string $otherName, ?string $otherPhone): bool
    {
        return ! self::sameName($name, $otherName)
            && levenshtein((string) PhoneNumber::normalize($phone), (string) PhoneNumber::normalize($otherPhone)) > 2;
    }

    /** Also written longer: "Budi" and "Budi Santoso", not "Ibu Budi". */
    private static function sameName(?string $name, ?string $otherName): bool
    {
        [$name, $otherName] = array_map(fn (?string $value): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '')).' ', [$name, $otherName]);

        return $name !== ' ' && $otherName !== ' ' && (str_starts_with($name, $otherName) || str_starts_with($otherName, $name));
    }

    /** The member number an order will have once these changes are saved. */
    public static function memberPhoneAfter(OnlineOrder $order, array $changes): ?string
    {
        $after = clone $order;
        self::changeRecipient($after, array_intersect_key($changes, array_flip(['customer_name', 'customer_phone', 'buyer_name', 'buyer_phone'])));

        return self::memberPhone($after);
    }

    /**
     * The App's answer for a number, reused for a few minutes. The cache key is a keyed hash, so the number itself is
     * not a key in the cache store.
     *
     * @return array{member: bool, tier: ?string, free_local_shipping: array{eligible: bool, min_spend: ?int}, free_paperbag?: array{eligible: bool, min_spend: ?int}}|null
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
     * MEMBER-03: a number proven for this checkout is the customer's own, not a guess: always allowed and not counted.
     */
    public function checkoutMayAsk(?string $phone, mixed $checkout): bool
    {
        $phone = PhoneNumber::normalize($phone);
        if ($phone === null || ! is_string($checkout) || $checkout === '') {
            return false;
        }
        if ($phone === CheckoutMember::proven($checkout)) {
            return true;
        }
        $hash = self::phoneHash($phone);
        $key = self::askedKey($checkout);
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

    /** Whether a number is one of those already asked; only reads, so it is safe while an order is locked. */
    private function wasAsked(?string $phone, string $checkout): bool
    {
        return $phone !== null && in_array(self::phoneHash($phone), (array) Cache::get(self::askedKey($checkout), []), true);
    }

    private static function askedKey(string $checkout): string
    {
        return 'member-benefit-numbers:'.hash('sha256', $checkout);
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
     * QC review 2026-12-09: only a proven number counts (`numberProven`). Once the customer typed or changed the number on
     * the order link, nothing is free automatically for that order any more until staff match it with the chat (they can
     * still make it free by hand); otherwise the link's holder could take any member's number. An order with a payment
     * keeps its total.
     *
     * @param  list<array{price: string, quantity: int}>  $items  the lines being priced (ShippingQuotes::orderItems)
     * @return array{kind: string, tier: string, label: string, min_spend: int, phone_hash: string}|null
     */
    public function forStaffOrder(OnlineOrder $order, array $items): ?array
    {
        if (! self::mayFreeStaffOrder($order)) {
            return null;
        }
        $phone = (string) self::memberPhone($order);
        $shipping = ($answer = $this->lookup($phone))['free_local_shipping'] ?? null;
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
            'min_spend' => $shipping['min_spend'], 'phone_hash' => self::phoneHash($phone),
        ];
    }

    /** Whether the ongkir of an order depends on its buyer's tier (`forStaffOrder`); the App is not asked. */
    public static function mayFreeStaffOrder(OnlineOrder $order): bool
    {
        return $order->created_by !== null && self::enabled() && self::numberProven($order) && OnlineOrderMoney::totals($order)['received'] <= 0;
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
     * PAPERBAG-01 (Owner 2026-12-24): the tier that makes the paperbag free for this number, or null. As at the kasir:
     * which tiers have it (Gold and up) and the minimum both come from the App's tier settings, and the goods are
     * counted after every discount, without ongkir and the paperbag itself.
     */
    public function freePaperbagTier(?string $phone, int $goods): ?string
    {
        $answer = $this->lookup($phone);
        $paperbag = $answer['free_paperbag'] ?? null;

        return $paperbag && $paperbag['eligible'] && $goods >= $paperbag['min_spend'] ? $answer['tier'] : null;
    }

    /**
     * PAPERBAG-01 at the website checkout, within its few numbers (`checkoutMayAsk`). Once shown as free it stays free
     * for this checkout, number and goods as long as a priced courier does, so the order never costs more than the page
     * said.
     */
    public function checkoutPaperbagTier(?string $phone, int $goods, mixed $checkout): ?string
    {
        if (! self::enabled() || ! $this->checkoutMayAsk($phone, $checkout)) {
            return null;
        }
        $key = 'checkout-paperbag:'.hash('sha256', $checkout.'|'.self::phoneHash((string) PhoneNumber::normalize($phone)).'|'.$goods);
        if (is_string($shown = Cache::get($key))) {
            return $shown;
        }
        $tier = $this->freePaperbagTier($phone, $goods);
        if ($tier !== null) {
            Cache::put($key, $tier, now()->addMinutes((int) config('orders.shipping_quotes.quote_minutes', 30)));
        }

        return $tier;
    }

    /**
     * What can still make an order's paperbag free: its number and its goods after discounts. Null when nothing can: no
     * paperbag, one that is free already, a closed order, goods that are out, or money that came in.
     *
     * @return array{phone: ?string, goods: int}|null
     */
    public static function paperbagBasis(OnlineOrder $order): ?array
    {
        if ($order->packaging !== 'paperbag' || $order->packaging_benefit !== null || ! self::enabled()
            || ! in_array($order->lifecycle, ['draft', 'awaiting_customer', 'active'], true)
            || $order->chargesLocked() || OnlineOrderMoney::totals($order)['received'] > 0) {
            return null;
        }

        return ['phone' => self::memberPhone($order), 'goods' => self::goodsAfterDiscounts($order)];
    }

    /**
     * PAPERBAG-01: an order's paperbag becomes free when the choice, the number or the goods just changed and the
     * member's tier now has it. Nothing else moves a price the customer was told. Like a free ongkir, a free paperbag
     * is not charged again after later changes; only another paperbag choice starts over.
     *
     * @param  array{phone: ?string, goods: int}|null  $before  `paperbagBasis()` before the change
     * @param  bool  $byCustomer  typed on the order link: only a number `primePaperbag` was allowed to ask
     */
    public function pricePaperbag(OnlineOrder $order, ?array $before = null, bool $byCustomer = false): void
    {
        if (! $order->isV2() || $order->packaging !== 'paperbag' || $order->packaging_benefit !== null || ! self::enabled()) {
            return;
        }
        if (! $order->isDirty('packaging')) {
            $after = self::paperbagBasis($order);
            if ($before === null || $after === null || $after === $before) {
                return;
            }
        }
        $phone = self::memberPhone($order);
        if ($byCustomer && ! $this->wasAsked($phone, self::linkKey($order))) {
            return;
        }
        if (($tier = $this->freePaperbagTier($phone, self::goodsAfterDiscounts($order))) !== null) {
            $order->packaging_benefit = $tier;
            $order->packaging_fee = OnlineOrderV2State::paperbagFee($tier);
        }
    }

    /**
     * For the total "Ubah pesanan" shows before it is saved: today's goods and from which goods this order's paperbag
     * becomes free. Null when other goods cannot make it free.
     *
     * @return array{goods: int, free_from: int}|null
     */
    public function paperbagPreview(OnlineOrder $order): ?array
    {
        $basis = self::paperbagBasis($order);
        $paperbag = $basis ? ($this->lookup($basis['phone'])['free_paperbag'] ?? null) : null;

        return $paperbag && $paperbag['eligible'] ? ['goods' => $basis['goods'], 'free_from' => $paperbag['min_spend']] : null;
    }

    /**
     * Asks the App before an order is locked, so `pricePaperbag` finds the answer in the cache. On the order link one
     * order asks a few different numbers, like a checkout.
     *
     * @param  array<string, mixed>  $changes  the packaging and numbers about to be saved, when they are part of the change
     * @param  bool  $byCustomer  sent on the order link
     */
    public function primePaperbag(OnlineOrder $order, array $changes = [], bool $byCustomer = false): void
    {
        $phone = self::memberPhoneAfter($order, $changes);
        if (self::enabled() && ($changes['packaging'] ?? $order->packaging) === 'paperbag'
            && (! $byCustomer || $this->checkoutMayAsk($phone, self::linkKey($order)))) {
            $this->lookup($phone);
        }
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
    public static function phoneHash(string $phone): string
    {
        return hash_hmac('sha256', $phone, (string) config('app.key'));
    }

    /** The order link counts its own few numbers, apart from the checkout that made the order. */
    private static function linkKey(OnlineOrder $order): string
    {
        return 'order:'.$order->public_id;
    }

    /** The order's lines as stored now, less its approved discounts, without paperbag and ongkir, in whole rupiah. */
    private static function goodsAfterDiscounts(OnlineOrder $order): int
    {
        $lines = Rupiah::sum($order->items()->get()->map(fn (OnlineOrderItem $item) => $item->lineTotal())->all());

        return intdiv(max(0, Rupiah::minorUnits($lines) + min(0, $order->approvedAdjustmentCents())), 100);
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
