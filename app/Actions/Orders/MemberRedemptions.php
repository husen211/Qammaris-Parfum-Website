<?php

namespace App\Actions\Orders;

use App\Actions\Orders\Concerns\MutatesV2Order;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\MemberRedemptionUnanswered;
use App\Exceptions\OnlineOrderRejected;
use App\Exceptions\OrderValidationFailed;
use App\Exceptions\QammarisAppRefused;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderAdjustment;
use App\Models\User;
use App\Services\QammarisAppClient;
use App\Support\Rupiah;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;

/**
 * MEMBER-02 step 4 (Owner 2026-12-13, App plan 0040): staff use the member's points and App vouchers (stamp and tier gift)
 * on an order, without a code (the chat is the proof). MEMBER-03: also on a website checkout, once staff matched the
 * buyer's number with the chat (`MemberBenefits::numberProven`). Qammaris App keeps the
 * only ledger: the Website asks it to hold exactly N points and these vouchers for the order, and keeps the App's answer
 * as one locked discount ("Poin & voucher member"). The Website never works out a balance itself.
 *
 * A request is written on the order first (`member_redemption_pending`), then sent. A clear answer replaces the discount;
 * a refusal leaves everything as it was. With no answer (timeout, 5xx) the request stays on the order as unsure: the App
 * may or may not have applied it, so payment waits until staff press Pakai or Lepas again and the App answers (both are
 * idempotent there). Cancelling the order needs nothing here: the App gives everything back when it reads the order.
 */
class MemberRedemptions
{
    use MutatesV2Order;

    public const UNSURE = 'Qammaris App belum menjawab. Tekan Pakai atau Lepas lagi.';

    /** Shown when payment or packing waits for an unsure request. */
    public const PENDING = 'Poin & voucher member belum pasti. Tekan Pakai atau Lepas lagi dulu.';

    /** Other goods while points or vouchers are on the order (plan 0040, agent's choice 7); ongkir can still change. */
    public const LOCKS_CHANGES = 'Lepas poin & voucher member dulu, lalu ganti barang.';

    /** Other goods once packed: the App counts the redemption as sold and only a cancel gives it back. */
    public const LOCKED_AFTER_PACKING = 'Poin member sudah terkunci. Batalkan pesanan untuk ganti barang.';

    /** A price adjustment while points or vouchers can still change: it would move the base the App checked. */
    public const LOCKS_ADJUSTMENTS = 'Lepas poin & voucher member dulu, lalu ubah harga.';

    /** MEMBER-03: another buyer while this one's points or vouchers are on the order. */
    public const LOCKS_BUYER = 'Lepas poin & voucher member dulu, lalu ganti pemesan.';

    /** Another buyer once those points can no longer go back. */
    public const LOCKS_BUYER_FOR_GOOD = 'Poin member sudah terkunci. Pemesan tidak bisa diganti.';

    /** The standing line while a request has no clear answer and only Lepas is offered. */
    public const PENDING_RELEASE = 'Poin & voucher member belum pasti. Tekan Lepas lagi.';

    public const APP_MISSING = 'Qammaris App belum tersambung.';

    /** MEMBER-03: the member's number was typed by the customer; staff match it with the chat before points are used. */
    public const NUMBER_UNPROVEN = 'Cocokkan nomor pemesan dengan chat dulu.';

    public const PENDING_APP_MISSING = 'Poin & voucher member belum pasti. Qammaris App belum tersambung.';

    /** A website checkout waits as `draft` for its confirmation; points may already be on it. */
    private const OPEN_LIFECYCLES = ['draft', 'awaiting_customer', 'active'];

    private const REFUSALS = [
        'NOT_MEMBER' => 'Nomor ini belum member Qammaris App.',
        'POINTS_INSUFFICIENT' => 'Poin member tidak cukup.',
        'POINTS_OVER_LIMIT' => 'Poin melebihi sisa belanja.',
        'VOUCHER_UNAVAILABLE' => 'Voucher sudah tidak bisa dipakai. Muat ulang.',
        'VOUCHER_LIMIT' => 'Maksimal 1 voucher stamp dan 3 voucher tier.',
        'MIN_SPEND' => 'Belanja belum mencapai minimal voucher.',
        'ORDER_CLOSED' => 'Pesanan sudah batal di Qammaris App.',
        'ORDER_LOCKED' => 'Barang sudah tercatat terjual di Qammaris App.',
        'MEMBER_CHANGED' => 'Poin member lain masih terpasang. Lepas dulu.',
        'MEMBER_BENEFITS_DISABLED' => 'Poin member belum aktif di Qammaris App.',
        'WEBSITE_SYNC_DISABLED' => 'Poin member belum aktif di Qammaris App.',
    ];

