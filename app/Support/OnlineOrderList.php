<?php

namespace App\Support;

use App\Models\OnlineOrder;
use Illuminate\Database\Eloquent\Builder;

/** Which online orders a list shows. The admin list and the Owner API share the filters, the search and the counts. */
final class OnlineOrderList
{
    public const FILTERS = [
        'active' => 'Aktif',
        'website' => 'Menunggu konfirmasi website',
        'awaiting_customer' => 'Menunggu customer',
        'needs_payment' => 'Perlu dibayar',
        'needs_shipping' => 'Perlu dikirim/diambil',
        'in_transit' => 'Dalam pengiriman',
        'completed' => 'Selesai',
        'cancelled' => 'Dibatalkan',
        'reimburse' => 'Talangan belum diganti',
        'issues' => 'Ada kendala',
        'keep' => 'Keep aktif',
        'refund' => 'Refund belum selesai',
        'reconcile' => 'Perlu rekonsiliasi',
        'all' => 'Semua',
    ];

    /** Newest first. ADM-02: a search looks in every status, so a finished or cancelled order is found from any tab. */
    public static function query(string $filter, string $search = ''): Builder
    {
        $query = OnlineOrder::query()->with('items')->withCount(['issues as open_issues_count' => fn ($issues) => $issues->where('status', 'open')])->latest('id');
        if ($search !== '') {
            return self::matching($query, $search);
        }

        return match ($filter) {
            'active' => $query->whereNotIn('stage', [OnlineOrder::STAGE_COMPLETED, OnlineOrder::STAGE_CANCELLED]),
            'website' => $query->where('lifecycle', 'draft'),
            'awaiting_customer' => $query->where('lifecycle', 'awaiting_customer'),
            'needs_payment' => $query->where('stage', OnlineOrder::STAGE_DETAILS_RECEIVED),
            'needs_shipping' => $query->where('stage', OnlineOrder::STAGE_PAID),
            'in_transit' => $query->where('stage', OnlineOrder::STAGE_SHIPPED),
            'reimburse' => $query->where('driver_funding', 'staff_advance')->whereNotNull('staff_advance_amount')->whereNull('staff_reimbursed_at'),
            'issues' => $query->whereHas('issues', fn ($issues) => $issues->where('status', 'open')),
            'keep' => $query->where('keep_status', 'active'),
            'refund' => $query->where('payment_status', 'refund_pending'),
            'reconcile' => $query->where('refund_status', 'needs_reconciliation'),
            'all' => $query,
            default => $query->where('stage', $filter),
        };
    }

    /** @return array{reconcile: int, refund: int, issues: int, website: int, reimburse: int} orders that wait for someone, whatever list is shown */
    public static function attention(): array
    {
        $count = fn (string $filter) => self::query($filter)->count();

        return ['reconcile' => $count('reconcile'), 'refund' => $count('refund'), 'issues' => $count('issues'), 'website' => $count('website'), 'reimburse' => $count('reimburse')];
    }

    private static function matching(Builder $query, string $search): Builder
    {
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
        // MEMBER-03: numbers are kept as 0812…, 62812… or +62812…, so a whole number is looked up without that start.
        $digits = preg_match('/^[\d\s+().-]+$/', $search) ? preg_replace('/\D+/', '', $search) : '';
        $digits = strlen($digits) >= 8 ? preg_replace('/^(?:0|62)/', '', $digits) : $digits;

        return $query->where(fn ($inner) => $inner->where('code', 'like', $like)->orWhere('customer_name', 'like', $like)
            ->orWhere('customer_phone', 'like', $like)->orWhere('buyer_name', 'like', $like)
            ->when(strlen($digits) >= 4, fn ($number) => $number->orWhere('buyer_phone', 'like', '%'.$digits.'%')->orWhere('customer_phone', 'like', '%'.$digits.'%')));
    }
}
