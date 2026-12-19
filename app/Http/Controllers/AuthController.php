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

class AuthController extends Controller
{
    /** W6: failed sign-ins per account from any IP before it is locked, and the lock in seconds. */
    private const ACCOUNT_ATTEMPTS = 10;

    private const ACCOUNT_LOCK_SECONDS = 900;

    /** W6: encrypted cookie listing the accounts (max 5) that signed in on this device; lets them past the account lock. */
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

        $throttleKey = $this->throttleKey($request, $identifier);
        if ($response = $this->lockedOut($throttleKey, 5, $field)) {
            return $response;
        }
        // Counted per typed name whatever the IP, so changing IP does not allow endless guessing. Keyed by the name, not
        // the account, so the lock reveals nothing about which names exist or belong together.
        $accountKey = 'login-account|'.hash('sha256', Str::transliterate(Str::lower($identifier)));
        $accountId = User::query()->where($column, $value)->value('id');
        $knownDevice = $accountId !== null
            && in_array((string) $accountId, explode(',', (string) $request->cookie(self::DEVICE_COOKIE)), true);
        // A device this account signed in on before is not held by the account lock, so a stranger's failed guesses
        // cannot keep the Owner out; it stays under the per-IP limit.
        if (! $knownDevice && ($response = $this->lockedOut($accountKey, self::ACCOUNT_ATTEMPTS, $field))) {
            return $response;
        }

        if (Auth::attempt([$column => $value, 'password' => $request->input('password'), 'is_active' => true], false)) {
            RateLimiter::clear($throttleKey);
            RateLimiter::clear($accountKey);
            $request->session()->regenerate();

            /** @var User $user */
            $user = Auth::user();
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
            $request->session()->put(AdminMiddleware::SESSION_AUTH_VERSION, (int) ($user->auth_version ?? 1));
            $request->session()->put(AdminMiddleware::SESSION_LAST_ACTIVITY, now()->timestamp);

            $devices = array_filter(explode(',', (string) $request->cookie(self::DEVICE_COOKIE)), fn ($id) => $id !== (string) $user->id);
            $devices = implode(',', array_slice([...$devices, (string) $user->id], -5));

            return redirect()->intended(AdminHome::url($user))
                ->withCookie(cookie(self::DEVICE_COOKIE, $devices, self::DEVICE_COOKIE_MINUTES, httpOnly: true));
        }

        RateLimiter::hit($throttleKey, 60);
        if (RateLimiter::hit($accountKey, self::ACCOUNT_LOCK_SECONDS) === self::ACCOUNT_ATTEMPTS) {
            Log::warning('admin_login_account_locked', ['minutes' => self::ACCOUNT_LOCK_SECONDS / 60]);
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

    private function lockedOut(string $key, int $limit, string $field): ?RedirectResponse
    {
        if (! RateLimiter::tooManyAttempts($key, $limit)) {
            return null;
        }
        $seconds = RateLimiter::availableIn($key);
        $wait = $seconds > 90 ? ceil($seconds / 60).' menit' : $seconds.' detik';

        return back()->withErrors([
            $field => "Terlalu banyak percobaan masuk. Silakan coba lagi dalam {$wait}.",
        ])->onlyInput($field);
    }

    private function throttleKey(Request $request, string $identifier): string
    {
        return Str::transliterate(Str::lower($identifier)).'|'.$request->ip();
    }
}