    public function __construct(private readonly QammarisAppClient $app) {}

    public static function enabled(): bool
    {
        return (bool) config('orders.member_redeem.enabled') && app(QammarisAppClient::class)->configured();
    }

    /** Why points and vouchers cannot be put on (or changed on) this order now; null when they can. */
    public static function applyRefusal(OnlineOrder $order): ?string
    {
        return match (true) {
            ! self::enabled() => 'Fitur poin member belum aktif.',
            ! $order->isV2() => 'Pesanan lama tidak bisa memakai poin member.',
            ! in_array($order->lifecycle, self::OPEN_LIFECYCLES, true) => 'Pesanan sudah selesai atau dibatalkan.',
            // QC 2026-12-13: also after a payment (like a Potongan, an overpayment is shown and returned), so "Lepas, ubah,
            // pakai lagi" keeps working; once packed the App counts the goods as sold and nothing can change.
            $order->chargesLocked() || $order->preparation_status === 'packed' => 'Barang sudah dipacking atau diserahkan.',
            MemberBenefits::memberPhone($order) === null => 'Isi nomor WhatsApp customer dulu.',
            // The number decides whose points are used; one the customer typed is not proof enough.
            ! MemberBenefits::numberProven($order) => self::NUMBER_UNPROVEN,
            default => null,
        };
    }

    /** Why what the order holds cannot be given back now; null when it can (also after a payment, until packing). */
    public static function releaseRefusal(OnlineOrder $order): ?string
    {
        return match (true) {
            ! in_array($order->lifecycle, self::OPEN_LIFECYCLES, true) => 'Pesanan sudah selesai atau dibatalkan.',
            $order->chargesLocked() => OnlineOrder::CHARGES_LOCKED,
            $order->preparation_status === 'packed' => 'Barang sudah dipacking.',
            default => null,
        };
    }

    /**
     * Points or vouchers are on the order (or a request is unanswered) and can still change: goods and price adjustments
     * wait for Lepas. Once packed the App has counted them as sold (ORDER_LOCKED), so Potongan and ongkir work as before.
     */
    public static function locksGoods(OnlineOrder $order): bool
    {
        return $order->holdsMemberRedemption() && self::releaseRefusal($order) === null;
    }

    /**
     * What points and vouchers are counted against (plan 0040, rule 3): the goods after the other discounts staff gave,
     * without ongkir and paperbag, in whole rupiah. The member discount itself is not part of it.
     */
    public static function goodsTotal(OnlineOrder $order): int
    {
        $others = (int) $order->adjustments()->where('status', 'approved')
            ->where(fn ($query) => $query->whereNull('kind')->orWhere('kind', '!=', OnlineOrderAdjustment::KIND_MEMBER_REDEMPTION))
            ->get(['amount'])->sum(fn (OnlineOrderAdjustment $adjustment) => Rupiah::minorUnits($adjustment->amount));

        return intdiv(max(0, Rupiah::minorUnits($order->subtotal()) + min(0, $others)), 100);
    }

    /**
     * The member's balance and vouchers for the staff page, or why there is none: `['state' => 'member', ...]`,
     * `['state' => 'not_member']` or `['state' => 'unavailable']`. Asked fresh on every page view (balances move).
     *
     * @return array<string, mixed>
     */
    public function wallet(OnlineOrder $order): array
    {
        $phone = MemberBenefits::memberPhone($order);
        if ($phone === null || ! self::enabled()) {
            return ['state' => 'unavailable'];
        }
        try {
            $wallet = $this->app->memberWallet($phone, $order->public_id);
        } catch (RuntimeException $failure) {
            Log::warning('Member wallet lookup failed.', ['reason' => $failure->getMessage()]);

            return ['state' => 'unavailable'];
        }

        return $wallet['member'] ? ['state' => 'member'] + $wallet : ['state' => 'not_member'];
    }

    /**
     * Holds exactly these points and vouchers for the order (both empty = give everything back).
     *
     * @param  list<string>  $voucherIds
     */
    public function apply(OnlineOrder $order, int $revision, User $actor, int $points, array $voucherIds): OnlineOrder
    {
        abort_unless($actor->exists && Gate::forUser($actor)->allows('orders.manage'), 403);
        $voucherIds = array_values(array_unique(array_map('strtolower', $voucherIds)));
        if ($points < 0 || $points > 1_000_000 || count($voucherIds) > 8 || array_filter($voucherIds, fn ($id) => ! Str::isUuid($id))) {
            throw new OrderValidationFailed('Periksa poin dan voucher.', ['points' => 'Poin tidak valid']);
        }
        if ($points === 0 && $voucherIds === []) {
            return $this->release($order, $revision, $actor);
        }

        return $this->locked($order, function () use ($order, $revision, $actor, $points, $voucherIds): OnlineOrder {
            $order = $this->intend($order, $revision, $actor, ['action' => 'apply', 'points' => $points, 'voucher_ids' => $voucherIds], self::applyRefusal(...));

            return $this->send($order, $actor);
        });
    }

