<?php

namespace App\Actions\Orders;

use App\Exceptions\CheckoutMemberRefused;
use App\Http\Requests\Cart\CheckoutRequest;
use App\Models\OnlineOrder;
use App\Models\StoreInfo;
use App\Services\QammarisAppClient;
use App\Support\InquiryWhatsApp;
use App\Support\MemberSavings;
use App\Support\PhoneNumber;
use Closure;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * MEMBER-03 (Owner 2026-12-24, App ADR 0058): a customer uses their own points and vouchers at the website checkout, without
 * a login. They send a code from their WhatsApp to the store's number. Qammaris App makes the code, reads the chat that comes
 * in and tells which number sent it; only then the page shows that member's name, points and vouchers. A typed number never
 * does.
 *
 * What is known belongs to one checkout (`checkout_key`, a new one after every order) and stays in the cache: the codes with
 * the number that sent one, that number's wallet for a moment, and what is typed in the form. It is gone once the order is made,
 * or after two hours, and only readable with that key. The page asks without its session (CheckoutMemberController), so it
 * carries a token: the key, signed.
 */
class CheckoutMember
{
    private const SECONDS = 7200;

    /** The card shows one answer of the App about a wallet this long, however often it asks. */
    private const WALLET_SECONDS = 15;

    /** A running code is given again while it is good for more seconds than this. */
    private const CODE_LEFT = 300;

    /** A form may come in this long after a newer one; what looks even older is another clock. */
    private const LATE_MS = 60000;

    private const OFFERED = 'checkout-member-offered';

    private const CHANGED = 'Poin atau voucher berubah. Periksa lagi.';

    public function __construct(private readonly QammarisAppClient $app, private readonly InquiryWhatsApp $whatsapp) {}

    /** The two-step checkout with the member switch on and a store number to send the code to. The Owner's own switch is in the App. */
    public static function enabled(): bool
    {
        return CheckoutRequest::savesOrder() && ShippingQuotes::enabled() && MemberRedemptions::enabled()
            && app(InquiryWhatsApp::class)->hasValidNumber(self::storeNumber());
    }

    /**
     * What the checkout page needs to ask on its own. The App is not asked here, so the page never waits for it.
     *
     * @param  array<string, mixed>  $typed  the old input the page is filled with
     * @return array{token: string, start: string, status: string, keep: string, offered: bool, started: bool, kept: bool,
     *                                                                                             picked: array{points: bool, vouchers: list<string>}}|null
     */
    public static function forPage(string $key, array $typed): ?array
    {
        if (! self::enabled()) {
            return null;
        }
        $points = $typed['points'] ?? null;

        return [
            'token' => self::token($key),
            'start' => route('cart.checkout.member'), 'status' => route('cart.checkout.member.status'), 'keep' => route('cart.checkout.member.keep'),
            // As the App last said: while the Owner's switch is off the page shows nothing of this, whatever happens to its questions.
            'offered' => Cache::get(self::OFFERED)['offered'] ?? false,
            'started' => self::stored($key, 'proof') !== null, 'kept' => self::draft($key) !== null,
            // Points are used unless the customer said no (0 was posted).
            'picked' => ['points' => ! is_numeric($points) || $points > 0, 'vouchers' => self::voucherIds($typed['vouchers'] ?? null)],
        ];
    }

    /** @return array<string, string|int|list<string>>|null the form as it was last, for a page that is loaded again */
    public static function draft(string $key): ?array
    {
        return self::stored($key, 'draft')['typed'] ?? null;
    }

    /** The WhatsApp number proven for this checkout, as digits with the country code. */
    public static function proven(string $key): ?string
    {
        return self::stored($key, 'proof')['phone'] ?? null;
    }

    public static function forget(string $key): void
    {
        foreach (['proof', 'wallet', 'draft'] as $part) {
            Cache::forget(self::name($key, $part));
        }
    }

