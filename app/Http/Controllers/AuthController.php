<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AdminMiddleware;
use App\Models\User;
use App\Support\AdminHome;
use App\Support\AdminKnownDevice;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /** W6: failed sign-ins per account (or per known device) from any IP before it is locked, the lock in seconds, and per day. */
    private const ACCOUNT_ATTEMPTS = 10;

    private const ACCOUNT_LOCK_SECONDS = 900;

    private const ACCOUNT_DAILY_ATTEMPTS = 30;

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

        // Each attempt is counted before the password is checked (the per-IP count is best effort on the file cache;
        // the account count below is locked).
        $throttleKey = $this->throttleKey($request, $identifier);
        if (RateLimiter::hit($throttleKey, 60) > 5) {
            return $this->lockedOut($throttleKey, $field);
        }
        // W6: counted per account whatever the IP, so changing IP does not allow endless guessing (an unknown name gets
        // its own counter and the same message). A device this account signed in on before, with the account's current
        // auth version, counts in its own bucket: a stranger's guesses cannot keep the Owner out, and guesses on that
        // device are still limited. A password reset or role change makes every device a stranger again.
        $account = User::query()->where($column, $value)->first(['id', 'auth_version']);
        $deviceToken = $account ? AdminKnownDevice::token($request, $account) : null;
        $accountKey = match (true) {
            $deviceToken !== null => 'login-device|'.hash('sha256', $account->id.'|'.$deviceToken),
            $account !== null => 'login-account|'.$account->id,
            default => 'login-account|name:'.hash('sha256', Str::transliterate(Str::lower($identifier))),
        };
        // 10 failures per 15-minute window start a 15-minute lock; once a day window holds 30 failures, the lock is an
        // hour, so slow guessing timed around the short window slows down too. A lock never outlasts an hour: a correct
        // password on a new device is not held all day. Counted under a cache lock: the production file cache does not
        // increment atomically.
        $lockKey = $accountKey.'|lock';
        $dayKey = $accountKey.'|day';
        try {
            $counted = Cache::lock('login-count|'.$accountKey, 10)->block(5, function () use ($lockKey, $dayKey, $accountKey): array {
                if (RateLimiter::tooManyAttempts($lockKey, 1)) {
                    return [true, 0];
                }
                $lockSeconds = RateLimiter::hit($dayKey, 86400) >= self::ACCOUNT_DAILY_ATTEMPTS ? 3600 : self::ACCOUNT_LOCK_SECONDS;
                $count = RateLimiter::hit($accountKey, self::ACCOUNT_LOCK_SECONDS);
                if ($count > self::ACCOUNT_ATTEMPTS) {
                    RateLimiter::hit($lockKey, $lockSeconds);

                    return [true, 0];
                }

                return [false, $count === self::ACCOUNT_ATTEMPTS ? $lockSeconds : 0];
            });
        } catch (LockTimeoutException) {
            return back()->withErrors([$field => 'Terlalu banyak percobaan masuk. Silakan coba lagi sebentar lagi.'])->onlyInput($field);
        }
        [$locked, $lockOnFailure] = $counted;
        if ($locked) {
            return $this->lockedOut($lockKey, $field);
        }

        if (Auth::attempt([$column => $value, 'password' => $request->input('password'), 'is_active' => true], false)) {
            RateLimiter::clear($throttleKey);
            // Only failures count: this attempt is taken back out. A known device's bucket is reset; the shared stranger
            // bucket keeps the strangers' failures (a sign-in must not hand them fresh tries), and is cleared rather than
            // left at 0 or below so its counter and timer always expire together.
            try {
                Cache::lock('login-count|'.$accountKey, 10)->block(5, function () use ($accountKey, $dayKey, $deviceToken): void {
                    foreach ([[$accountKey, self::ACCOUNT_LOCK_SECONDS], [$dayKey, 86400]] as [$key, $decay]) {
                        if ($deviceToken !== null || RateLimiter::decrement($key, $decay) <= 0) {
                            RateLimiter::clear($key);
                        }
                    }
                });
            } catch (LockTimeoutException) {
                // The sign-in itself stands; at worst this one attempt stays counted until its window ends.
                Log::warning('admin_login_count_not_returned');
            }
            $request->session()->regenerate();

            /** @var User $user */
            $user = Auth::user();
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
            $request->session()->put(AdminMiddleware::SESSION_AUTH_VERSION, (int) ($user->auth_version ?? 1));
            $request->session()->put(AdminMiddleware::SESSION_LAST_ACTIVITY, now()->timestamp);

            return redirect()->intended(AdminHome::url($user))
                ->withCookie(AdminKnownDevice::cookie($request, $user, $deviceToken));
        }

        if ($lockOnFailure > 0) {
            RateLimiter::hit($lockKey, $lockOnFailure);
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

    private function throttleKey(Request $request, string $identifier): string
    {
        return Str::transliterate(Str::lower($identifier)).'|'.$request->ip();
    }
}
