<?php

namespace App\Exceptions;

use App\Actions\Orders\MemberRedemptions;

/** Qammaris App gave no clear answer about a member's points and vouchers; the request stays on the order as unsure. */
class MemberRedemptionUnanswered extends OnlineOrderRejected
{
    public function __construct()
    {
        parent::__construct(MemberRedemptions::UNSURE);
    }
}
