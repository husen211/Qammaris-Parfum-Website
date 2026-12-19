<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AdminMiddleware;
use App\Models\User;
use App\Support\AdminHome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    /** W6: sign-in attempts per account (or per known device) from any IP before it is locked, and the lock in seconds. */
    private const ACCOUNT_ATTEMPTS = 10;

    private const ACCOUNT_LOCK_SECONDS = 900;

    /**
     * W6: encrypted cookie listing the accounts (max 5) that signed in on this device, each with its auth version and a
     * random token; such a device has its own account-lock bucket.
     */
    private const DEVICE_COOKIE = 'qammaris_admin_device';

    private const DEVICE_COOKIE_MINUTES = 60 * 24 * 365;

    // Tampilkan Form Login
    public function showLoginForm()
    {
        return view('auth.login');
    }

    /**
     * Sign in with email or username (Owner D3). No remember-me (D7); inactive accounts get the same
     * generic error as a wrong password so account status is not disclosed.
     */
    public function login(Request $request)
    {
        // Older clients/tests still post "email"; the form now posts "login".
        $field = $request->has('login') ? 'login' : 'email';
        $request->validate([
            $field => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);
        $identifier = trim((string) $request->input($field));
        $column = filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $value = $column === 'username' ? Str::lower($identifier) : $identifier;

        // Each attempt is counted before the password is checked, so parallel requests cannot slip past a limit.
        $throttleKey = $this->throttleKey($request, $identifier);
        if (RateLimiter::hit($throttleKey, 60) > 5) {
            return $this->lockedOut($throttleKey, $field);
        }
        // W6: counted per account whatever the IP, so changing IP does not allow endless guessing (an unknown name gets
        // its own counter and the same message). A device this account signed in on before, with the account's current
        // auth version, counts in its own bucket: a stranger's guesses cannot keep the Owner out, and guesses on that
        // device are still limited. A password reset or role change makes every device a stranger again.
        $account = User::query()->where($column, $value)->first(['id', 'auth_version']);
        $deviceToken = $account ? $this->deviceToken($request, $account) : null;
        $accountKey = match (true) {
            $deviceToken !== null => 'login-device|'.hash('sha256', $account->id.'|'.$deviceToken),
            $account !== null => 'login-account|'.$account->id,
            default => 'login-account|name:'.hash('sha256', Str::lower($identifier)),
        };
        $attempts = RateLimiter::hit($accountKey, self::ACCOUNT_LOCK_SECONDS);
        if ($attempts > self::ACCOUNT_ATTEMPTS) {
            return $this->lockedOut($accountKey, $field);
        }

        if (Auth::attempt([$column => $value, 'password' => $request->input('password'), 'is_active' => true], false)) {
            RateLimiter::clear($throttleKey);
            // Only this bucket: signing in on a known device does not hand a locked-out stranger fresh guesses.
            RateLimiter::clear($accountKey);
            $request->session()->regenerate();

            /** @var User $user */
            $user = Auth::user();
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
            $request->session()->put(AdminMiddleware::SESSION_AUTH_VERSION, (int) ($user->auth_version ?? 1));
            $request->session()->put(AdminMiddleware::SESSION_LAST_ACTIVITY, now()->timestamp);

            return redirect()->intended(AdminHome::url($user))
                ->withCookie($this->deviceCookie($request, $user, $deviceToken ?? Str::random(40)));
        }

        if ($attempts === self::ACCOUNT_ATTEMPTS) {
            Log::warning('admin_login_account_locked', ['user_id' => $account?->id, 'known_device' => $deviceToken !== null]);
        }

        return back()->withErrors([
            $field => 'Email/username atau password salah.',
        ])->onlyInput($field);
    }

    /**
     * Logout returns to the admin login inside the PWA scope. The flag lets that page delete the
     * qammaris-admin-* caches; Clear-Site-Data is not used because it would wipe the public cart too.
     */
    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login')
            ->with('status', 'Anda sudah keluar. HP ini aman dipakai orang lain.')
            ->with('admin_clear_caches', true);
    }

    private function lockedOut(string $key, string $field): RedirectResponse
    {
        $seconds = RateLimiter::availableIn($key);
        $wait = $seconds > 90 ? ceil($seconds / 60).' menit' : $seconds.' detik';

        return back()->withErrors([
            $field => "Terlalu banyak percobaan masuk. Silakan coba lagi dalam {$wait}.",
        ])->onlyInput($field);
    }

    /** @return list<array{0: string, 1: string, 2: string}> [user id, auth version, token] entries of this device */
    private function deviceEntries(Request $request): array
    {
        $entries = [];
        foreach (explode(',', (string) $request->cookie(self::DEVICE_COOKIE)) as $entry) {
            $parts = explode('.', $entry);
            if (count($parts) === 3 && $parts[2] !== '') {
                $entries[] = $parts;
            }
        }

        return $entries;
    }

    private function deviceToken(Request $request, User $account): ?string
    {
        foreach ($this->deviceEntries($request) as [$id, $version, $token]) {
            if ($id === (string) $account->id && $version === (string) (int) ($account->auth_version ?? 1)) {
                return $token;
            }
        }

        return null;
    }

    private function deviceCookie(Request $request, User $user, string $token): Cookie
    {
        $entries = array_filter($this->deviceEntries($request), fn ($entry) => $entry[0] !== (string) $user->id);
        $entries[] = [(string) $user->id, (string) (int) ($user->auth_version ?? 1), $token];
        $value = implode(',', array_map(fn ($entry) => implode('.', $entry), array_slice(array_values($entries), -5)));

        return cookie(self::DEVICE_COOKIE, $value, self::DEVICE_COOKIE_MINUTES, httpOnly: true);
    }

    private function throttleKey(Request $request, string $identifier): string
    {
        return Str::transliterate(Str::lower($identifier)).'|'.$request->ip();
    }
}
