<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Price change after the order was agreed. Counts toward the total only once a Super Admin approves it.
 *
 * MEMBER-02 step 4: `kind` = member_redemption is the one locked discount for points and App vouchers. Its amount and
 * `details` are what Qammaris App applied; only MemberRedemptions writes or removes it, never a staff form.
 */
class OnlineOrderAdjustment extends Model
{
    public const KIND_MEMBER_REDEMPTION = 'member_redemption';

    public const MEMBER_REDEMPTION_LABEL = 'Poin & voucher member';

    protected $fillable = ['amount', 'kind', 'details', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note'];

    protected $casts = ['amount' => 'decimal:2', 'details' => 'array', 'decided_at' => 'datetime'];

    public function isMemberRedemption(): bool
    {
        return $this->kind === self::KIND_MEMBER_REDEMPTION;
    }
}
