<?php

namespace App\Support;

use App\Services\QammarisAppClient;

/**
 * MEMBER-02/MEMBER-03: what a member's vouchers and points take off the goods, worked out like Qammaris App does it, to show
 * a price before the App answers (its answer always replaces this one). Vouchers first, together at most the goods and only
 * when the goods reach all their minimums; then as many points as still fit. Ongkir and the paperbag are never part of it.
 * The checkout page counts the same in resources/js/checkout-member/logic.js; tests/fixtures/member-savings.json checks both.
 */
final class MemberSavings
{
    /** The App takes at most this many vouchers of a kind on one order. */
    public const MAX_VOUCHERS = ['stamp' => 1, 'tier' => 3];

    /** @param  list<array{value: int, min_spend: int}>  $vouchers */
    public static function reaches(int $goods, array $vouchers): bool
    {
        return $vouchers === [] || ($goods > 0 && $goods >= array_sum(array_column($vouchers, 'min_spend')));
    }

    /** @param  list<array{value: int, min_spend: int}>  $vouchers */
    public static function voucherDiscount(int $goods, array $vouchers): int
    {
        return min(max(0, $goods), array_sum(array_column($vouchers, 'value')));
    }

    /** The most points this balance can put on the goods that the vouchers leave. */
    public static function maxPoints(int $goods, int $balance, int $voucherDiscount): int
    {
        return max(0, min($balance, intdiv(max(0, $goods - $voucherDiscount), QammarisAppClient::RUPIAH_PER_POINT)));
    }
}