    /**
     * Keeps the form as it is now. A phone may drop the page while WhatsApp is open, and the page sends what changes after that too,
     * so an older address or choice never comes back.
     *
     * @param  mixed  $at  the page's clock (ms) when it read the form: on a weak connection an older form can come in last
     * @return bool false when nothing is kept for this checkout (any more)
     */
    public static function keep(mixed $token, mixed $typed, mixed $at): bool
    {
        $key = self::openCheckout($token);
        if ($key === null || ! is_array($typed)) {
            return false;
        }
        $draft = ['at' => is_int($at) ? $at : 0, 'typed' => self::typed($typed)];
        // One at a time: two that come in together would both compare with the one before. The page sends a refused one again.
        self::locked($key, 'draft', function () use ($key, $draft): void {
            $behind = (self::stored($key, 'draft')['at'] ?? 0) - $draft['at'];
            if ($behind <= 0 || $behind > self::LATE_MS) {
                self::store($key, 'draft', $draft);
            }
        });

        return true;
    }

    /**
     * The code to send: the running one, or a new one when it ends within five minutes.
     *
     * @param  mixed  $givenUp  the proven number the customer no longer wants ("Ganti nomor"). The page may send it twice or late, so
     *                          only that number is forgotten, never one proven since
     * @return array<string, mixed> the `state` for the card on the page, with what it shows
     */
    public function start(mixed $token, mixed $givenUp = null): array
    {
        $key = self::openCheckout($token);
        if ($key === null) {
            return ['state' => 'off'];
        }
        try {
            // One at a time: two starts of one checkout end with the same code.
            $record = self::locked($key, 'proof', fn (): ?array => $this->withCode($key, $givenUp));

            return $record === null ? ['state' => 'off'] : $this->answer($key, $record);
        } catch (RuntimeException|LockTimeoutException $failure) {
            return self::unavailable($failure);
        }
    }

    /** @return array<string, mixed> like `start`, but a code is never made here */
    public function status(mixed $token): array
    {
        $key = self::openCheckout($token);
        if ($key === null) {
            return ['state' => 'off'];
        }
        try {
            return $this->answer($key, self::stored($key, 'proof'));
        } catch (RuntimeException|LockTimeoutException $failure) {
            return self::unavailable($failure);
        }
    }

    /**
     * Whose order it is and what it uses of the wallet, read again at the moment it is made. The page names the proven number as
     * the buyer; an order for another buyer goes without it ("Ganti nomor" whose request was lost, or done in another tab).
     *
     * @param  array<string, mixed>  $details  CheckoutRequest::orderDetails()
     * @param  int  $goods  whole rupiah, without ongkir and paperbag
     * @param  array{points: int, vouchers: list<string>}  $picked
     * @return array<string, mixed> `$details` with the final `buyer_phone` and `member`: null when that buyer is not proven, else
     *                              array{phone: string, name: ?string, points: int, voucher_ids: list<string>, discount: int}
     *
     * @throws CheckoutMemberRefused when what was picked cannot be used; an order at another price than shown is never made
     */
    public function forOrder(string $key, array $details, int $goods, array $picked): array
    {
        $uses = $picked['points'] > 0 || $picked['vouchers'] !== [];
        if ($uses && (! self::enabled() || $this->offered() === false)) {
            throw new CheckoutMemberRefused('Poin tidak bisa dipakai sekarang. Periksa total, lalu pesan lagi.');
        }
        $phone = self::proven($key);
        if ($phone === null || $phone !== PhoneNumber::normalize($details['buyer_phone'] ?? $details['customer_phone'])) {
            return $uses ? throw new CheckoutMemberRefused($phone === null ? 'Kirim kode WhatsApp lagi untuk pakai poin.' : self::CHANGED) : ['member' => null] + $details;
        }
        $details['buyer_phone'] = PhoneNumber::normalize($details['customer_phone']) === $phone ? null : $phone;
        $details['member'] = ['phone' => $phone, 'name' => null, 'points' => $picked['points'], 'voucher_ids' => $picked['vouchers'], 'discount' => 0];
        // Without points only the name is left to ask, and only somebody else's: the recipient's own was typed.
        if (! $uses && $details['buyer_phone'] === null) {
            return $details;
        }
        try {
            $wallet = $this->wallet($key, $phone, fresh: true);
        } catch (RuntimeException $failure) {
            self::log($failure);

            return $uses ? throw new CheckoutMemberRefused('Poin belum bisa dicek. Coba lagi.') : $details;
        }
        // As long as a name on an order can be.
        $details['member']['name'] = mb_substr(trim((string) $wallet['name']), 0, 100) ?: null;
        $details['member']['discount'] = self::discount($wallet, $goods, $picked)
            ?? throw new CheckoutMemberRefused(self::CHANGED);

        return $details;
    }

