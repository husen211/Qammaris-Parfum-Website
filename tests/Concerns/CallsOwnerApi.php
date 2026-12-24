<?php

namespace Tests\Concerns;

use App\Support\OwnerApi\OwnerApi;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Signed calls of the Owner's assistant through Qammaris App (OWNER-API-01). */
trait CallsOwnerApi
{
    use SignsOrderApiRequests;

    protected const APP_OWNER = '665f0c2a9b1e4a0012ab0001';

    protected function enableOwnerApi(array $overrides = []): void
    {
        $this->enableOrderApi($overrides + ['orders_api.app_owner_ids' => [self::APP_OWNER]]);
    }

    /** @param  array<string, mixed>|string|null  $body  a string is sent byte for byte, such as an image */
    protected function ownerApi(string $method, string $path, array|string|null $body = null, array $headers = [], string $actor = self::APP_OWNER): TestResponse
    {
        $uri = '/'.OwnerApi::PATH.$path.(str_contains($path, '?') ? '&' : '?').'actor='.$actor;

        return $this->orderApi($method, $uri, $body, $headers + ($method === 'GET' ? [] : ['Idempotency-Key' => Str::random(24)]));
    }

    /** The envelope of the Order API, with codes of its own next to the ones of that contract. */
    protected function assertApiError(TestResponse $response, int $status, string $code): object
    {
        $response->assertStatus($status)->assertJsonStructure(['error' => ['code', 'message'], 'request_id'])
            ->assertJsonPath('error.code', $code)->assertHeader('X-Qammaris-Api-Version', '1');

        return json_decode($response->getContent(), false, 512, JSON_THROW_ON_ERROR);
    }
}
