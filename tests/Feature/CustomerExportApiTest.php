<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\SignsOrderApiRequests;
use Tests\TestCase;

/** MEMBER-02 step 5: old Website customers for the one-off App import; off unless switched on. Synthetic data only. */
class CustomerExportApiTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase, SignsOrderApiRequests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->enableOrderApi();
    }

    public function test_off_by_default(): void
    {
        $this->orderApi('GET', '/customers')->assertStatus(503)->assertJsonPath('error.code', 'customers_export_disabled');
    }

    public function test_lists_names_numbers_and_order_counts_page_by_page_without_anonymized_customers(): void
    {
        config(['orders_api.customers_export' => true]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER]);
        // Orders remember their customer by number (ORD-05).
        $completed = $this->v2Order('pickup', ['customer_name' => 'UJI Pelanggan Satu', 'customer_phone' => '0800 0000 0301']);
        $completed->forceFill(['lifecycle' => 'completed'])->saveQuietly();
        $open = $this->v2Order('pickup', ['customer_name' => 'UJI Pelanggan Satu', 'customer_phone' => '0800 0000 0301']);
        $open->forceFill(['created_at' => now()->subDay()])->saveQuietly();
        // A newer cancelled order is not "the last order".
        $this->v2Order('pickup', ['customer_name' => 'UJI Pelanggan Satu', 'customer_phone' => '0800 0000 0301'])->forceFill(['lifecycle' => 'cancelled'])->saveQuietly();
        $cancelled = $this->v2Order('pickup', ['customer_name' => 'UJI Pelanggan Dua', 'customer_phone' => '0800 0000 0302']);
        $cancelled->forceFill(['lifecycle' => 'cancelled'])->saveQuietly();
        $one = Customer::where('phone', '6280000000301')->sole();
        $one->forceFill(['note' => 'Catatan staf rahasia'])->save();
        $this->assertSame([$one->id, $one->id], [$completed->fresh()->customer_id, $open->fresh()->customer_id]);
        $completed->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
        Customer::create(['name' => 'Pelanggan dianonimkan', 'phone' => '6280000000303', 'created_by' => $staff->id])->forceFill(['anonymized_at' => now()])->save();
        // Remembered without any order.
        Customer::create(['name' => 'UJI Pelanggan Tiga', 'phone' => '6280000000304', 'created_by' => $staff->id]);

        $four = $this->v2Order('pickup', ['customer_name' => 'UJI Pelanggan Empat', 'customer_phone' => '0800 0000 0305']);
        $four->forceFill(['lifecycle' => 'completed'])->saveQuietly();
        $anonymized = $this->v2Order('pickup', ['customer_name' => 'Pelanggan dianonimkan', 'customer_phone' => '0800 0000 0306']);
        $anonymized->forceFill(['lifecycle' => 'completed'])->saveQuietly();
        Customer::where('phone', '6280000000306')->sole()->forceFill(['anonymized_at' => now()])->save();

        $first = $this->orderApi('GET', '/customers?limit=1')->assertOk()->assertHeader('X-Qammaris-Request-Id');
        $first->assertJsonPath('has_more', true)->assertJsonCount(1, 'data');
        $this->assertSame([
            'id' => (string) $one->id, 'name' => 'UJI Pelanggan Satu', 'phone' => '6280000000301',
            'last_order_at' => $open->fresh()->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'orders' => ['completed' => 1, 'open' => 1],
        ], $first->json('data.0'));
        // Never notes or addresses.
        $this->assertStringNotContainsString('rahasia', $first->getContent());

        $second = $this->orderApi('GET', '/customers?limit=2&cursor='.$first->json('next_cursor'))->assertOk();
        $this->assertSame(
            [(string) $four->customer_id],
            array_column($second->json('data'), 'id'),
            'only cancelled, no orders, and anonymized customers are left out',
        );
        $second->assertJsonPath('has_more', false)->assertJsonPath('next_cursor', null)->assertJsonPath('data.0.orders', ['completed' => 1, 'open' => 0]);
    }

    public function test_bad_parameters_and_unsigned_requests_are_refused(): void
    {
        config(['orders_api.customers_export' => true]);
        $this->orderApi('GET', '/customers?limit=500')->assertStatus(422)->assertJsonPath('error.details.fields.limit', '1–200');
        $this->orderApi('GET', '/customers?cursor=bm9wZQ')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->orderApi('GET', '/customers?cursor[]=x')->assertStatus(422)->assertJsonPath('error.details.fields.cursor', fn ($value) => is_string($value));
        $this->getJson('/integrations/qammaris-app/orders/v1/customers')->assertStatus(401);
    }
}
