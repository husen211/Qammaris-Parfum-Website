<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderWorkflow;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderPayment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\OnlineOrderState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Concerns\PaysOrders;
use Tests\Concerns\SeedsWilayah;
use Tests\TestCase;

/** ORD-02d: Admin PWA pages for V2 orders, through real routes and permissions. */
class AdminOrderV2PagesTest extends TestCase
{
    use PaysOrders, RefreshDatabase, SeedsWilayah;

    private User $owner;

    private User $staff;

    private ProductVariant $alpha;

    private ProductVariant $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seedWilayah();
        config(['orders.v2_enabled' => true]);
        $this->owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'name' => 'Pemilik'])->fresh();
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER, 'name' => 'Andi Staf'])->fresh();
        $brand = Brand::create(['name' => 'Merek Uji', 'is_active' => true]);
        $category = Category::create(['name' => 'EDP']);
        [$this->alpha, $this->beta] = array_map(function (array $spec) use ($brand, $category) {
            [$name, $price] = $spec;
            $product = Product::create([
                'name' => $name, 'brand_id' => $brand->id, 'category_id' => $category->id, 'description' => 'Synthetic',
                'fragrance_notes' => ['top' => [], 'middle' => [], 'base' => []], 'gender' => 'Unisex', 'base_price' => $price,
                'publication_status' => 'published', 'is_active' => true, 'availability_source' => 'manual',
                'availability_status' => 'available', 'availability_checked_at' => now(),
            ]);

            return $product->variants()->create(['volume' => 50, 'price' => $price, 'stock' => 0, 'is_active' => true]);
        }, [['Aroma Alpha', 150000], ['Aroma Beta', 100000]]);
    }

    public function test_staff_creates_an_instagram_order_with_complete_data_and_a_new_repeat_customer(): void
    {
        // ORD-03: product -> customer -> recipient data -> create; source is an advanced option; the button is not sticky.
        $page = $this->actingAs($this->staff)->get('/admin/orders/create')->assertOk()
            ->assertSeeInOrder(['1. Produk', '2. Pelanggan', 'Data penerima', 'Isi sekarang', 'Customer isi via link', 'Opsi lanjutan', 'Pesanan dari', 'Buat pesanan</button>'], false);
        $form = substr($page->getContent(), strpos($page->getContent(), 'data-order-create'));
        $this->assertStringNotContainsString('sticky', $form);
        $this->assertStringNotContainsString('text-sm focus:border-black', $form, 'Focusable fields are 16px (no iOS zoom)');

        $response = $this->post('/admin/orders', $this->orderPayload([
            'source' => 'instagram', 'fill_customer' => '1', 'new_customer' => '1',
        ] + $this->recipient('local_delivery')));
        $order = OnlineOrder::sole();
        $response->assertRedirect(route('admin.orders.show', $order))->assertSessionHas('success', fn ($message) => str_contains($message, 'Customer tidak perlu mengisi form'));
        $this->assertSame([OnlineOrder::STATE_V2, 'instagram', 'active', 'needs_handling'], [$order->state_model, $order->source, $order->lifecycle, OnlineOrderState::queue($order)]);
        $this->assertSame(['Siti Sintetis', '6281234567890', $order->id], [Customer::sole()->name, Customer::sole()->phone, $order->customer->orders()->value('id')]);

        $page = $this->get(route('admin.orders.show', $order))->assertOk();
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        // ORD-04 stepper: payment is the current step; ongkir comes first, so no "Tandai Lunas" yet; later steps are inert.
        $page->assertSee('data-order-v2', false)
            ->assertSeeInOrder(['data-stepper', 'data-step="pembayaran" data-state="current"', 'id="pembayaran"', 'Isi ongkir dan metode pembayarannya dulu', 'data-step-row="persiapan"', 'id="link"'], false)
            ->assertSee('Salin Link')->assertSee('Pesan untuk grup staf')
            ->assertDontSee('Tandai Lunas')->assertDontSee('Konfirmasi packing')->assertDontSee('Sudah diserahkan ke kurir')
            ->assertDontSee('Dikonfirmasi dari')->assertDontSee('Mulai siapkan')
            ->assertSee(route('admin.orders.show', $order), false)
            ->assertDontSee('/tugas-pesanan/', false)
            ->assertDontSee('Keuangan · Super Admin');
    }

    public function test_the_create_form_has_two_steps_and_reopens_on_the_step_that_holds_the_first_error(): void
    {
        // Card #211: step 1 is product and customer, step 2 the recipient data; still one form with one POST.
        $create = '/admin/orders/create';
        $page = $this->actingAs($this->staff)->get($create)->assertOk()
            ->assertSee('data-step-initial="1"', false)
            ->assertSeeInOrder([
                'data-step-panel="1"', 'Langkah 1 dari 2', 'Produk dan pelanggan', '1. Produk', 'id="product-search"', '2. Pelanggan', 'id="customer-search"', 'Lewati saja',
                'data-step-next-status', 'data-step-next', 'Selanjutnya</button>',
                'data-step-panel="2"', 'Langkah 2 dari 2', 'Data penerima', 'data-step-summary hidden', 'name="fill_customer" value="1"', 'name="fill_customer" value="0"',
                'data-link-hint', 'name="customer_name"', 'name="customer_phone"', 'name="fulfillment"', 'name="address"', 'name="wilayah_kode"', 'name="packaging"', 'name="customer_note"',
                'Opsi lanjutan', 'name="source"', 'Buat pesanan</button>', 'data-step-back', 'Kembali</button>',
            ], false);
        $html = $page->getContent();
        // Without the script nothing is hidden: the server never hides a step, and the moving controls start hidden.
        $this->assertSame(2, preg_match_all('/<div class="space-y-4 group-data-\[step=[12]\]\/steps:hidden" data-step-panel="[12]">/', $html));
        $this->assertSame(1, preg_match('/<div class="hidden pt-2 group-data-\[step\]\/steps:block">\s*<p id="step-next-status"/', $html));
        $this->assertSame(1, preg_match('/<button type="button" data-step-back class="hidden [^"]*group-data-\[step\]\/steps:inline-flex/', $html));
        $this->assertSame(1, preg_match_all('/<form [^>]*data-order-create/', $html), 'one form');
        $this->assertSame(1, preg_match_all('/<button type="submit"/', substr($html, strpos($html, 'data-order-create'), strpos($html, '</form>') - strpos($html, 'data-order-create'))), 'one submit button');
        // Both step headings can take focus, and "Selanjutnya" is described by the line that says why it did not move.
        $this->assertSame(2, preg_match_all('/<h2 id="step-[12]-title" tabindex="-1" data-step-heading/', $html));
        $page->assertSee('data-step-next aria-describedby="step-next-status"', false)->assertSee('role="radiogroup" aria-labelledby="step-2-title"', false);

        $reopen = function (array $payload) use ($create) {
            $this->from($create)->post('/admin/orders', $payload)->assertRedirect($create);

            return $this->get($create)->assertOk();
        };
        $kept = ['name="items[0][variant_id]" value="'.$this->alpha->id.'"', 'name="items[0][quantity]" value="2"', 'name="customer_name" value="Siti Sintetis"', 'value="081234567890"'];

        // A mistake in the recipient data: step 2 opens, the message is on the page, and both steps keep what was typed.
        $page = $reopen($this->orderPayload(['fill_customer' => '1'] + $this->recipient('intercity', ['address' => ''])));
        $page->assertSee('data-step-initial="2"', false)->assertSee('Periksa kembali:')->assertSeeInOrder($kept, false);
        $this->assertSame(1, preg_match('/name="address"[^>]*><\/textarea>\s*<\/div>\s*<p class="mt-1 text-sm text-red-700">/', $page->getContent()), 'the address error sits under its field');
        $this->assertDoesNotMatchRegularExpression('/data-fill-fields\s+hidden/', $page->getContent(), '"Isi sekarang" stays open');

        // A mistake in the products: step 1 opens, also when the recipient data is wrong too.
        $page = $reopen(['items' => [['variant_id' => $this->alpha->id, 'quantity' => 150]], 'fill_customer' => '1'] + $this->recipient('intercity', ['address' => '']));
        $page->assertSee('data-step-initial="1"', false)->assertSee('Jumlah maksimal 99.')->assertSee('name="customer_name" value="Siti Sintetis"', false);
        $reopen(['fill_customer' => '1'] + $this->recipient('pickup'))->assertSee('data-step-initial="1"', false)->assertSee('Pilih minimal satu produk.')
            ->assertSee('name="customer_name" value="Siti Sintetis"', false);
        // "Customer isi via link" asks nothing of step 2, so only a product mistake can come back.
        $page = $reopen(['fill_customer' => '0'])->assertSee('data-step-initial="1"', false);
        $this->assertMatchesRegularExpression('/data-fill-fields\s+hidden/', $page->getContent());
        $this->assertSame(0, OnlineOrder::count());
    }

    public function test_repeat_customer_and_saved_address_are_chosen_explicitly_and_the_link_mode_waits_for_the_customer(): void
    {
        $customer = Customer::create(['name' => 'Budi Langganan', 'phone' => '6285200000000', 'created_by' => $this->owner->id]);
        $address = CustomerAddress::forceCreate(['customer_id' => $customer->id, 'label' => 'Rumah', 'type' => 'intercity', 'address' => 'Jl. Makassar 10',
            'postcode' => '90111', 'confirmed_by' => $this->owner->id]);

        $search = $this->actingAs($this->staff)->getJson('/admin/orders/customer-search?q=0852 0000 0000')->assertOk()->json('items');
        $this->assertSame([['id' => $customer->id, 'name' => 'Budi Langganan', 'phone' => '085200000000', 'addresses' => [
            ['id' => $address->id, 'label' => 'Rumah', 'type' => 'intercity', 'address' => 'Jl. Makassar 10', 'postcode' => '90111', 'area' => null, 'location_url' => null]]]], $search);
        $this->assertSame([], $this->getJson('/admin/orders/customer-search?q=ab')->json('items'), 'Short terms return nothing');

        $this->post('/admin/orders', $this->orderPayload(['customer_id' => $customer->id, 'customer_address_id' => $address->id, 'fill_customer' => '0']));
        $order = OnlineOrder::sole();
        $this->assertSame(['awaiting_customer', $customer->id, $address->id, 'intercity', 'Jl. Makassar 10', '90111'],
            [$order->lifecycle, $order->customer_id, $order->customer_address_id, $order->fulfillment, $order->address, $order->postcode]);
        // ORD-03 "Link Pesanan": copy link, copy message, native share; WhatsApp is not required.
        $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('Link Pesanan')->assertSee('Customer mengisi data lewat link ini')
            ->assertSee('Salin Link')->assertSee('Salin Pesan')->assertSee('data-share="#invite-message"', false)->assertDontSee('Kirim via WhatsApp');

        $stranger = CustomerAddress::forceCreate(['customer_id' => Customer::create(['name' => 'Lain', 'phone' => '6281111111111', 'created_by' => $this->owner->id])->id,
            'label' => 'X', 'type' => 'local', 'address' => 'Jl. Lain', 'confirmed_by' => $this->owner->id]);
        $this->post('/admin/orders', $this->orderPayload(['customer_id' => $customer->id, 'customer_address_id' => $stranger->id]))
            ->assertSessionHasErrors('customer_address_id');
        $this->assertSame(1, OnlineOrder::count());
    }

    public function test_payment_packing_courier_handover_and_delivery_through_the_pages(): void
    {
        config(['orders.majoo_cashier' => true]); // the Majoo cashier flow (before the move to Qammaris POS)
        $order = $this->activeOrder('local_delivery');
        $this->actingAs($this->staff);

        $this->post(route('admin.orders.v2.payments', $order), ['revision' => $order->revision, 'amount' => '400.000', 'payment_method' => 'qris', 'confirmation_source' => 'majoo', 'recorded_in_majoo' => '1'])
            ->assertRedirect(route('admin.orders.show', $order).'#pembayaran')->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame(['paid', true], [$order->payment_status, $order->recorded_in_majoo]);

        // A second tap with the old revision is a conflict, not a second payment.
        $this->post(route('admin.orders.v2.payments', $order), ['revision' => 1, 'amount' => '400000', 'payment_method' => 'qris', 'recorded_in_majoo' => '1', 'confirmation_source' => 'majoo'])
            ->assertSessionHas('order_notice.type', 'conflict');
        $this->assertSame(1, OnlineOrderPayment::count());
        $this->get(route('admin.orders.show', $order))->assertSee('Lunas Rp 400.000 · QRIS · Majoo')->assertSee('data-step="persiapan" data-state="current"', false)
            ->assertSee('Konfirmasi packing')->assertDontSee('Tandai Lunas');

        [$alpha, $beta] = $order->items->pluck('line_id')->all();
        $this->post(route('admin.orders.v2.pack', $order), ['revision' => $order->revision, '_section' => 'packing', 'packed' => [$alpha => 1, $beta => 1]])
            ->assertSessionHas('order_notice', fn ($notice) => $notice['section'] === 'packing' && $notice['type'] === 'error')
            ->assertSessionHasErrors('packed_items.0.quantity');
        $this->followingRedirects()->post(route('admin.orders.v2.pack', $order), ['revision' => $order->revision, '_section' => 'packing', 'packed' => [$alpha => 1, $beta => 1]])
            ->assertSee('Jumlah packing harus sama persis')->assertSee('Harus 2 sesuai pesanan');
        $this->post(route('admin.orders.v2.pack', $order->refresh()), ['revision' => $order->revision, 'packed' => [$alpha => 2, $beta => 1]])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('packed', $order->refresh()->preparation_status);

        $this->post(route('admin.orders.v2.courier', $order), ['revision' => $order->revision, 'provider' => 'maxim', 'status' => 'requested', 'reference' => 'MX-1']);
        $this->post(route('admin.orders.v2.handover', $order->refresh()), ['revision' => $order->revision, 'handed_to' => 'courier']);
        $order->refresh();
        $this->assertSame(['handed_over', 'completed'], [$order->handover_status, $order->lifecycle], 'Paid + handed over completes');
        $this->post(route('admin.orders.v2.delivery', $order), ['revision' => $order->revision]);
        $this->assertSame('delivered', $order->refresh()->delivery_status);
        $this->get(route('admin.orders.show', $order))->assertSee('Diterima customer')->assertSee('menyerahkan pesanan');
    }

    public function test_jnt_steps_issue_and_keep_through_the_pages(): void
    {
        $order = $this->activeOrder('intercity');
        $this->actingAs($this->staff);
        // Unpaid: J&T work is refused on the server; keep (D9) still holds stock without payment.
        $this->post(route('admin.orders.v2.jnt', $order), ['revision' => $order->revision, 'tracking_number' => 'JX-77'])
            ->assertSessionHas('order_notice', fn ($notice) => $notice['type'] === 'error' && str_contains($notice['message'], 'belum lunas'));
        $this->post(route('admin.orders.v2.keep', [$order->refresh(), 'start']), ['revision' => $order->revision, 'hours' => 12]);
        $this->post(route('admin.orders.v2.keep', [$order->refresh(), 'stock']), ['revision' => $order->revision]);
        $order->refresh();
        $this->assertSame([null, 'active'], [$order->tracking_number, $order->keep_status]);
        $this->assertNotNull($order->keep_stock_confirmed_at);
        $this->get(route('admin.orders.show', $order))->assertSee('Stok sudah dipisahkan')->assertSee('Keep sampai');

        $this->post(route('admin.orders.v2.issues', $order), ['type' => 'stock_problem', 'note' => 'Beta tinggal 0', 'line_id' => $order->items->last()->line_id, 'reported_quantity' => 0])
            ->assertSessionHas('order_notice.type', 'success');
        $issue = $order->issues()->sole();
        // An open issue becomes the current step: "Ada masalah" is first and open.
        $this->get(route('admin.orders.show', $order))->assertSee('1 kendala')->assertSeeInOrder(['id="kendala"', '1 kendala terbuka', 'id="pembayaran"'], false);
        $this->post(route('admin.orders.v2.issues.resolve', [$order, $issue->public_id]), ['note' => 'Diganti varian']);
        $this->assertSame('resolved', $issue->fresh()->status);

        $packed = fn () => $this->post(route('admin.orders.v2.pack', $order->refresh()), ['revision' => $order->revision, 'packed' => $order->items->mapWithKeys(fn ($item) => [$item->line_id => $item->quantity])->all()]);
        $packed()->assertSessionHas('order_notice.type', 'error');
        $this->assertSame(['not_started', 'active'], [$order->refresh()->preparation_status, $order->keep_status], 'A keep never allows packing before payment');

        $order = $this->payInFull($order, $this->staff);
        $this->assertSame('converted', $order->keep_status, 'Payment turns the keep into a normal order');
        $packed()->assertSessionHas('order_notice.type', 'success');
        $this->post(route('admin.orders.v2.jnt', $order->refresh()), ['revision' => $order->revision, 'status' => 'picked_up']);
        $order->refresh();
        $this->assertSame(['picked_up', 'handed_over', 'jnt'], [$order->jnt_status, $order->handover_status, $order->handed_to]);
    }

    public function test_staff_use_the_refund_panel_and_super_admin_approves_old_pending_prices(): void
    {
        $order = $this->activeOrder('pickup');
        $this->actingAs($this->staff)->post(route('admin.orders.v2.payments', $order), ['revision' => $order->revision, 'amount' => '400000', 'payment_method' => 'transfer', 'recorded_in_majoo' => '1', 'confirmation_source' => 'proof_in_chat']);
        $order->refresh();

        // ORD-27 (Owner 2026-11-17): Staff Order may decide, record, reverse and reconcile refunds too.
        $this->assertTrue($this->staff->can('orders.refund'));
        $this->get(route('admin.orders.show', $order))->assertSee('Refund dan rekonsiliasi');
        // ADM-01: the staff discount applies at once; deciding (older pending ones) stays Super Admin only.
        $this->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->revision, 'direction' => 'discount', 'amount' => '20.000', 'reason' => 'Diskon member'])
            ->assertSessionHas('order_notice.type', 'success');
        $adjustment = $order->adjustments()->sole();
        $order->refresh();
        $this->assertSame(['approved', '380000.00'], [$adjustment->status, $order->customerTotal()]);
        $this->post(route('admin.orders.v2.adjustments.decide', [$order, $adjustment->id, 'approve']), ['revision' => $order->revision])->assertForbidden();
        $this->get(route('admin.orders.show', $order))->assertSee('Diterapkan')->assertDontSee('Menunggu persetujuan Super Admin')->assertDontSee('Keuangan · Super Admin');

        $this->actingAs($this->owner);
        $page = $this->get(route('admin.orders.show', $order))->assertSee('Refund dan rekonsiliasi')->assertSee('Lebih bayar');

        // WEB-03: no refund decision while the order is being prepared; once cancelled, the cancel sets it.
        $this->post(route('admin.orders.money.refund-decision', $order), ['revision' => $order->revision, 'refund_due' => '20.000', 'reason' => 'Kembalikan selisih diskon'])
            ->assertSessionHas('order_notice.type', 'error');
        $this->assertNull($order->refresh()->refund_due_amount);
        $this->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->revision, 'reason' => 'Customer batal pesan', 'refund_due' => '20.000'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->post(route('admin.orders.money.refunds', $order->refresh()), ['revision' => $order->revision, 'amount' => '20000', 'refund_method' => 'transfer', 'reference' => 'TRF-9']);
        $order->refresh();
        $this->assertSame(['refunded', 'refunded'], [$order->refund_status, $order->payment_status]);

        $refund = OnlineOrderPayment::where('type', 'refund')->sole();
        $this->post(route('admin.orders.money.reverse', [$order, $refund->id]), ['revision' => $order->revision, 'reason' => 'Transfer gagal']);
        $this->assertSame('pending', $order->refresh()->refund_status);
        $this->assertSame(1, OnlineOrderPayment::where('basis', 'reversal')->where('reverses_id', $refund->id)->count());
        $this->get(route('admin.orders.show', $order))->assertSee('Pembatalan entri')->assertSee('Sisa refund');
    }

    public function test_customer_change_request_is_reviewed_and_legacy_paths_refuse_v2_orders(): void
    {
        $order = $this->payInFull($this->activeOrder('local_delivery'), $this->staff);
        $this->actingAs($this->staff)->post(route('admin.orders.v2.preparation', $order), ['revision' => $order->revision]);
        $token = $order->refresh()->customer_token_encrypted;

        $this->get(route('orders.customer.show', $token))->assertOk()->assertSee('Ajukan perubahan');
        $this->post(route('orders.customer.submit', $token), $this->recipient('local_delivery', ['address' => 'Jl. Baru 77, pagar hitam']))
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Permintaan perubahan terkirim'));
        $this->assertSame('Jl. Contoh 1', $order->refresh()->address);
        $this->get(route('orders.customer.show', $token))->assertSee('sedang ditinjau toko');

        $change = $order->changeRequests()->sole();
        $this->get(route('admin.orders.show', $order))->assertSee('Permintaan perubahan')->assertSee('Jl. Baru 77, pagar hitam');
        $this->post(route('admin.orders.v2.change-requests.decide', [$order, $change->id, 'approve']), ['revision' => $order->revision]);
        $this->assertSame('Jl. Baru 77, pagar hitam', $order->refresh()->address);

        // ORD-01 endpoints never act on a V2 order.
        $this->patch(route('admin.orders.update', $order), $this->recipient('pickup') + ['revision' => $order->revision, 'courier_booked_by' => 'admin'])
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'alur status baru'));
        $this->patch(route('admin.orders.advance', $order), ['from' => $order->stage, 'to' => 'paid', 'payment_method' => 'qris'])->assertSessionHas('error');
        $this->get(route('orders.staff.show', $order->staff_token_encrypted))->assertNotFound();
        $this->assertSame('local_delivery', $order->refresh()->fulfillment);
    }

    public function test_customer_confirms_receipt_of_a_v2_delivery_and_the_legacy_page_offers_reconciliation(): void
    {
        $order = $this->payInFull($this->activeOrder('local_delivery'), $this->staff);
        $this->actingAs($this->staff);
        $this->post(route('admin.orders.v2.pack', $order), ['revision' => $order->revision, 'packed' => $order->items->mapWithKeys(fn ($item) => [$item->line_id => $item->quantity])->all()]);
        $this->post(route('admin.orders.v2.handover', $order->refresh()), ['revision' => $order->revision, 'handed_to' => 'courier']);
        $token = $order->refresh()->customer_token_encrypted;
        auth()->logout();

        $this->get(route('orders.customer.show', $token))->assertSee('Pesanan sudah saya terima');
        $this->post(route('orders.customer.received', $token))->assertSessionHas('success');
        $order->refresh();
        $this->assertSame(['delivered', 'customer'], [$order->delivery_status, $order->delivery_confirmed_by]);
        $this->assertSame('customer', $order->events()->reorder('id', 'desc')->value('actor_type'));
        $this->get(route('orders.customer.show', $token))->assertDontSee('Pesanan sudah saya terima');

        config(['orders.v2_enabled' => false]);
        $legacy = $this->activeOrder('pickup');
        $legacy = app(OnlineOrderWorkflow::class)->advance($legacy, 'details_received', 'paid', 'admin', $this->owner, extra: ['payment_method' => 'transfer']);
        app(OnlineOrderWorkflow::class)->cancel($legacy, 'Customer batal', $this->owner);
        $this->actingAs($this->owner)->get(route('admin.orders.show', $legacy))->assertSee('Perlu rekonsiliasi')->assertSee('Simpan rekonsiliasi');
        $this->actingAs($this->staff)->get(route('admin.orders.show', $legacy))->assertSee('Simpan rekonsiliasi');
        $this->actingAs($this->owner)->get('/admin/orders?status=reconcile')->assertSee($legacy->code)->assertSee('Rekonsiliasi');
    }

    public function test_page_scripts_set_the_pin_through_the_visible_field(): void
    {
        // PR #224: order-pin-card.js moves `name="location_url"` to a hidden field it keeps in step with the visible one.
        // A script that writes the hidden field (a saved address's pin in Buat pesanan) is overwritten and the pin lost;
        // one that reads the visible field (the instant quote in Ubah pesanan) may get a place name instead of a point.
        $create = File::get(resource_path('views/admin/orders/create.blade.php'));
        $this->assertStringNotContainsString("setField('location_url'", $create);
        $this->assertStringNotContainsString("querySelector('[name=\"location_url\"]')", $create);
        $this->assertStringContainsString("form.querySelector('#new-order-location-url')", $create);
        $edit = File::get(resource_path('views/admin/orders/v2/edit.blade.php'));
        $this->assertStringContainsString("form.querySelector('[data-pin-value]') ?? form.querySelector('#change-location-url')", $edit);
        // A picked place or a drag fires no `input`: the price is dropped on any new point the card shows.
        $this->assertStringContainsString("querySelector('[data-pin-field]')?.addEventListener('pin:shown', dropQuote)", $edit);
        // "Batal" on a saved address: no script talks to the hidden field; the card follows the form reset itself.
        $this->assertStringNotContainsString('[name="location_url"]', File::get(resource_path('views/admin/customers/show.blade.php')));
        $this->assertStringContainsString("input.form?.addEventListener('reset'", File::get(resource_path('js/order-pin-card.js')));
    }

    public function test_no_admin_form_field_is_named_method(): void
    {
        // A field called "method" shadows form.method in the browser and broke the submit guard (found in ORD-02d browser checks).
        $offenders = collect(File::allFiles(resource_path('views/admin')))
            ->filter(fn ($file) => preg_match('/name="method"/', $file->getContents()))->map->getRelativePathname()->values()->all();
        $this->assertSame([], $offenders);
    }

    private function activeOrder(string $fulfillment): OnlineOrder
    {
        $this->actingAs($this->owner)->post('/admin/orders', $this->orderPayload(['fill_customer' => '1'] + $this->recipient($fulfillment)));

        return OnlineOrder::latest('id')->first()->load('items');
    }

    private function orderPayload(array $extra = []): array
    {
        return ['items' => [['variant_id' => $this->alpha->id, 'quantity' => 2], ['variant_id' => $this->beta->id, 'quantity' => 1]],
            'submission_token' => (string) Str::uuid()] + $extra;
    }

    private function recipient(string $fulfillment, array $override = []): array
    {
        return array_merge([
            'customer_name' => 'Siti Sintetis', 'customer_phone' => '081234567890', 'fulfillment' => $fulfillment,
            'address' => $fulfillment === 'pickup' ? '' : ($fulfillment === 'intercity' ? 'Jl. Contoh 1 No. 5, Makassar' : 'Jl. Contoh 1'),
            'wilayah_kode' => $fulfillment === 'intercity' ? self::KARUWISI : '', 'packaging' => 'no_paperbag', 'customer_note' => '',
        ], $override);
    }
}
