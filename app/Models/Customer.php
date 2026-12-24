<?php

namespace App\Models;

use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Repeat customer (ORD-02c). Contact data is visible only to admin accounts with order access (D13). */
class Customer extends Model
{
    protected $fillable = ['name', 'phone', 'note', 'created_by'];

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class)->whereNull('archived_at')->orderByDesc('last_used_at')->orderByDesc('id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(OnlineOrder::class)->latest('id');
    }

    /** ORD-05: the customer list, latest order first, narrowed by a name or by at least four digits of a number. */
    public function scopeDirectory(Builder $query, string $search = ''): void
    {
        $query->whereNull('anonymized_at')->withCount('orders')->withMax('orders', 'created_at')
            ->orderByDesc('orders_max_created_at')->orderByDesc('id');
        if ($search === '') {
            return;
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
        $digits = (string) preg_replace('/\D+/', '', $search);
        $query->where(fn (Builder $match) => $match->where('name', 'like', $like)
            ->when(strlen($digits) >= 4, fn (Builder $number) => $number->orWhere('phone', 'like', '%'.(PhoneNumber::normalize($search) ?? $digits).'%')));
    }
}