    /**
     * What the picked points and vouchers take off the goods, or null when this wallet does not have or allow them.
     *
     * @param  array{points: int, vouchers: list<string>}  $picked
     */
    private static function discount(array $wallet, int $goods, array $picked): ?int
    {
        $vouchers = array_values(array_filter($wallet['vouchers'], fn (array $voucher): bool => in_array($voucher['id'], $picked['vouchers'], true)));
        $kinds = array_count_values(array_column($vouchers, 'kind'));
        foreach (MemberSavings::MAX_VOUCHERS as $kind => $most) {
            if (($kinds[$kind] ?? 0) > $most) {
                return null;
            }
        }
        if (count($vouchers) !== count($picked['vouchers']) || ! MemberSavings::reaches($goods, $vouchers)) {
            return null;
        }
        $discount = MemberSavings::voucherDiscount($goods, $vouchers);

        return $picked['points'] > MemberSavings::maxPoints($goods, $wallet['points']['balance'] ?? 0, $discount)
            ? null : $discount + $picked['points'] * QammarisAppClient::RUPIAH_PER_POINT;
    }

    /** Under the checkout's lock: its record with a code that can be sent, or null when the App makes none now. */
    private function withCode(string $key, mixed $givenUp): ?array
    {
        $record = self::stored($key, 'proof');
        $now = now()->getTimestamp();
        if ($givenUp !== null && ($record['phone'] ?? null) === $givenUp) {
            // Also when the App does not answer below: the customer no longer wants that number.
            Cache::forget(self::name($key, 'proof'));
            $record = null;
        }
        if ($record !== null && ($record['phone'] !== null || ($record['state'] !== 'expired' && Arr::last($record['proofs'])['until'] - $now > self::CODE_LEFT))) {
            return $record;
        }
        $proof = $this->app->createPhoneProof();
        if ($proof === null) {
            return null;
        }
        // The code that is about to end may be in the message the customer is just sending, so it still counts.
        $running = array_values(array_filter($record['proofs'] ?? [], fn (array $old): bool => $old['until'] > $now));

        return self::store($key, 'proof', [
            'proofs' => [...array_slice($running, -1), $proof],
            'state' => 'waiting', 'phone' => null, 'seen' => now()->getTimestampMs(),
        ]);
    }

    /** @return array<string, mixed> */
    private function answer(string $key, ?array $record): array
    {
        // The Owner's switch counts for everybody, also for a number that is proven already.
        $offered = $this->offered();
        if ($offered === false) {
            return ['state' => 'off'];
        }
        $record = $record === null ? null : $this->asked($key, $record);
        if ($record === null) {
            return ['state' => $offered ? 'ready' : 'unavailable'];
        }
        if ($record['phone'] !== null) {
            return $this->member($key, $record['phone']);
        }
        if ($record['state'] === 'expired') {
            return ['state' => 'expired'];
        }
        $proof = Arr::last($record['proofs']);

        return ['state' => $record['state'], 'code' => $proof['code'], 'url' => $this->whatsapp->memberCodeUrl(self::storeNumber(), $proof['code']),
            'expires_in' => max(0, $proof['until'] - now()->getTimestamp())];
    }

