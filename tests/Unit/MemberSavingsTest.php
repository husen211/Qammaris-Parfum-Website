<?php

namespace Tests\Unit;

use App\Support\MemberSavings;
use PHPUnit\Framework\TestCase;

class MemberSavingsTest extends TestCase
{
    public function test_shared_checkout_page_and_server_examples(): void
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/member-savings.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            $discount = MemberSavings::voucherDiscount($case['goods'], $case['vouchers']);
            $this->assertSame(
                [$case['reaches'], $case['voucher_discount'], $case['max_points']],
                [MemberSavings::reaches($case['goods'], $case['vouchers']), $discount, MemberSavings::maxPoints($case['goods'], $case['balance'], $discount)],
                $case['name'],
            );
        }
    }
}
