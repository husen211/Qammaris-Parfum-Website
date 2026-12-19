<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * W6: devices an admin account signed in on. An encrypted cookie lists up to 5 accounts as id.auth_version.token; such
 * a device has its own account-lock bucket at sign-in. Raising auth_version elsewhere (reset, role change, deactivation)
 * makes every device a stranger again; the account's own password change re-issues the entry on that device, and
 * logging out removes it.
 */
class AdminKnownDevice
{
    public const COOKIE = 'qammaris_admin_device';

    private const MINUTES = 60 * 24 * 365;

    /** Token of this device for the account's current auth version, or null when the device is not known. */
    public static function token(Request $request, User $account, ?int $version = null): ?string
    {
        $version ??= (int) ($account->auth_version ?? 1);
        foreach (self::entries($request) as [$id, $entryVersion, $token]) {
            if ($id === (string) $account->id && $entryVersion === (string) $version) {
                return $token;
            }
        }

        return null;
    }

    public static function cookie(Request $request, User $user, ?string $token = null): Cookie
    {
        $entries = array_filter(self::entries($request), fn ($entry) => $entry[0] !== (string) $user->id);
        $entries[] = [(string) $user->id, (string) (int) ($user->auth_version ?? 1), $token ?? Str::random(40)];
        $value = implode(',', array_map(fn ($entry) => implode('.', $entry), array_slice(array_values($entries), -5)));

        return cookie(self::COOKIE, $value, self::MINUTES, httpOnly: true);
    }

    /** The cookie without this account's entry (forgotten entirely when no other account is left). */
    public static function forget(Request $request, User $user): Cookie
    {
        $entries = array_filter(self::entries($request), fn ($entry) => $entry[0] !== (string) $user->id);
        if ($entries === []) {
            return cookie()->forget(self::COOKIE);
        }

        return cookie(self::COOKIE, implode(',', array_map(fn ($entry) => implode('.', $entry), $entries)), self::MINUTES, httpOnly: true);
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private static function entries(Request $request): array
    {
        $entries = [];
        foreach (explode(',', (string) $request->cookie(self::COOKIE)) as $entry) {
            $parts = explode('.', $entry);
            if (count($parts) === 3 && $parts[2] !== '') {
                $entries[] = $parts;
            }
        }

        return $entries;
    }
}