    /**
     * Asks the App whether a code came in, and keeps the answer. Tabs and quick repeats share one; what was said about codes
     * that were replaced meanwhile ("Ganti nomor") does not count any more.
     *
     * @return array<string, mixed>|null null when they were dropped meanwhile and there is no new one
     */
    private function asked(string $key, array $record): ?array
    {
        $age = now()->getTimestampMs() - $record['seen'];
        if ($record['phone'] !== null || $record['state'] === 'expired' || $age < 1500) {
            return $record;
        }
        $asking = Cache::lock(self::name($key, 'asking'), 15);
        if (! $asking->get()) {
            return $record;
        }
        try {
            $sent = $this->sent($record['proofs']);
        } catch (RuntimeException $failure) {
            // One missed answer is no news yet.
            return $age < 15000 ? $record : throw $failure;
        } finally {
            $asking->release();
        }

        return self::locked($key, 'proof', function () use ($key, $record, $sent): ?array {
            $now = self::stored($key, 'proof');

            return $now !== null && $now['proofs'] === $record['proofs'] && $now['phone'] === null
                ? self::store($key, 'proof', $sent + ['seen' => now()->getTimestampMs()] + $now) : $now;
        });
    }

    /**
     * @param  list<array{id: string, code: string, until: int}>  $proofs
     * @return array{state: string, phone: ?string}
     */
    private function sent(array $proofs): array
    {
        $now = now()->getTimestamp();
        $state = 'expired';
        foreach (array_reverse($proofs) as $index => $proof) {
            if ($index > 0 && $proof['until'] < $now - 60) {
                continue;
            }
            // A code the App does not have any more is as good as one that ran out.
            $answer = $this->app->phoneProof($proof['id']) ?? ['status' => 'expired', 'phone' => null];
            if ($answer['phone'] !== null) {
                return ['state' => 'verified', 'phone' => $answer['phone']];
            }
            // After its time a hidden sender cannot be made good with the same code either.
            $status = $answer['status'] === 'hidden' && $proof['until'] <= $now ? 'expired' : $answer['status'];
            if ($index === 0 || ($state === 'waiting' && $status === 'hidden')) {
                $state = $status;
            }
        }

        return ['state' => $state, 'phone' => null];
    }

    /** @return array<string, mixed> the wallet of a proven number, as the card shows it */
    private function member(string $key, string $phone): array
    {
        $wallet = $this->wallet($key, $phone);
        if (! $wallet['member']) {
            return ['state' => 'not_member', 'phone' => $phone];
        }

        return [
            'state' => 'member', 'phone' => $phone, 'name' => $wallet['name'],
            'tier' => config('orders.member_benefits.tiers')[$wallet['tier']] ?? null,
            'points' => ['balance' => max(0, $wallet['points']['balance']), 'rupiah' => QammarisAppClient::RUPIAH_PER_POINT],
            'vouchers' => self::vouchers($wallet['vouchers']),
        ];
    }

    /** @return array<string, mixed> QammarisAppClient::memberWallet(); `$fresh` asks again, and is what the card shows next */
    private function wallet(string $key, string $phone, bool $fresh = false): array
    {
        $known = self::stored($key, 'wallet');
        if ($fresh || ($known['phone'] ?? null) !== $phone) {
            $known = self::store($key, 'wallet', ['phone' => $phone, 'wallet' => $this->app->memberWallet($phone)], self::WALLET_SECONDS);
        }

        return $known['wallet'];
    }

    /** Ends first, comes first. Stamp vouchers that are the same are one choice with a count: only one of them can be used. */
    private static function vouchers(array $vouchers): array
    {
        $shown = [];
        foreach (Arr::sort($vouchers, 'expires_on') as $voucher) {
            $same = $voucher['kind'] === 'stamp' ? implode('|', [$voucher['label'], $voucher['value'], $voucher['min_spend']]) : $voucher['id'];
            $shown[$same] ??= Arr::only($voucher, ['id', 'kind', 'label', 'value', 'min_spend'])
                + ['until' => Carbon::parse($voucher['expires_on'])->locale('id')->translatedFormat('j M Y'), 'count' => 0];
            $shown[$same]['count']++;
        }

        return array_values($shown);
    }

