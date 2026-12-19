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

    public function test_a_device_the_account_signed_in_on_before_is_not_held_by_the_account_lock(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com', 'username' => 'owner', 'password' => 'correct-password', 'role' => 'admin']);
        $cookie = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->getCookie('qammaris_admin_device');
        $this->assertNotNull($cookie);
        $this->post(route('logout'));

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$attempt])
                ->post(route('login.perform'), ['email' => $user->email, 'password' => 'wrong-password']);
        }

        // A stranger stays locked; the email and the username count separately, so the lock says nothing about either.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertSessionHasErrors('email', fn (string $message): bool => str_contains($message, 'coba lagi dalam'));
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.201'])
            ->post(route('login.perform'), ['email' => 'owner', 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email', fn (string $message): bool => $message === 'Email/username atau password salah.');
        $this->assertGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withCookie('qammaris_admin_device', $cookie->getValue())
            ->post(route('login.perform'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    private function throttleKey(string $email): string
    {
        return Str::transliterate(Str::lower(trim($email))).'|'.self::IP_ADDRESS;
    }
}
