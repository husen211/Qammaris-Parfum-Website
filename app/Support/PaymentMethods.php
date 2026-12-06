<?php

namespace App\Support;

use App\Models\StoreInfo;
use App\Models\StorePaymentAccount;
use Illuminate\Support\Collection;

/**
 * ORD-13/ORD-32: the ways a customer can pay right now: transfer always (the accounts come from the store, or from
 * admin over WhatsApp), QRIS only while the store QRIS image exists. The checkout, the order page and "Ganti metode
 * pembayaran" all ask here, so a method is never offered in one place and refused in another.
 */
final class PaymentMethods
{
    /** @return list<string> keys of config('orders.payment_preferences') */
    public static function available(?string $qrisUrl = null): array
    {
        $qrisUrl ??= StoreInfo::qrisImageUrl();

        return array_values(array_filter(array_keys(config('orders.payment_preferences')), fn (string $method) => $method !== 'qris' || $qrisUrl));
    }

    public static function label(?string $method): string
    {
        return config('orders.payment_preferences')[$method] ?? (string) $method;
    }

    /**
     * The customer's name for transfer: "Transfer BRI", or the banks of several accounts ("Transfer BRI · BCA").
     *
     * @param  Collection<int, StorePaymentAccount>  $accounts
     */
    public static function transferLabel(Collection $accounts): string
    {
        $banks = $accounts->pluck('bank_name')->map(fn ($bank) => trim((string) $bank))->filter()->unique()->values();

        return $banks->isEmpty() ? self::label('transfer') : 'Transfer '.$banks->join(' · ');
    }

    /** The PartnerLogos name for a bank, when its logo file exists. */
    public static function bankLogo(?string $bank): ?string
    {
        foreach (['bri', 'bca', 'mandiri', 'bni', 'bsi'] as $key) {
            if (preg_match('/\b'.$key.'\b/i', (string) $bank)) {
                return PartnerLogos::file($key) ? $key : null;
            }
        }

        return null;
    }
}