    /**
     * Whether the Owner's switch at the App is on, asked once a minute for everybody; null while the App does not answer. It
     * counts as off until the App has said yes once, so the card never shows before the Owner turned it on.
     */
    private function offered(): ?bool
    {
        $last = Cache::get(self::OFFERED, ['offered' => false, 'until' => 0]);
        if ($last['until'] <= now()->getTimestamp()) {
            try {
                $last = ['offered' => $this->app->phoneProofsAvailable(), 'until' => now()->getTimestamp() + 60];
            } catch (RuntimeException $failure) {
                self::log($failure);
                $last = ['unanswered' => true, 'until' => now()->getTimestamp() + 15] + $last;
            }
            Cache::put(self::OFFERED, $last, now()->addDay());
        }

        return $last['offered'] && isset($last['unanswered']) ? null : $last['offered'];
    }

    /** The checkout a token belongs to, while it can still use points: signed by this site, feature on, no order yet. */
    private static function openCheckout(mixed $token): ?string
    {
        $key = is_string($token) ? Str::before($token, '.') : '';

        return Str::isUuid($key) && hash_equals(self::token($key), $token) && self::enabled()
            && ! OnlineOrder::where('checkout_key', $key)->exists() ? $key : null;
    }

    private static function token(string $key): string
    {
        return $key.'.'.substr(self::hash('token', $key), 0, 32);
    }

    /** A keyed hash, so neither the token's signature nor a cache key can be worked out from the checkout key. */
    private static function hash(string $use, string $key): string
    {
        return hash_hmac('sha256', 'checkout-member|'.$use.'|'.$key, (string) config('app.key'));
    }

    private static function name(string $key, string $part): string
    {
        return 'checkout-member:'.self::hash($part, $key);
    }

    private static function stored(string $key, string $part): ?array
    {
        $sealed = Cache::get(self::name($key, $part));
        try {
            return is_string($sealed) ? self::seal($key)->decrypt($sealed) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    private static function store(string $key, string $part, array $value, int $seconds = self::SECONDS): array
    {
        Cache::put(self::name($key, $part), self::seal($key)->encrypt($value), $seconds);

        return $value;
    }

    /** Sealed with the checkout key as well: the file cache leaves expired files on the disk, and without that key nobody opens them. */
    private static function seal(string $key): Encrypter
    {
        return new Encrypter(hex2bin(self::hash('seal', $key)), 'AES-256-CBC');
    }

    private static function locked(string $key, string $part, Closure $change): ?array
    {
        return Cache::lock(self::name($key, $part.'-lock'), 10)->block(8, $change);
    }

    /** Only the form's own fields, as the browser would have posted them (a box without its tick posts nothing), and the step it was on. */
    private static function typed(array $draft): array
    {
        $typed = ['checkout_step' => in_array($draft['checkout_step'] ?? null, [1, '1'], true) ? 1 : 2];
        foreach (Arr::only($draft, CheckoutRequest::typedFields()) as $field => $value) {
            $value = match (true) {
                $field === 'vouchers' => self::voucherIds($value),
                $value === true => '1',
                is_string($value), is_int($value), is_float($value) => mb_substr((string) $value, 0, 500),
                default => [],
            };
            if ($value !== []) {
                $typed[$field] = $value;
            }
        }

        return $typed;
    }

    /** @return list<string> */
    private static function voucherIds(mixed $ids): array
    {
        return array_slice(array_values(array_filter(is_array($ids) ? $ids : [], Str::isUuid(...))), 0, 8);
    }

    private static function storeNumber(): ?string
    {
        return (StoreInfo::query()->first() ?? new StoreInfo)->whatsapp_number;
    }

    /** @return array{state: string} */
    private static function unavailable(Exception $failure): array
    {
        self::log($failure);

        return ['state' => 'unavailable'];
    }

    /** The reason only, never a number or the App's body; once a minute, because the page asks every few seconds. */
    private static function log(Exception $failure): void
    {
        if (Cache::add('checkout-member-logged', true, 60)) {
            Log::warning('Member points at the checkout: no answer from Qammaris App.', ['reason' => $failure->getMessage()]);
        }
    }
}
