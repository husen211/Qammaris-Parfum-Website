<?php

namespace App\Support;

/**
 * The one rule for every Qammaris App address the Website calls or links to (public API, order webhook, Biteship
 * forward, App order page): https with a host and no user:password. Only with APP_ENV=local may it also be plain
 * http to this laptop (127.0.0.1, localhost, ::1), so a local App at http://127.0.0.1:8040 can be tested end to end.
 */
final class QammarisAppUrl
{
    private const LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = $parts['scheme'] ?? '';
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && app()->environment('local')
            && in_array(strtolower(trim($parts['host'], '[]')), self::LOOPBACK_HOSTS, true);
    }
}
