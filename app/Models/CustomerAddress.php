<?php

namespace App\Models;

use App\Support\Wilayah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An address an admin confirmed for reuse. Archived instead of deleted; staff may edit it (ORD-31). */
class CustomerAddress extends Model
{
    public const TYPES = ['local' => 'local_delivery', 'intercity' => 'intercity'];

    protected $fillable = ['label', 'type', 'address', 'postcode', 'wilayah_kode', 'location_url', 'confirmed_by', 'last_used_at', 'archived_at'];

    protected $casts = ['last_used_at' => 'datetime', 'archived_at' => 'datetime', 'edited_at' => 'datetime'];

    protected static function booted(): void
    {
        // ORD-33: a kelurahan from the list writes its own postcode.
        static::saving(function (CustomerAddress $address): void {
            if ($address->isDirty('wilayah_kode') && ($place = Wilayah::find($address->wilayah_kode)) !== null) {
                $address->postcode = $place['kodepos'] ?? $address->postcode;
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** ORD-31: the staff member who last edited this address. */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }
}