    /** Gives everything the order holds back to the member. */
    public function release(OnlineOrder $order, int $revision, User $actor): OnlineOrder
    {
        abort_unless($actor->exists && Gate::forUser($actor)->allows('orders.manage'), 403);

        return $this->locked($order, function () use ($order, $revision, $actor): OnlineOrder {
            $order = $this->intend($order, $revision, $actor, ['action' => 'release'], function (OnlineOrder $order): ?string {
                if (! $order->holdsMemberRedemption()) {
                    return 'Tidak ada poin atau voucher di pesanan ini.';
                }

                // Also with the switch off: points already on an order can always go back (only new use is switched off).
                return app(QammarisAppClient::class)->configured() ? self::releaseRefusal($order) : self::APP_MISSING;
            });

            return $this->send($order, $actor);
        });
    }

    private static function actorName(User $actor): string
    {
        return Str::limit(trim((string) $actor->name) ?: 'Staf', 60, '');
    }

    /** Text for a refusal code of the App. */
    public static function refusalMessage(string $code): string
    {
        return self::REFUSALS[$code] ?? 'Qammaris App menolak ('.$code.').';
    }

    /** One request per order at a time, so two taps or two tabs never race each other at the App. */
    private function locked(OnlineOrder $order, \Closure $work): OnlineOrder
    {
        try {
            return Cache::lock('member-redemption:'.$order->getKey(), 30)->block(5, $work);
        } catch (LockTimeoutException) {
            throw new OnlineOrderRejected('Poin member pesanan ini sedang diproses. Coba lagi sebentar.');
        }
    }

    /**
     * Writes the request on the order (with the revision staff saw) before anything goes to the App. Under the lock, a
     * request still on the order never finished (no answer, a failed save, a lost process), so the new one is "unsure":
     * only a clear answer of the App removes the mark (QC round 2).
     *
     * @param  \Closure(OnlineOrder): ?string  $refusal
     */
    private function intend(OnlineOrder $order, int $revision, User $actor, array $intent, \Closure $refusal): OnlineOrder
    {
        // PAPERBAG-01: other goods after discounts can make the paperbag free. The App is asked before the order is locked.
        app(MemberBenefits::class)->primePaperbag($order);

        return $this->mutateV2($order, $revision, $actor, function (OnlineOrder $order) use ($intent, $refusal, $actor): bool {
            if (($reason = $refusal($order)) !== null) {
                throw new InvalidOrderTransition($reason);
            }
            $order->member_redemption_pending = $intent + [
                'token' => Str::random(24), 'unsure' => $order->member_redemption_pending !== null,
                'by' => self::actorName($actor), 'at' => now()->toIso8601String(),
            ];

            return true;
        });
    }

    private function send(OnlineOrder $order, User $actor): OnlineOrder
    {
        $intent = $order->member_redemption_pending;
        $actorName = self::actorName($actor);
        // The number as sent: the stored discount belongs to this member even if another tab changes the number meanwhile.
        $phone = (string) MemberBenefits::memberPhone($order);
        try {
            $answer = $intent['action'] === 'apply'
                ? $this->app->putMemberRedemption($order->public_id, [
                    'order_number' => $order->code, 'phone' => $phone,
                    'goods_total' => self::goodsTotal($order), 'points' => $intent['points'], 'voucher_ids' => $intent['voucher_ids'], 'actor_name' => $actorName,
                ])
                : $this->app->deleteMemberRedemption($order->public_id, $actorName) + ['release' => true];
        } catch (QammarisAppRefused $refused) {
            // Nothing changed at the App. After an unanswered request its state is still unknown, so the mark stays.
            $this->finishOrUnsure($order, $intent['token'], $actor, fn (OnlineOrder $order): bool => ! $intent['unsure'] && $this->clear($order));
            throw new OnlineOrderRejected(self::refusalMessage($refused->appCode));
        } catch (RuntimeException $failure) {
            // Status only: never the number or the App's body.
            Log::warning('Member redemption got no answer.', ['reason' => $failure->getMessage()]);
            $this->finishOrUnsure($order, $intent['token'], $actor, function (OnlineOrder $order): bool {
                $order->member_redemption_pending = ['unsure' => true] + $order->member_redemption_pending;

                return true;
            });
            throw new MemberRedemptionUnanswered;
        }

        return $this->finishOrUnsure($order, $intent['token'], $actor, fn (OnlineOrder $order): bool => $this->settle($order, $actor, $answer, $phone));
    }

