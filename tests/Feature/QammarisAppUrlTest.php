<?php

namespace Tests\Feature;

use App\Jobs\ForwardBiteshipWebhook;
use App\Models\OnlineOrder;
use App\Services\QammarisAppClient;
use App\Support\OrderTaskLink;
use App\Support\QammarisAppUrl;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Plain http to a local Qammaris App only with APP_ENV=local and a loopback host; https everywhere else. */
class QammarisAppUrlTest extends TestCase
{
    public static function urls(): array
    {
        return [
            'https production' => ['production', 'https://api.qammarisapp.com/api/public/v1', true],
            'https local' => ['local', 'https://api.qammarisapp.test/api/public/v1', true],
            'http 127.0.0.1 local' => ['local', 'http://127.0.0.1:8040/api/public/v1', true],
            'http localhost local' => ['local', 'http://localhost:8040/api/public/v1', true],
            'http LOCALHOST local' => ['local', 'http://LOCALHOST:8040/api/public/v1', true],
            'http ::1 local' => ['local', 'http://[::1]:8040/api/public/v1', true],
            'http loopback production' => ['production', 'http://127.0.0.1:8040/api/public/v1', false],
            'http loopback staging' => ['staging', 'http://127.0.0.1:8040/api/public/v1', false],
            'http loopback testing' => ['testing', 'http://localhost:8040/api/public/v1', false],
            'http lan host local' => ['local', 'http://192.168.1.20:8040/api/public/v1', false],
            'http public host local' => ['local', 'http://api.qammarisapp.com/api/public/v1', false],
            'loopback-looking host local' => ['local', 'http://127.0.0.1.evil.com/api/public/v1', false],
            'localhost as user local' => ['local', 'http://localhost@evil.com/api/public/v1', false],
            'user and password on loopback local' => ['local', 'http://user:pass@127.0.0.1:8040/api/public/v1', false],
            'user on https production' => ['production', 'https://user@api.qammarisapp.com/api/public/v1', false],
            'other scheme local' => ['local', 'ftp://127.0.0.1/api', false],
            'no host local' => ['local', 'http:///api/public/v1', false],
            'empty' => ['local', '', false],
        ];
    }

    #[DataProvider('urls')]
    public function test_the_shared_rule(string $env, string $url, bool $allowed): void
    {
        $this->app['env'] = $env;

        $this->assertSame($allowed, QammarisAppUrl::allowed($url));
    }

    public function test_member_benefits_reach_a_local_app_over_http_only_in_local(): void
    {
        config([
            'qammaris_app.base_url' => 'http://127.0.0.1:8040/api/public/v1',
            'qammaris_app.api_key' => 'local-key-not-real',
            'qammaris_app.webhook_secret' => 'local-webhook-secret-not-real',
        ]);
        Http::fake(['http://127.0.0.1:8040/api/public/v1/members/benefits' => Http::response(['data' => [
            'member' => false, 'tier' => null, 'free_local_shipping' => ['eligible' => false, 'min_spend' => null],
        ]])]);
        $client = app(QammarisAppClient::class);

        $this->app['env'] = 'production';
        $this->assertFalse($client->configured());

        $this->app['env'] = 'local';
        $this->assertTrue($client->configured());
        $this->assertFalse($client->memberBenefits('6281234567890')['member']);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'http://127.0.0.1:8040/api/public/v1/members/benefits');

        config(['qammaris_app.base_url' => 'http://127.0.0.1.evil.com/api/public/v1']);
        $this->assertFalse($client->configured());
    }

    public function test_task_link_and_biteship_forward_follow_the_same_rule(): void
    {
        $order = (new OnlineOrder)->forceFill(['public_id' => '01JABCDE2F3G4H5J6K7M8N9P0Q']);
        config([
            'orders_api.app_task_links' => true, 'orders_api.app_orders_url' => 'http://127.0.0.1:5173/orders',
            'services.biteship.forward_url' => 'http://127.0.0.1:8040/api/integrations/biteship', 'services.biteship.forward_secret' => str_repeat('s', 32),
        ]);

        $this->app['env'] = 'local';
        $this->assertSame(['url' => 'http://127.0.0.1:5173/orders/01JABCDE2F3G4H5J6K7M8N9P0Q', 'in_app' => true], OrderTaskLink::for($order));
        $this->assertTrue(ForwardBiteshipWebhook::enabled());

        $this->app['env'] = 'production';
        $this->assertFalse(OrderTaskLink::for($order)['in_app']);
        $this->assertFalse(ForwardBiteshipWebhook::enabled());
    }
}
