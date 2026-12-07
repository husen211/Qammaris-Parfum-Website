<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderCustomers;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use App\Support\DeliveryPin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\SeedsWilayah;
use Tests\TestCase;

/** ORD-31: staff edit a customer's saved address from the Pelanggan page; old orders keep their own copy. */
class CustomerAddressEditTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase, SeedsWilayah;

    private User $staff;

    private Customer $customer;

    private CustomerAddress $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seedWilayah();
        Queue::fake();
        config(['orders.v2_enabled' => true, 'orders.simple_ux' => true]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        $this->customer = Customer::create(['name' => 'E2E Lina Sintetis', 'phone' => '6281200003131', 'created_by' => $this->staff->id]);
        $this->home = $this->address($this->customer, ['label' => 'Rumah', 'type' => 'local', 'address' => 'Jl. Sintetis 7, pagar hijau', 'location_url' => 'https://www.google.com/maps?q=-0.889500,119.870200']);
        $this->address($this->customer, ['label' => 'Kantor', 'type' => 'intercity', 'address' => 'Jl. Uji Raya No. 12, Panakkukang, Makassar', 'postcode' => '90231']);
    }

    public function test_staff_edit_a_saved_address_and_who_and_when_are_kept(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(2, 30));
        $page = $this->actingAs($this->staff)->get(route('admin.customers.show', $this->customer))->assertOk();
        $page->assertSee('aria-controls="alamat-'.$this->home->id.'-form"', false)->assertSee('data-pin-field', false)
            ->assertSee(route('admin.customers.addresses.update', [$this->customer, $this->home]), false);

        $this->patch(route('admin.customers.addresses.update', [$this->customer, $this->home]), [
            'editing_address' => $this->home->id, 'label' => '  Rumah   Ibu ', 'fulfillment' => 'local_delivery',
            'address' => "Jl. Sintetis 9,\n rumah cat biru", 'postcode' => '94111', 'location_url' => ' -0.8901, 119.8712 ',
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.customers.show', $this->customer).'#alamat-'.$this->home->id)
            ->assertSessionHas('success');

        $home = $this->home->fresh();
        $this->assertSame(['Rumah Ibu', 'local', 'Jl. Sintetis 9, rumah cat biru', null, 'https://www.google.com/maps?q=-0.890100,119.871200'],
            [$home->label, $home->type, $home->address, $home->postcode, $home->location_url], 'normalised like the order forms; no kode pos for Dalam kota');
        $this->assertSame($this->staff->id, $home->edited_by);
        $this->assertSame('2026-12-07 02:30:00', $home->edited_at->format('Y-m-d H:i:s'));
        $this->get(route('admin.customers.show', $this->customer))->assertSee('Diubah 7 Des 2026, 10.30 oleh '.$this->staff->name);

        // Dalam kota → Luar kota takes the kode pos of the picked Daerah pengiriman (ORD-33); an unchanged save does not move the attribution.
        $this->travel(1)->hours();
        $this->patch(route('admin.customers.addresses.update', [$this->customer, $this->home]), [
            'label' => 'Rumah Ibu', 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis 9, rumah cat biru, Donggala', 'wilayah_kode' => self::KARUWISI, 'postcode' => '94351', 'location_url' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['intercity', self::KARUWISI, '90111', null], [$this->home->fresh()->type, $this->home->fresh()->wilayah_kode, $this->home->fresh()->postcode, $this->home->fresh()->location_url],
            'the kode pos comes from the picked kelurahan, never from the browser');
        $editedAt = $this->home->fresh()->edited_at;
        $this->travel(1)->hours();
        $this->patch(route('admin.customers.addresses.update', [$this->customer, $this->home]), [
            'label' => 'Rumah Ibu', 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis 9, rumah cat biru, Donggala', 'wilayah_kode' => self::KARUWISI, 'postcode' => '94351',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($editedAt->equalTo($this->home->fresh()->edited_at));
    }

    public function test_an_address_of_another_customer_is_not_found_even_with_invalid_input(): void
    {
        $other = Customer::create(['name' => 'E2E Lain', 'phone' => '6281200003132', 'created_by' => $this->staff->id]);
        $before = $this->home->fresh()->toArray();

        $this->actingAs($this->staff)->patch(route('admin.customers.addresses.update', [$other, $this->home]), [
            'label' => 'Dicuri', 'fulfillment' => 'local_delivery', 'address' => 'Jl. Lain 1',
        ])->assertNotFound();
        $this->patch(route('admin.customers.addresses.update', [$other, $this->home]), [])->assertNotFound();
        $this->assertSame($before, $this->home->fresh()->toArray());
    }

    public function test_an_archived_address_is_refused(): void
    {
        app(OnlineOrderCustomers::class)->archiveAddress($this->home, $this->staff);
        $before = $this->home->fresh()->toArray();

        $this->actingAs($this->staff)->patch(route('admin.customers.addresses.update', [$this->customer, $this->home]), [
            'label' => 'Rumah baru', 'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis 10',
        ])->assertRedirect()->assertSessionHas('error', 'Alamat ini sudah diarsipkan, jadi tidak bisa diubah.');
        $this->assertSame($before, $this->home->fresh()->toArray());
        $this->assertNull($this->home->fresh()->edited_by);
    }

    public function test_validation_follows_the_order_forms_and_reopens_only_that_form(): void
    {
        $url = route('admin.customers.addresses.update', [$this->customer, $this->home]);
        $this->actingAs($this->staff)->from(route('admin.customers.show', $this->customer))->patch($url, [
            'editing_address' => $this->home->id, 'label' => str_repeat('x', 41), 'fulfillment' => 'pickup', 'address' => '', 'postcode' => '12',
        ])->assertRedirect(route('admin.customers.show', $this->customer))
            ->assertSessionHasErrorsIn('address', ['label', 'fulfillment', 'address']);

        // Luar kota: the order forms' 15-character minimum and a Daerah pengiriman from the list (ORD-33).
        $this->patch($url, ['editing_address' => $this->home->id, 'label' => 'Kantor', 'fulfillment' => 'intercity', 'address' => 'Jl. Pendek', 'wilayah_kode' => '99.99.99.9999'])
            ->assertSessionHasErrorsIn('address', ['address', 'wilayah_kode']);
        $page = $this->get(route('admin.customers.show', $this->customer));
        $page->assertSee('Pilih daerah pengiriman dari daftar.')->assertSee('Alamat minimal 15 karakter.')->assertSee('data-address-refused', false)
            ->assertDontSee('role="alert"', false); // the page's own alert is for the other forms

        // The pin follows the admin forms: a pin on the store is refused, something unreadable too.
        $store = config('orders.shipping_quotes.origin');
        $this->patch($url, ['label' => 'Rumah', 'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis 7', 'location_url' => $store['latitude'].', '.$store['longitude']])
            ->assertSessionHasErrorsIn('address', ['location_url' => DeliveryPin::AT_STORE_STAFF]);
        $this->patch($url, ['label' => 'Rumah', 'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis 7', 'location_url' => 'bukan titik'])
            ->assertSessionHasErrorsIn('address', ['location_url']);
        $this->assertSame('Rumah', $this->home->fresh()->label);
        $this->assertNull($this->home->fresh()->edited_by);
    }

    public function test_an_old_order_keeps_its_copy_after_the_address_is_edited(): void
    {
        $order = $this->v2Order('local_delivery', ['customer_name' => 'E2E Lina Sintetis', 'customer_phone' => '081200003131']);
        $customer = Customer::findOrFail($order->customer_id);
        $address = $this->address($customer, ['label' => 'Rumah', 'type' => 'local', 'address' => 'Jl. Lama 3', 'location_url' => 'https://www.google.com/maps?q=-0.889500,119.870200']);
        $order = app(OnlineOrderCustomers::class)->useAddress($order, $order->revision, $this->staff, $address->id);
        $copy = $order->fresh()->only(['fulfillment', 'address', 'postcode', 'location_url', 'customer_address_id', 'revision', 'updated_at']);
        $this->assertSame(['Jl. Lama 3', $address->id], [$copy['address'], $copy['customer_address_id']]);

        $this->actingAs($this->staff)->patch(route('admin.customers.addresses.update', [$customer, $address]), [
            'label' => 'Kantor', 'fulfillment' => 'intercity', 'address' => 'Jl. Baru Sekali No. 99, Makassar', 'wilayah_kode' => self::KARUWISI, 'location_url' => '',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Jl. Baru Sekali No. 99, Makassar', $address->fresh()->address);
        $this->assertEquals($copy, $order->fresh()->only(array_keys($copy)), 'the order keeps the address it was given');
        $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('Jl. Lama 3');
    }

    public function test_only_order_staff_may_edit(): void
    {
        $data = ['label' => 'Rumah baru', 'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis 10'];
        $url = route('admin.customers.addresses.update', [$this->customer, $this->home]);

        $this->patch($url, $data)->assertRedirect(url('/admin/login'));
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CUSTOMER]))->patch($url, $data)->assertForbidden();
        $this->assertSame('Rumah', $this->home->fresh()->label);

        // The operation checks the permission itself too, for any later caller.
        $this->expectException(HttpException::class);
        app(OnlineOrderCustomers::class)->updateAddress($this->home, $data + ['type' => 'local', 'postcode' => null, 'location_url' => null], User::factory()->create(['role' => User::ROLE_CUSTOMER]));
    }

    public function test_an_anonymized_customer_has_no_editable_address(): void
    {
        $this->customer->forceFill(['anonymized_at' => now()])->save();

        $this->actingAs($this->staff)->patch(route('admin.customers.addresses.update', [$this->customer, $this->home]), [
            'label' => 'Rumah baru', 'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis 10',
        ])->assertNotFound();
    }

    private function address(Customer $customer, array $values): CustomerAddress
    {
        $address = new CustomerAddress($values + ['last_used_at' => now()]);
        $address->customer_id = $customer->id;
        $address->save();

        return $address->fresh();
    }
}
