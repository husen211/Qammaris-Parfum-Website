<?php

namespace App\Models;

use App\Support\OwnerApi\OwnerApi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class OnlineOrderEvent extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = [
        'created', 'advance', 'revert', 'cancel', 'details_updated', 'link_regenerated', 'advance_recorded', 'reimbursed',
    ];

    /** OWNER-API-01: an admin change made by the Owner's own assistant, under the Owner's name. */
    public const SOURCE_ASSISTANT = 'claude';

    protected $fillable = ['kind', 'stage', 'actor_type', 'source', 'actor_user_id', 'actor_app_user_id', 'actor_display_name', 'staff_name', 'note', 'idempotency_key', 'request_id', 'delivery'];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (OnlineOrderEvent $event): void {
            // Public event ID (contract `event_id`).
            $event->public_id ??= (string) Str::ulid();
            if ($event->actor_type === 'admin' && OwnerApi::handles(request())) {
                $event->source = self::SOURCE_ASSISTANT;
                $event->request_id = request()->attributes->get('order_api_app_request_id');
            }
        });
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function actorLabel(): string
    {
        return match ($this->actor_type) {
            'customer' => 'Customer',
            'staff' => ($this->staff_name ?: 'Staf').' (staf)',
            'app' => ($this->actor_display_name ?: 'Karyawan').' (App)',
            'system' => $this->source === 'biteship' ? 'Biteship (otomatis)' : 'Sistem (otomatis)',
            default => ($this->actor?->name ?? 'Admin').($this->source === self::SOURCE_ASSISTANT ? ' (lewat Claude)' : ''),
        };
    }
}
