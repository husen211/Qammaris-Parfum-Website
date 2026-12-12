<?php

namespace App\Support;

use App\Models\GuestOrderHistory;
use App\Models\GuestOrderHistoryEntry;
use App\Models\OnlineOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * ORD-04 "Pesanan Saya" without login, kept 10 days on this browser only.
 *
 * The browser gets a random key in an encrypted, HttpOnly, Secure (when HTTPS), SameSite=Lax cookie; the server keeps
 * only its SHA-256 and which orders that browser opened (checkout or status link). No order token, recipient data or
 * account lives in the cookie or in localStorage. The Laravel session lifetime is untouched (admin policy differs).
 * Each detail still opens through its own link and follows the customer-link rules.
 *
 * ORD-34: each entry keeps the SHA-256 of the link this browser opened. The list shows (and links to) an order only
 * while that is still the order's link, so a link staff made again never reaches a browser that held the old one.
 */
final class CustomerOrderHistory
{
    public const COOKIE = 'qam_orders';

    public const DAYS = 10;

    public const LIMIT = 20;

    /** $token is the raw customer link this browser just opened or received, never one read back from the order. */
    public static function remember(OnlineOrder $order, string $token): void
    {
        if (! hash_equals((string) $order->customer_token_hash, OnlineOrder::tokenHash($token))) {
            return;
        }
        $history = self::current() ?? self::start();
        $history->entries()->updateOrCreate(['online_order_id' => $order->id], ['token_hash' => OnlineOrder::tokenHash($token), 'opened_at' => now()]);
        $keep = $history->entries()->orderByDesc('opened_at')->orderByDesc('id')->limit(self::LIMIT)->pluck('id');
        $history->entries()->whereNotIn('id', $keep)->delete();
        $history->forceFill(['expires_at' => now()->addDays(self::DAYS)])->save();
    }

    /**
     * An entry whose link was made again (or saved before ORD-34, without a hash) is removed instead of shown.
     *
     * @return Collection<int, array{order: OnlineOrder, token: string}> newest first; expired or dead links are left out
     */
    public static function entries(): Collection
    {
        $history = self::current();
        if (! $history) {
            return collect();
        }

        $entries = $history->entries()->with('order.items')->where('opened_at', '>=', now()->subDays(self::DAYS))
            ->orderByDesc('opened_at')->orderByDesc('id')->limit(self::LIMIT)->get();
        [$current, $replaced] = $entries->filter(fn ($entry) => $entry->order)->partition(fn ($entry) => is_string($entry->token_hash)
            && hash_equals((string) $entry->order->customer_token_hash, $entry->token_hash));
        if ($replaced->isNotEmpty()) {
            $history->entries()->whereKey($replaced->modelKeys())->delete();
        }

        return $current->filter(fn ($entry) => $entry->order->customerLinkUsable())
            ->map(fn ($entry) => ['order' => $entry->order, 'token' => $entry->order->customer_token_encrypted])
            ->values();
    }

    /** ORD-34: a new customer link was made; no browser's list keeps the order under the old one. */
    public static function forgetOrder(OnlineOrder $order): void
    {
        GuestOrderHistoryEntry::query()->where('online_order_id', $order->id)->delete();
    }

    public static function forget(): void
    {
        self::current()?->delete();
        Cookie::queue(Cookie::forget(self::COOKIE));
    }

    private static function current(): ?GuestOrderHistory
    {
        $key = request()->cookie(self::COOKIE);
        if (! is_string($key) || strlen($key) !== 64) {
            return null;
        }

        return GuestOrderHistory::query()->where('key_hash', hash('sha256', $key))->where('expires_at', '>', now())->first();
    }

    private static function start(): GuestOrderHistory
    {
        // Lazy housekeeping: expired lists are removed whenever a new one starts.
        GuestOrderHistory::query()->where('expires_at', '<', now())->limit(200)->delete();
        $key = Str::random(64);
        Cookie::queue(Cookie::make(self::COOKIE, $key, self::DAYS * 24 * 60, '/', null, request()->isSecure() || config('session.secure'), true, false, 'lax'));
        // The same request may remember again; let current() see the new key.
        request()->cookies->set(self::COOKIE, $key);

        return GuestOrderHistory::create(['key_hash' => hash('sha256', $key), 'expires_at' => now()->addDays(self::DAYS)]);
    }
}
