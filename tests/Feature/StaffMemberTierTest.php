<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/** MEMBER-01 step 3: staff see the tier Qammaris App holds for a number, on Pelanggan and on the order. */
class StaffMemberTierTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    private const MEMBERS = 'api.qammarisapp.test/api/public/v1/members/benefits';

    /** Synthetic number. */
    private const PHONE = '0800 0000 0101';

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        config([
            'orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true,
            'orders.member_benefits.enabled' => true,
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
    }

    public function test_staff_see_the_tier_on_the_customer_page_and_on_the_order(): void
    {
        $this->appAnswers($this->answer('gold'));
        $order = $this->v2Order('local_delivery', ['customer_phone' => self::PHONE]);
        $customer = Customer::create(['name' => 'UJI Member Sintetis', 'phone' => '6280000000101']);

        $this->actingAs($this->staff)->get(route('admin.customers.show', $customer))->assertOk()
            ->assertSeeInOrder(['data-member-tier', 'Member Gold'], false);
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSeeInOrder(['id="pemesan"', 'data-member-tier', 'Member Gold', 'id="detail"'], false);

        // One question for both pages, with the number only; the answer is reused for a few minutes.
        $this->assertSame(1, $this->memberQuestions());
    }

    public function test_no_tier_is_shown_for_a_non_member_a_member_without_a_tier_or_an_app_that_is_down(): void
    {
        $customer = Customer::create(['name' => 'UJI Member Sintetis', 'phone' => '6280000000101']);
        $order = $this->v2Order('local_delivery', ['customer_phone' => self::PHONE]);
        foreach ([
            'not a member' => ['data' => ['member' => false, 'tier' => null, 'free_local_shipping' => ['eligible' => false, 'min_spend' => null]]],
            'program not started' => ['data' => ['member' => true, 'tier' => null, 'free_local_shipping' => ['eligible' => false, 'min_spend' => null]]],
            'app down' => null,
        ] as $case => $answer) {
            Cache::flush();
            $this->appAnswers($answer);
            $this->actingAs($this->staff)->get(route('admin.customers.show', $customer))->assertOk()->assertDontSee('data-member-tier', false);
            $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()->assertDontSee('data-member-tier', false);
            $this->assertGreaterThan(0, $this->memberQuestions(), $case);
        }
    }

    public function test_switched_off_the_app_is_never_asked(): void
    {
        config(['orders.member_benefits.enabled' => false]);
        $this->appAnswers($this->answer('diamond'));
        $customer = Customer::create(['name' => 'UJI Member Sintetis', 'phone' => '6280000000101']);
        $order = $this->v2Order('local_delivery', ['customer_phone' => self::PHONE]);

        $this->actingAs($this->staff)->get(route('admin.customers.show', $customer))->assertOk()->assertDontSee('data-member-tier', false);
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()->assertDontSee('data-member-tier', false);
        $this->assertSame(0, $this->memberQuestions());
    }

    /** @return array{data: array<string, mixed>} */
    private function answer(string $tier): array
    {
        return ['data' => ['member' => true, 'tier' => $tier, 'free_local_shipping' => ['eligible' => $tier !== 'silver', 'min_spend' => $tier === 'diamond' ? 0 : 300000]]];
    }

    /** The App's answer for every member question; null = the App is down. Other App calls of the page get a 503. */
    private function appAnswers(?array $answer): void
    {
        Http::swap(new Factory);
        Http::fake([
            self::MEMBERS => $answer === null ? Http::response('', 503) : Http::response($answer),
            '*' => Http::response('', 503),
        ]);
    }

    private function memberQuestions(): int
    {
        return Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), '/members/benefits')
            && $request->data() === ['phone' => '6280000000101'])->count();
    }
}