    /** A failed save after the App answered leaves the request on the order; the next Pakai or Lepas treats it as unsure. */
    private function finishOrUnsure(OnlineOrder $order, string $token, User $actor, \Closure $change): OnlineOrder
    {
        try {
            return $this->finish($order, $token, $actor, $change);
        } catch (PDOException) {
            // QueryException, and the raw PDOException a failed commit rethrows.
            Log::warning('Member redemption answer not stored.', ['reason' => 'database']);

            throw new MemberRedemptionUnanswered;
        }
    }

    /** Runs `$change` only while the order still carries this request (a later one replaced it otherwise). */
    private function finish(OnlineOrder $order, string $token, User $actor, \Closure $change): OnlineOrder
    {
        return $this->mutateV2($order, null, $actor, fn (OnlineOrder $order): bool => ($order->member_redemption_pending['token'] ?? null) === $token && $change($order));
    }

    private function clear(OnlineOrder $order): bool
    {
        $order->member_redemption_pending = null;

        return true;
    }

    /** Stores the App's clear answer: the discount follows it exactly, and the request mark goes. */
    private function settle(OnlineOrder $order, User $actor, array $answer, string $phone): bool
    {
        $this->clear($order);
        $row = $order->memberRedemption();
        // Points or a voucher held (even worth Rp0 on this order) stay visible as the row, so Lepas can give them back.
        if (isset($answer['release']) || ($answer['points'] === 0 && $answer['vouchers'] === [])) {
            if ($row !== null) {
                $returned = $row->details ? ' · '.self::returnedSummary($row->details) : '';
                $row->delete();
                $order->unsetRelation('adjustments');
                $this->orderEvent($order, $actor, 'member_redeem_released', 'Poin & voucher dikembalikan ke member'.$returned);
            }

            return true;
        }
        $details = [
            'points' => $answer['points'], 'points_discount' => $answer['points_discount'], 'vouchers' => $answer['vouchers'],
            'voucher_discount' => $answer['voucher_discount'], 'discount' => $answer['discount'], 'balance_after' => $answer['balance_after'],
            'phone_hash' => MemberBenefits::phoneHash($phone),
        ];
        $amount = '-'.Rupiah::decimal($answer['discount'] * 100);
        // `kind` and `details` are not mass assignable: only this answer of the App makes a locked member row.
        if ($row === null) {
            $order->adjustments()->make([
                'amount' => $amount, 'reason' => OnlineOrderAdjustment::MEMBER_REDEMPTION_LABEL, 'requested_by' => $actor->id,
                'status' => 'approved', 'decided_by' => $actor->id, 'decided_at' => now(),
            ])->forceFill(['kind' => OnlineOrderAdjustment::KIND_MEMBER_REDEMPTION, 'details' => $details])->save();
        } else {
            $row->forceFill(['amount' => $amount, 'details' => $details, 'decided_by' => $actor->id, 'decided_at' => now()])->save();
        }
        $order->unsetRelation('adjustments');
        // After a payment the discount can leave money to return, shown like a Potongan's.
        $overpaid = OnlineOrderAdjustments::overpaidCents($order);
        $this->orderEvent($order, $actor, 'member_redeem_applied', self::summary($details)
            .($overpaid > 0 ? ' · lebih bayar '.Rupiah::format(Rupiah::decimal($overpaid)) : ''));

        return true;
    }

    /** "120 poin · Voucher Platinum (Rp 80.000)": what went back to the member, for the order history. */
    private static function returnedSummary(array $details): string
    {
        return collect([($details['points'] ?? 0) > 0 ? $details['points'].' poin' : null])->merge(collect($details['vouchers'] ?? [])->pluck('label'))
            ->filter()->join(' · ').' ('.Rupiah::format(Rupiah::decimal(($details['discount'] ?? 0) * 100)).')';
    }

    /** "-Rp 80.000 · 120 poin · Voucher Platinum" for the order history (amounts written like other adjustments). */
    public static function summary(array $details): string
    {
        return collect([Rupiah::format(Rupiah::decimal(-$details['discount'] * 100)), $details['points'] > 0 ? $details['points'].' poin' : null])
            ->merge(collect($details['vouchers'] ?? [])->pluck('label'))->filter()->join(' · ');
    }
}
