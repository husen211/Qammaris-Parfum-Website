<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const IP_ADDRESS = '203.0.113.10';

    public function test_sixth_attempt_is_throttled_even_with_the_correct_password(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'correct-password',
            'role' => 'admin',
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from(route('login'))
                ->withServerVariables(['REMOTE_ADDR' => self::IP_ADDRESS])
                ->post(route('login.perform'), [
                    'email' => $user->email,
                    'password' => 'wrong-password',
                ])
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors('email');
        }

        $response = $this->from(route('login'))
            ->withServerVariables(['REMOTE_ADDR' => self::IP_ADDRESS])
            ->post(route('login.perform'), [
                'email' => $user->email,
                'password' => 'correct-password',
            ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('email', fn (string $message): bool => str_contains(
            $message,
            'Terlalu banyak percobaan masuk.'
        ));
        $this->assertGuest();

        RateLimiter::clear($this->throttleKey($user->email));

        $this->withServerVariables(['REMOTE_ADDR' => self::IP_ADDRESS])
            ->post(route('login.perform'), [
                'email' => $user->email,
                'password' => 'correct-password',
            ])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_failed_attempts_are_isolated_by_normalized_email(): void
    {
        $firstUser = User::factory()->create([
            'email' => 'first@example.com',
            'password' => 'correct-password',
        ]);
        $secondUser = User::factory()->create([
            'email' => 'second@example.com',
            'password' => 'correct-password',
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => self::IP_ADDRESS])
                ->post(route('login.perform'), [
                    'email' => strtoupper($firstUser->email),
                    'password' => 'wrong-password',
                ]);
        }

        $this->withServerVariables(['REMOTE_ADDR' => self::IP_ADDRESS])
            ->post(route('login.perform'), [
                'email' => $secondUser->email,
                'password' => 'correct-password',
            ])
            ->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($secondUser);
    }

    public function test_successful_login_clears_its_failed_attempt_counter(): void
    {
        $user = User::factory()->create([
            'email' => 'member@example.com',
            'password' => 'correct-password',
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => self::IP_ADDRESS])
            ->post(route('login.perform'), [
                'email' => $user->email,
                'password' => 'wrong-password',
            ]);

        $this->withServerVariables(['REMOTE_ADDR' => self::IP_ADDRESS])
            ->post(route('login.perform'), [
                'email' => $user->email,
                'password' => 'correct-password',
            ])
            ->assertRedirect(route('home'));

        $this->assertSame(0, RateLimiter::attempts($this->throttleKey($user->email)));
    }

    public function test_an_account_is_locked_after_ten_failures_from_changing_ips(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com', 'password' => 'correct-password', 'role' => 'admin']);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$attempt])
                ->post(route('login.perform'), ['email' => $user->email, 'password' => 'wrong-password'])
                ->assertSessionHasErrors('email', fn (string $message): bool => $message === 'Email/username atau password salah.');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertSessionHasErrors('email', fn (string $message): bool => str_contains($message, 'coba lagi dalam 15 menit'));
        $this->assertGuest();

        $this->travel(16)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_unknown_name_gets_the_same_lock_message(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$attempt])
                ->post(route('login.perform'), ['email' => 'nobody@example.com', 'password' => 'wrong-password']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])
            ->post(route('login.perform'), ['email' => 'nobody@example.com', 'password' => 'whatever'])
            ->assertSessionHasErrors('email', fn (string $message): bool => str_contains($message, 'coba lagi dalam 15 menit'));
    }

    public function test_a_device_the_account_signed_in_on_before_has_its_own_lock(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com', 'username' => 'owner', 'password' => 'correct-password', 'role' => 'admin']);
        $device = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->getCookie('qammaris_admin_device')->getValue();
        $this->post(route('logout'));

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$attempt])
                ->post(route('login.perform'), ['email' => $user->email, 'password' => 'wrong-password']);
        }

        // A stranger stays locked, by email or by username (one account, one counter).
        foreach ([$user->email, 'owner'] as $index => $name) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.(200 + $index)])
                ->post(route('login.perform'), ['email' => $name, 'password' => 'correct-password'])
                ->assertSessionHasErrors('email', fn (string $message): bool => str_contains($message, 'coba lagi dalam'));
        }
        $this->assertGuest();

        // The Owner's own device still gets in, and signing in there does not reset the stranger's lock.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withCookie('qammaris_admin_device', $device)
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->post(route('logout'));
        $this->defaultCookies = [];
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.210'])
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertSessionHasErrors('email');

        // Guessing on the known device is limited too (its own 10 per 15 minutes, IPs rotating).
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$attempt])->withCookie('qammaris_admin_device', $device)
                ->post(route('login.perform'), ['email' => $user->email, 'password' => 'wrong-password']);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.100'])->withCookie('qammaris_admin_device', $device)
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertSessionHasErrors('email', fn (string $message): bool => str_contains($message, 'coba lagi dalam'));
    }

    public function test_a_password_reset_makes_a_known_device_a_stranger_again(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com', 'password' => 'correct-password', 'role' => 'admin']);
        $device = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->getCookie('qammaris_admin_device')->getValue();
        $this->post(route('logout'));
        $user->forceFill(['auth_version' => (int) $user->fresh()->auth_version + 1])->save();

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$attempt])
                ->post(route('login.perform'), ['email' => $user->email, 'password' => 'wrong-password']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withCookie('qammaris_admin_device', $device)
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertSessionHasErrors('email', fn (string $message): bool => str_contains($message, 'coba lagi dalam'));
        $this->assertGuest();
    }

    public function test_the_accounts_own_password_change_keeps_the_device_known(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com', 'password' => 'correct-password', 'role' => 'admin']);
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password']);
        $device = $response->getCookie('qammaris_admin_device')->getValue();
        $device = $this->withCookie('qammaris_admin_device', $device)->put(route('admin.account.password.update'), [
            'current_password' => 'correct-password', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertSessionHasNoErrors()->getCookie('qammaris_admin_device')->getValue();
        $this->post(route('logout'));
        $this->defaultCookies = [];

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$attempt])
                ->post(route('login.perform'), ['email' => $user->email, 'password' => 'wrong-password']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withCookie('qammaris_admin_device', $device)
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'new-password-1'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    private function throttleKey(string $email): string
    {
        return Str::transliterate(Str::lower(trim($email))).'|'.self::IP_ADDRESS;
    }
}
