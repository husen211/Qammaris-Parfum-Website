<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ProductExternalIdentity extends Model
{
    public const PROVIDER_SHOPEE = 'shopee';

    public const PROVIDER_MAJOO = 'majoo';

    public const PROVIDER_QAMMARIS_APP = 'qammaris_app';

    public const SUPPORTED_PROVIDERS = [
        self::PROVIDER_SHOPEE,
        self::PROVIDER_MAJOO,
        self::PROVIDER_QAMMARIS_APP,
    ];

    protected $fillable = [
        'provider',
        'external_product_id',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Qammaris App identities for lowercase UUIDs, whatever case they were stored in (W2 skipped rows are keyed in
     * lowercase; valid rows keep the App's case).
     *
     * @param  list<string>  $ids
     */
    public function scopeForAppIds(Builder $query, array $ids): Builder
    {
        return $query->where('provider', self::PROVIDER_QAMMARIS_APP)
            ->whereIn(DB::raw('lower(external_product_id)'), $ids);
    }
}
