<?php

namespace Tests\Feature;

use App\Actions\Orders\MemberRedemptions;
use App\Http\Middleware\ActAsWebsiteOwner;
use App\Http\Middleware\AuthenticateOrderApi;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderEvent;
use App\Models\User;
use App\Support\OwnerApi\OwnerApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\CallsOwnerApi;
use Tests\Concerns\SeedsWilayah;
use Tests\TestCase;

/** OWNER-API-01: the Owner's own assistant works on online orders through the same operations as the admin pages. */
class OwnerApiOrderTest extends TestCase
{
    use BuildsV2Orders, CallsOwnerApi, RefreshDatabase, SeedsWilayah;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->enableOwnerApi();
        config(['orders.simple_ux' => true]);
    }

    public function test_only_a_registered_app_owner_with_a_valid_signature_gets_in(): void
    {
        $order = $this->v2Order();
        $this->ownerApi('GET', '/orders')->assertOk()->assertHeader('X-Qammaris-Api-Version', '1')->assertHeader('Cache-Control', 'no-store, private');

        $this->assertApiError($this->ownerApi('GET', '/orders', actor: '665f0c2a9b1e4a0012ab9999'), 403, 'action_not_allowed');
        $this->assertApiError($this->orderApi('GET', '/'.OwnerApi::PATH.'/orders'), 403, 'action_not_allowed');
        $this->assertApiError($this->orderApi('GET', '/'.OwnerApi::PATH.'/orders?actor='.self::APP_OWNER, secret: 'another-secret'), 401, 'invalid_signature');
        $this->assertApiError($this->orderApi('GET', '/'.OwnerApi::PATH.'/orders?actor[]='.self::APP_OWNER), 403, 'action_not_allowed');
        // A signature for one actor is not worth anything for another.
        $this->get('/'.OwnerApi::PATH.'/orders?actor='.self::APP_OWNER)->assertStatus(401);
        // An address that does not exist speaks this API's words, also before anyone is known.
        $this->assertApiError($this->ownerApi('GET', '/tidak-ada'), 404, 'not_found');
        foreach (['adjustments/99999999999999999999/approve', 'change-requests/99999999999999999999/approve'] as $path) {
            $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/{$path}", ['revision' => $order->revision]), 404, 'not_found');
        }
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/money/ledger/99999999999999999999/reverse", ['revision' => $order->revision]), 404, 'not_found');

        User::query()->update(['is_active' => false]);
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/preparation", ['revision' => $order->revision]), 503, 'unavailable');
        config(['orders_api.enabled' => false]);
        $this->assertApiError($this->ownerApi('GET', '/orders'), 503, 'unavailable');
    }

    public function test_every_order_change_of_the_admin_pages_reaches_both_doors(): void
    {
        $changes = fn (string $prefix) => collect(Route::getRoutes()->getRoutesByName())
            ->filter(fn (RoutingRoute $route, string $name) => Str::startsWith($name, [$prefix.'orders.v2.', $prefix.'orders.money.']) && $route->methods()[0] !== 'GET')
            ->map(fn (RoutingRoute $route) => [$route->methods(), $route->getActionMethod(), array_values(preg_grep('/^(can|throttle):/', $route->gatherMiddleware()) ?: [])])
            ->mapWithKeys(fn (array $route, string $name) => [Str::after($name, $prefix) => $route]);
        $admin = $changes('admin.')->map(fn (array $route) => [$route[0], $route[1], array_values(array_diff($route[2], ['can:orders.manage']))]);

        // Asking for prices is one call for the assistant (orders/{order}/shipping-quotes).
        $this->assertEquals($admin->except(['orders.v2.shipping.quotes', 'orders.v2.change.quotes'])->sortKeys()->all(), $changes('integrations.owner.')->sortKeys()->all());
        $this->assertGreaterThan(35, $changes('integrations.owner.')->count());
    }

    /** The door counts its own requests; a limit of the admin pages is per person and would lock the Owner out of them. */
    public function test_every_owner_route_is_signed_first_and_leaves_the_admin_limits_alone(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route) => Str::startsWith($route->uri(), OwnerApi::PATH));
        $this->assertGreaterThan(60, $routes->count());
        foreach ($routes as $route) {
            $middleware = app('router')->gatherRouteMiddleware($route);
            $this->assertSame([AuthenticateOrderApi::class, ActAsWebsiteOwner::class], array_slice($middleware, 0, 2), $route->uri());
            $this->assertEmpty(preg_grep('/throttle/i', $middleware), $route->uri());
        }
    }

    public function test_the_admin_pages_never_answer_with_owner_data(): void
    {
        $order = $this->v2Order('pickup');

        $this->actingAs($this->orderOwner)->post(route('admin.orders.v2.payments', $order), ['revision' => $order->revision, 'amount' => '400000', 'payment_method' => 'transfer'], ['Accept' => 'application/json'])
            ->assertRedirect(route('admin.orders.show', $order).'#pembayaran');
        $this->assertNull($order->events()->where('kind', 'payment_recorded')->value('source'));
    }

    public function test_the_list_and_one_order_show_what_the_owner_sees_in_admin(): void
    {
        $order = $this->paidV2Order('local_delivery', ['customer_note' => 'Titip satpam']);
        $other = $this->v2Order('pickup', ['customer_name' => 'E2E Budi', 'customer_phone' => '081299998888']);
        $order->forceFill(['staff_note' => 'Bubble wrap', 'location_url' => 'https://www.google.com/maps?q=-0.900000,119.870000'])->saveQuietly();

        $list = $this->ownerApi('GET', '/orders')->assertOk()->json();
        $this->assertSame([$other->code, $order->code], array_column($list['orders'], 'number'));
        $this->assertSame(['name' => 'E2E Siti Rahma', 'phone' => '081234567890'], $list['orders'][1]['buyer']);
        $this->assertSame([2, 1, 1], [$list['total'], $list['page'], $list['pages']]);
        $this->assertSame(0, $list['waiting']['issues']);
        $this->ownerApi('GET', '/orders?search=budi')->assertOk()->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.number', $other->code);
        $this->ownerApi('GET', '/orders?status=completed')->assertOk()->assertJsonCount(0, 'orders');
        $this->assertApiError($this->ownerApi('GET', '/orders?status=ngawur'), 422, 'validation_failed');

        foreach ([$order->id, $order->code, strtolower($order->code), $order->public_id] as $name) {
            $this->ownerApi('GET', '/orders/'.$name)->assertOk()->assertJsonPath('order.number', $order->code);
        }
        $detail = $this->ownerApi('GET', '/orders/'.$order->code)->json('order');
        $this->assertSame('Jl. Sintetis 1', $detail['recipient']['address']);
        $this->assertSame('https://www.google.com/maps?q=-0.900000,119.870000', $detail['recipient']['maps_link']);
        $this->assertSame([400000, 400000, 0, 0], [$detail['money']['total'], $detail['money']['received'], $detail['money']['remaining'], $detail['money']['overpaid']]);
        $this->assertSame(['Bubble wrap', 'Titip satpam', 'Siapkan pesanan'], [$detail['staff_note'], $detail['fulfillment']['note'], $detail['status']['step']]);
        $this->assertSame('payment', $detail['money']['entries'][0]['kind']);
        $this->assertSame('membuat pesanan', $detail['history'][0]['what']);
        $this->assertSame(['staff_group'], array_keys($detail['messages']));
        $this->assertStringContainsString($order->code, $detail['messages']['staff_group']['text']);
        $this->assertStringStartsWith(url('/pesanan/'), $detail['links']['customer_link']);
        $this->assertArrayNotHasKey('recipient', $detail['fulfillment']);

        // Unlike the App contract, the Owner still sees who it was long after the order closed.
        $order->forceFill(['lifecycle' => 'completed', 'stage' => 'completed', 'closed_at' => now()->subDays(90)])->saveQuietly();
        $this->ownerApi('GET', '/orders/'.$order->code)->assertJsonPath('order.recipient.name', 'E2E Siti Rahma')->assertJsonPath('order.links.customer_link', null);
        $this->assertApiError($this->ownerApi('GET', '/orders/QAM-9999'), 404, 'order_not_found');
    }

    public function test_an_order_is_made_and_worked_to_the_end_under_the_owners_name(): void
    {
        $this->v2Order();
        [$alpha, $beta] = array_keys($this->orderLines);
        $token = (string) Str::uuid();
        $body = [
            'items' => [['variant_id' => $alpha, 'quantity' => 1], ['variant_id' => $beta, 'quantity' => 2]], 'fill_customer' => true, 'submission_token' => $token,
            'customer_name' => 'E2E Rina', 'customer_phone' => '0812 7777 6666', 'fulfillment' => 'local_delivery', 'address' => 'Jl. Anggrek 5', 'packaging' => 'no_paperbag', 'source' => 'instagram',
        ];
        $this->assertObjectHasProperty('submission_token', $this->assertApiError($this->ownerApi('POST', '/orders', Arr::except($body, 'submission_token')), 422, 'validation_failed')->error->details->fields);
        $made = $this->ownerApi('POST', '/orders', $body)->assertCreated()->json();
        $order = OnlineOrder::query()->where('code', $made['order']['number'])->firstOrFail();
        $this->assertSame([$this->orderOwner->id, 'instagram', '081277776666'], [$order->created_by, $order->source, $order->customer_phone]);
        $this->assertSame(['payment', 'staff_group'], array_keys($made['messages']));
        // The same order asked again (another key, a new conversation turn) is not made twice.
        $this->ownerApi('POST', '/orders', $body)->assertOk()->assertJsonPath('order.number', $order->code);
        $this->assertSame(2, OnlineOrder::query()->count());

        $act = function (string $path, array $data = []) use ($order): array {
            $response = $this->ownerApi('POST', "/orders/{$order->code}{$path}", $data + ['revision' => $order->fresh()->revision]);
            $this->assertSame(200, $response->status(), $path.' '.$response->getContent());

            return $response->json();
        };
        $act('/v2/shipping', ['shipping_fee' => '15.000', 'shipping_payer' => 'added_to_transfer']);
        $paid = $act('/v2/payments', ['amount' => 365000, 'payment_method' => 'transfer']);
        $this->assertSame(['Pembayaran dicatat.', 'Lunas', 0], [$paid['message'], $paid['order']['status']['payment'], $paid['order']['money']['remaining']]);
        $act('/v2/preparation');
        $act('/v2/pack', ['packed' => $order->items()->pluck('quantity', 'line_id')->all()]);
        $act('/v2/courier', ['provider' => 'maxim', 'status' => 'requested', 'cost_amount' => 12000, 'cost_payer' => 'owner']);
        $act('/v2/handover', ['handed_to' => 'courier']);
        $done = $act('/v2/delivery');
        $this->assertSame('completed', $done['order']['lifecycle']);
        // The App contract speaks UTC; here every time is the one of the store.
        $this->assertStringEndsWith('+08:00', $done['order']['created_at']);
        $this->assertSame($done['order']['history'][0]['at'], $done['order']['created_at']);
        $this->assertStringEndsWith('+08:00', $done['order']['fulfillment']['delivery']['delivered_at']);
        // Money returned afterwards does not turn into something the buyer owes.
        $act('/money/refund-decision', ['refund_due' => 20000, 'reason' => 'Tutup botol retak']);
        $refunded = $act('/money/refunds', ['amount' => 20000, 'refund_method' => 'transfer']);
        $this->assertSame([20000, 0], [$refunded['order']['money']['refunded'], $refunded['order']['money']['remaining']]);

        $history = $order->events()->get();
        $this->assertSame(['claude'], $history->pluck('source')->unique()->values()->all());
        $this->assertSame($this->orderOwner->name.' (lewat Claude)', $done['order']['history'][0]['by']);
        // Staff read the same mark in the admin history.
        $this->actingAs($this->orderOwner)->get(route('admin.orders.show', $order))->assertOk()->assertSee('(lewat Claude)');
    }

    public function test_a_change_is_made_once_and_a_refusal_changes_nothing(): void
    {
        $order = $this->v2Order('pickup');
        $body = ['revision' => $order->revision, 'amount' => '150000', 'payment_method' => 'transfer'];
        $key = ['Idempotency-Key' => 'claude-retry-0000000001', 'X-Request-Id' => 'mcp-42'];
        $first = $this->ownerApi('POST', "/orders/{$order->code}/v2/payments", $body, $key)->assertOk();
        $again = $this->ownerApi('POST', "/orders/{$order->code}/v2/payments", $body, $key)->assertOk()->assertHeader('X-Qammaris-Idempotent-Replay', 'true');
        $this->assertSame($first->getContent(), $again->getContent());
        $this->assertSame(1, $order->payments()->count());
        $this->assertSame('mcp-42', $order->events()->where('kind', 'payment_recorded')->value('request_id'));
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/payments", ['amount' => '1'] + $body, $key), 409, 'idempotency_key_reused');

        // Decided on an order that has changed since it was read.
        $conflict = $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/payments", $body), 409, 'revision_conflict');
        $this->assertSame($order->fresh()->revision, $conflict->error->details->current_revision);
        // A form error, a domain refusal and a gate all come back in words.
        $order->refresh();
        $invalid = $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/payments", ['revision' => $order->revision, 'amount' => '5000', 'payment_method' => 'barter']), 422, 'validation_failed');
        $this->assertObjectHasProperty('payment_method', $invalid->error->details->fields);
        $early = $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/handover", ['revision' => $order->revision, 'handed_to' => 'customer']), 409, 'invalid_transition');
        $this->assertNotSame('', $early->error->message);
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/payments", $body, ['Idempotency-Key' => 'pendek']), 400, 'bad_request');
        $this->assertSame([1, $order->revision], [$order->payments()->count(), $order->fresh()->revision]);

        $cancelled = $this->ownerApi('POST', "/orders/{$order->code}/v2/cancel", ['revision' => $order->revision, 'reason' => 'Customer batal beli', 'refund_due' => 150000])->assertOk()->json('order');
        $this->assertSame(['cancelled', 150000, 0], [$cancelled['lifecycle'], $cancelled['money']['refund_decision']['due'], $cancelled['money']['remaining']]);
    }

    public function test_a_failure_halfway_leaves_nothing_behind_and_the_same_key_may_try_again(): void
    {
        $order = $this->v2Order('pickup');
        $broken = true;
        // The payment itself is already written when its history line fails.
        OnlineOrderEvent::creating(function () use (&$broken): void {
            throw_if($broken, new RuntimeException('synthetic'));
        });
        $body = ['revision' => $order->revision, 'amount' => '400000', 'payment_method' => 'transfer'];
        $key = ['Idempotency-Key' => 'claude-halfway-000000001'];
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/payments", $body, $key), 500, 'server_error');
        $this->assertSame([0, $order->revision, 0], [$order->payments()->count(), $order->fresh()->revision, DB::table('integration_idempotency_keys')->count()]);

        $broken = false;
        $this->ownerApi('POST', "/orders/{$order->code}/v2/payments", $body, $key)->assertOk()->assertHeaderMissing('X-Qammaris-Idempotent-Replay');
        $this->assertSame([1, 'paid'], [$order->payments()->count(), $order->fresh()->payment_status]);
    }

    public function test_the_owner_opens_an_issue_while_the_website_leaves_them_to_the_app(): void
    {
        config(['orders_api.website_issues' => false]);
        $order = $this->paidV2Order();
        $issue = ['type' => 'stock_problem', 'note' => 'Botol terakhir retak'];
        $this->actingAs($this->orderOwner)->post(route('admin.orders.v2.issues', $order), $issue)->assertSessionHas('order_notice.type', 'error');
        $this->assertSame(0, $order->issues()->count());

        $this->ownerApi('POST', "/orders/{$order->code}/v2/issues", $issue)->assertOk()->assertJsonPath('message', 'Kendala dicatat.');
        $this->assertSame(['Botol terakhir retak'], $order->issues()->where('status', 'open')->pluck('note')->all());
        // The App reads the order as before: it knows a problem that no App employee opened.
        $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');
    }

    public function test_details_and_changes_name_only_what_changes(): void
    {
        $this->seedWilayah();
        config(['orders.majoo_cashier' => true]);
        $order = $this->v2Order('local_delivery', ['customer_note' => 'Titip satpam']);
        $order->forceFill(['recorded_in_majoo' => true])->saveQuietly();
        $this->ownerApi('POST', "/orders/{$order->code}/v2/shipping", ['revision' => $order->revision, 'shipping_fee' => '15000', 'shipping_payer' => 'added_to_transfer'])->assertOk();

        $details = $this->ownerApi('PATCH', "/orders/{$order->code}/v2/details", ['revision' => $order->fresh()->revision, 'address' => 'Jl. Melati 9'])->assertOk()->json('order');
        $this->assertSame(['Jl. Melati 9', 'E2E Siti Rahma', 15000, 'Titip satpam'], [$details['recipient']['address'], $details['recipient']['name'], $details['shipping']['fee'], $details['fulfillment']['note']]);
        $this->assertSame('Diubah: alamat', $order->events()->where('kind', 'details_updated')->get()->last()->note);
        $this->assertTrue($order->fresh()->recorded_in_majoo);

        // Only the products: the ongkir, who pays it and the address stay.
        $lines = $order->items()->pluck('line_id')->all();
        $changed = $this->ownerApi('POST', "/orders/{$order->code}/v2/ubah", ['revision' => $order->fresh()->revision, 'items' => [['line_id' => $lines[0], 'quantity' => 3]]])->assertOk()->json();
        $this->assertSame([3, 1, 15000, 'added_to_transfer', 465000], [$changed['order']['items'][0]['quantity'], count($changed['order']['items']), $changed['order']['shipping']['fee'], $changed['order']['shipping']['payer'], $changed['order']['money']['total']]);
        $this->assertStringContainsString('465.000', $changed['customer_message']['message']);
        $this->ownerApi('POST', "/orders/{$order->code}/v2/ubah", ['revision' => $order->fresh()->revision])->assertOk()->assertJsonPath('message', 'Tidak ada yang berubah.');

        // Another way of delivering needs its own destination; the old ongkir does not follow it.
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/ubah", ['revision' => $order->fresh()->revision, 'fulfillment' => 'intercity']), 422, 'validation_failed');
        $moved = $this->ownerApi('POST', "/orders/{$order->code}/v2/ubah", ['revision' => $order->fresh()->revision, 'fulfillment' => 'intercity', 'address' => 'Jl. Karuwisi Utara 12, dekat masjid', 'wilayah_kode' => self::KARUWISI])->assertOk()->json('order');
        $this->assertSame([self::KARUWISI, null, 3], [$moved['recipient']['wilayah_kode'], $moved['shipping']['fee'], $moved['items'][0]['quantity']]);

        // The admin form still posts every field: one it leaves out is not filled in for it.
        $this->actingAs($this->orderOwner)->patch(route('admin.orders.v2.details', $order), ['revision' => $order->fresh()->revision, 'staff_note' => 'x'])->assertSessionHasErrors(['customer_name', 'fulfillment']);
    }

    public function test_courier_prices_are_asked_for_the_order_or_for_a_change_and_then_chosen(): void
    {
        config(['orders.shipping_quotes.enabled' => true, 'services.biteship.key' => 'biteship_test.fake', 'services.biteship.base_url' => 'https://api.biteship.com']);
        $sent = [];
        Http::fake(function (HttpRequest $request) use (&$sent) {
            $sent[] = $request->data();

            return Http::response(['success' => true, 'pricing' => [
                ['courier_code' => 'gojek', 'courier_service_code' => 'instant', 'price' => 18000, 'duration' => '1 - 3 hours', 'shipment_duration_range' => '1 - 3', 'shipment_duration_unit' => 'hours'],
            ]]);
        });
        $order = $this->v2Order('local_delivery', ['location_url' => 'https://www.google.com/maps?q=-0.900000,119.870000']);
        $prices = $this->ownerApi('POST', "/orders/{$order->code}/shipping-quotes")->assertOk()->json();
        $this->assertSame(['order', 18000], [$prices['for'], $prices['options'][0]['price']]);
        $chosen = $this->ownerApi('POST', "/orders/{$order->code}/v2/shipping/quote", ['revision' => $order->revision, 'option' => $prices['options'][0]['id']])->assertOk()->json('order');
        $this->assertSame([$prices['options'][0]['charged'], 'added_to_transfer'], [$chosen['shipping']['fee'], $chosen['shipping']['payer']]);

        // For the order as it would be with three of the first product.
        $items = [['line_id' => $order->items()->value('line_id'), 'quantity' => 3]];
        $change = $this->ownerApi('POST', "/orders/{$order->code}/shipping-quotes", ['items' => $items])->assertOk()->json();
        $this->assertSame(['change', 3], [$change['for'], array_sum(array_column(end($sent)['items'], 'quantity'))]);
        $this->ownerApi('POST', "/orders/{$order->code}/v2/ubah", ['revision' => $order->fresh()->revision, 'items' => $items, 'shipping_option' => $change['options'][0]['id']])->assertOk()
            ->assertJsonPath('order.items.0.quantity', 3)->assertJsonPath('order.shipping.fee', $change['options'][0]['charged']);
        // Reading prices never writes to the order.
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/shipping-quotes", ['fulfillment' => 'local_delivery', 'location_url' => 'dekat pasar']), 409, 'invalid_transition');
    }

    /** These reserve first, call another service, then finish; one transaction around all of it would undo the reservation. */
    public function test_couriers_and_points_are_asked_for_outside_a_transaction(): void
    {
        config([
            'orders.shipping_quotes.enabled' => true, 'services.biteship.key' => 'biteship_test.fake', 'services.biteship.base_url' => 'https://api.biteship.com',
            'orders.member_redeem.enabled' => true, 'orders.member_benefits.enabled' => false, 'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $outside = DB::transactionLevel();
        $during = [];
        $used = ['points' => 40, 'points_discount' => 10000, 'vouchers' => [], 'voucher_discount' => 0, 'discount' => 10000, 'balance_after' => 160];
        Http::fake(function (HttpRequest $request) use (&$during, $used) {
            $during[] = DB::transactionLevel();

            return Http::response(match (true) {
                str_ends_with($request->url(), '/members/wallet') => ['data' => ['member' => true, 'name' => 'E2E Siti Rahma', 'tier' => 'gold', 'points' => ['balance' => 200, 'applied' => 0, 'rupiah_per_point' => 250], 'vouchers' => []]],
                $request->method() === 'PUT' => ['data' => $used],
                $request->method() === 'DELETE' => ['data' => ['released' => true, 'balance_after' => 200]],
                default => ['success' => true, 'id' => 'bs_order_1', 'status' => 'confirmed', 'price' => 21000, 'courier' => ['company' => 'gojek', 'type' => 'instant']],
            });
        });

        $order = $this->v2Order('pickup');
        $this->assertSame(200, $this->ownerApi('GET', '/orders/'.$order->code)->json('order.member.wallet.points.balance'));
        $during = [];
        $held = $this->ownerApi('POST', "/orders/{$order->code}/v2/member-redemption", ['revision' => $order->revision, 'points' => 40])->assertOk()->json('order');
        $this->assertSame([390000, 'Poin & voucher member'], [$held['money']['total'], $held['money']['adjustments'][0]['reason']]);
        $this->ownerApi('POST', "/orders/{$order->code}/v2/member-redemption/release", ['revision' => $order->fresh()->revision])->assertOk()->assertJsonPath('order.money.total', 400000);

        $order = $this->paidV2Order('local_delivery', ['location_url' => 'https://www.google.com/maps?q=-0.900000,119.870000']);
        $this->ownerApi('POST', "/orders/{$order->code}/v2/pack", ['revision' => $order->revision, 'packed' => $order->items->pluck('quantity', 'line_id')->all()])->assertOk();
        $booked = $this->ownerApi('POST', "/orders/{$order->code}/v2/biteship", ['revision' => $order->fresh()->revision, 'courier' => 'gojek'])->assertOk()->json('order.shipping.biteship');
        $this->assertSame(['active', 'gojek', 21000], [$booked['state'], $booked['courier'], $booked['price']]);
        // Asked again, it books nothing more.
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/biteship", ['revision' => $order->fresh()->revision, 'courier' => 'gojek']), 409, 'invalid_transition');
        $this->assertSame([$outside], array_values(array_unique($during)));
        Http::assertSentCount(count($during) + 1);
    }

    /** A refusal means nothing happened; no answer from outside does not. */
    public function test_no_answer_from_a_courier_or_the_app_is_told_as_uncertain(): void
    {
        config([
            'orders.shipping_quotes.enabled' => true, 'services.biteship.key' => 'biteship_test.fake', 'services.biteship.base_url' => 'https://api.biteship.com',
            'orders.member_redeem.enabled' => true, 'orders.member_benefits.enabled' => false, 'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $answered = false;
        Http::fake(function () use (&$answered) {
            return $answered ? Http::response(['success' => true, 'id' => 'bs_order_1', 'status' => 'confirmed', 'price' => 21000, 'courier' => ['company' => 'gojek', 'type' => 'instant']]) : Http::response('Gateway Timeout', 504);
        });

        $order = $this->v2Order('pickup');
        $points = $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/member-redemption", ['revision' => $order->revision, 'points' => 40]), 503, 'outcome_unknown');
        $this->assertSame(MemberRedemptions::UNSURE, $points->error->message);
        $this->assertTrue($order->fresh()->member_redemption_pending['unsure']);

        $order = $this->paidV2Order('local_delivery', ['location_url' => 'https://www.google.com/maps?q=-0.900000,119.870000']);
        $this->ownerApi('POST', "/orders/{$order->code}/v2/pack", ['revision' => $order->revision, 'packed' => $order->items->pluck('quantity', 'line_id')->all()])->assertOk();
        $book = fn (array $more = []) => $this->ownerApi('POST', "/orders/{$order->code}/v2/biteship", ['revision' => $order->fresh()->revision, 'courier' => 'gojek'] + $more);
        $this->assertStringStartsWith('Hasil pemesanan belum pasti: ', $this->assertApiError($book(), 503, 'outcome_unknown')->error->message);
        $this->assertSame('unsure', $order->fresh()->courier_booking['state']);
        // Booked again only by someone who looked in Biteship first.
        $this->assertApiError($book(), 422, 'validation_failed');

        $answered = true;
        $book(['checked_biteship' => true])->assertOk()->assertJsonPath('order.shipping.biteship.state', 'active');
        $answered = false;
        $cancelled = $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/biteship/cancel", ['reason' => 'Customer minta besok']), 503, 'outcome_unknown');
        $this->assertStringStartsWith('Pembatalan kurir belum pasti: ', $cancelled->error->message);
        $this->assertSame('active', $order->fresh()->courier_booking['state']);
    }

    public function test_a_jnt_qr_arrives_as_the_image_itself(): void
    {
        Storage::fake('local');
        $this->seedWilayah();
        $order = $this->paidV2Order('intercity', ['wilayah_kode' => self::KARUWISI, 'address' => 'Jl. Karuwisi Utara 12, Makassar']);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $this->ownerApi('POST', "/orders/{$order->code}/v2/jnt/qr?revision=".$order->revision, $png, ['Content-Type' => 'image/png'])->assertOk()->assertJsonPath('message', 'QR J&T disimpan.');
        $this->assertSame($png, Storage::disk('local')->get($order->fresh()->jnt_qr_path));
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/jnt/qr?revision=".$order->fresh()->revision, 'bukan gambar', ['Content-Type' => 'image/png']), 422, 'validation_failed');
        // JSON keeps its small limit; only an image may be large.
        $this->assertApiError($this->ownerApi('POST', "/orders/{$order->code}/v2/cancel", json_encode(['reason' => str_repeat('x', 70000)])), 413, 'payload_too_large');
    }
}
