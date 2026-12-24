<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\IntegrationOutbox;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\CallsOwnerApi;
use Tests\Concerns\SeedsWilayah;
use Tests\TestCase;

/** OWNER-API-01: the saved customers of online orders, with the rules of the admin pages (ORD-05, ORD-31). */
class OwnerApiCustomerTest extends TestCase
{
    use BuildsV2Orders, CallsOwnerApi, RefreshDatabase, SeedsWilayah;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seedWilayah();
        Queue::fake();
        $this->enableOwnerApi();
        config(['orders.simple_ux' => true]);
        User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    }

    public function test_customers_are_found_read_and_corrected(): void
    {
        // An order remembers its customer by itself (ORD-05).
        $order = $this->v2Order('local_delivery');
        $budi = $this->customer('E2E Budi', '6281200007777');

        $list = $this->ownerApi('GET', '/customers')->assertOk()->json();
        $this->assertSame([['E2E Siti Rahma', '081234567890', 1], ['E2E Budi', '081200007777', 0]], array_map(fn (array $row) => [$row['name'], $row['phone'], $row['orders']], $list['customers']));
        $this->ownerApi('GET', '/customers?search=0812-0000-7777')->assertOk()->assertJsonCount(1, 'customers')->assertJsonPath('customers.0.id', $budi->id);

        config(['orders.member_benefits.enabled' => true, 'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1', 'qammaris_app.api_key' => 'synthetic-website-key',
            'qammaris_app.webhook_secret' => 'synthetic-webhook-secret']);
        Http::fake(['*' => Http::response(['data' => ['member' => true, 'tier' => 'gold', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 300000]]])]);
        $siti = $order->fresh()->customer_id;
        $detail = $this->ownerApi('GET', '/customers/'.$siti)->assertOk()->json('customer');
        $this->assertSame([[$order->code], 'Member Gold'], [array_column($detail['orders'], 'number'), $detail['member_tier']]);
        // A change waits for nobody else: the tier is asked of Qammaris App only when a customer is read.
        Cache::flush();
        $this->ownerApi('PATCH', '/customers/'.$siti, ['note' => 'Suka oud'])->assertOk()->assertJsonPath('customer.name', 'E2E Siti Rahma')->assertJsonPath('customer.note', 'Suka oud')
            ->assertJsonMissingPath('customer.member_tier');
        Http::assertSentCount(1);
        $this->assertApiError($this->ownerApi('PATCH', '/customers/'.$siti, ['name' => 'X']), 422, 'validation_failed');
        $this->assertApiError($this->ownerApi('GET', '/customers/999999'), 404, 'not_found');
    }

    public function test_a_saved_address_changes_only_where_it_is_named(): void
    {
        $lina = $this->customer('E2E Lina', '6281200003131');
        $home = $this->address($lina, ['label' => 'Rumah', 'type' => 'local', 'address' => 'Jl. Sintetis 7, pagar hijau', 'location_url' => 'https://www.google.com/maps?q=-0.889500,119.870200']);

        $saved = $this->ownerApi('PATCH', "/customers/{$lina->id}/addresses/{$home->id}", ['label' => 'Rumah Ibu'])->assertOk()->json('customer.addresses.0');
        $this->assertSame(['Rumah Ibu', 'local_delivery', 'Jl. Sintetis 7, pagar hijau', 'https://www.google.com/maps?q=-0.889500,119.870200'], [$saved['label'], $saved['fulfillment'], $saved['address'], $saved['maps_link']]);
        // An address that moves to another city needs its own text and area; the old pin does not travel with it.
        $this->assertApiError($this->ownerApi('PATCH', "/customers/{$lina->id}/addresses/{$home->id}", ['fulfillment' => 'intercity']), 422, 'validation_failed');
        $moved = $this->ownerApi('PATCH', "/customers/{$lina->id}/addresses/{$home->id}", ['fulfillment' => 'intercity', 'address' => 'Jl. Karuwisi Utara 12, dekat masjid', 'wilayah_kode' => self::KARUWISI])->assertOk()->json('customer.addresses.0');
        $this->assertSame([self::KARUWISI, null], [$moved['wilayah_kode'], $moved['maps_link']]);

        $budi = $this->customer('E2E Budi', '6281200007777');
        $this->assertApiError($this->ownerApi('PATCH', "/customers/{$budi->id}/addresses/{$home->id}", ['label' => 'Salah orang']), 404, 'not_found');
        $this->assertApiError($this->ownerApi('POST', "/customers/{$budi->id}/addresses/{$home->id}/archive"), 404, 'not_found');
        $this->ownerApi('POST', "/customers/{$lina->id}/addresses/{$home->id}/archive")->assertOk()->assertJsonCount(0, 'customer.addresses');
        $this->assertNotNull($home->fresh()->archived_at);
    }

    public function test_personal_data_is_removed_only_when_it_is_asked_for_in_full(): void
    {
        $order = $this->v2Order('local_delivery');
        $lina = $this->customer('E2E Lina', '6281200003131');
        $order->forceFill(['customer_id' => $lina->id])->saveQuietly();

        $this->assertApiError($this->ownerApi('POST', "/customers/{$lina->id}/anonymize"), 422, 'validation_failed');
        $running = $this->assertApiError($this->ownerApi('POST', "/customers/{$lina->id}/anonymize", ['confirm' => 'HAPUS']), 403, 'action_not_allowed');
        $this->assertStringContainsString('masih punya pesanan yang berjalan', $running->error->message);

        $order->forceFill(['customer_id' => null])->saveQuietly();
        $this->ownerApi('POST', "/customers/{$lina->id}/anonymize", ['confirm' => 'HAPUS'])->assertOk();
        $this->assertNotNull($lina->fresh()->anonymized_at);
        $this->assertApiError($this->ownerApi('GET', '/customers/'.$lina->id), 404, 'not_found');
        $this->assertApiError($this->ownerApi('PATCH', '/customers/'.$lina->id, ['name' => 'Kembali']), 404, 'not_found');
    }

    /** ORD-05: answers are kept for a week for a retry, and they repeat who the order or the customer was. */
    public function test_removed_data_does_not_come_back_from_a_stored_answer(): void
    {
        $order = $this->v2Order('local_delivery');
        $siti = Customer::findOrFail($order->fresh()->customer_id);
        $budi = $this->customer('E2E Budi', '6281200007777');
        $key = ['Idempotency-Key' => 'claude-cancel-000000001'];
        $cancel = ['revision' => $order->revision, 'reason' => 'Customer batal beli'];
        $this->ownerApi('POST', "/orders/{$order->code}/v2/cancel", $cancel, $key)->assertOk()->assertJsonPath('order.recipient.name', 'E2E Siti Rahma');
        foreach ([$siti, $budi] as $customer) {
            $this->ownerApi('PATCH', "/customers/{$customer->id}", ['note' => 'Suka oud'])->assertOk();
        }
        IntegrationOutbox::query()->update(['delivered_at' => now()]);

        $this->ownerApi('POST', "/customers/{$siti->id}/anonymize", ['confirm' => 'HAPUS'])->assertOk();
        $answers = DB::table('integration_idempotency_keys')->orderBy('id')->pluck('response_body');
        $this->assertCount(4, $answers);
        foreach (['Siti', '081234567890', 'Jl. Sintetis 1'] as $personal) {
            $this->assertStringNotContainsString($personal, $answers->implode(' '));
        }
        $this->assertStringContainsString('E2E Budi', $answers[2]);

        // The key stays used: the same request again does nothing and tells nothing.
        $events = $order->events()->count();
        $this->ownerApi('POST', "/orders/{$order->code}/v2/cancel", $cancel, $key)->assertOk()->assertExactJson(['redacted' => 'customer_anonymized']);
        $this->assertSame($events, $order->events()->count());
    }

    private function customer(string $name, string $phone): Customer
    {
        return Customer::create(['name' => $name, 'phone' => $phone]);
    }

    private function address(Customer $customer, array $values): CustomerAddress
    {
        $address = new CustomerAddress($values + ['last_used_at' => now()]);
        $address->customer_id = $customer->id;
        $address->save();

        return $address->fresh();
    }
}
