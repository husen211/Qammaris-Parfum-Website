<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Rupiah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/** ADM-04: the step to work on stands out and routine and exception cards are separated. MEMBER-02: no manual "Poin member". */
class AdminOrderPageFlowTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['orders.simple_ux' => true]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
    }

    public function test_only_the_current_step_is_highlighted_and_exceptions_sit_after_a_divider(): void
    {
        $order = $this->v2Order();
        $html = $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-step-current'));
        $this->assertSame(1, substr_count($html, 'Langkah sekarang'));
        $this->assertMatchesRegularExpression('/data-step-row="pembayaran"\s+data-step-current\s*>.*?<details id="pembayaran" class="[^"]*border-\[#C5A059\]/s', $html);
        $this->assertStringNotContainsString('▾', $html);
        $this->assertStringContainsString('data-chevron', $html);
        // Steps, then the divider, then the exception cards.
        $this->assertMatchesRegularExpression('/aria-label="Langkah pesanan".*data-flow-divider.*Ada masalah\?.*id="lanjutan"/s', $html);
        $this->assertStringContainsString('Penyesuaian harga, batalkan pesanan', $html);
        $this->assertStringNotContainsString('poin member', $html);

        // A finished order has no current step.
        $order->forceFill(['lifecycle' => 'completed', 'stage' => 'completed'])->save();
        $this->assertStringNotContainsString('data-step-current', $this->get(route('admin.orders.show', $order))->getContent());
    }

    public function test_a_closed_order_shows_further_options_only_for_adjustments_that_were_made(): void
    {
        $order = $this->v2Order();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->revision, '_section' => 'batal', 'reason' => 'Customer berubah pikiran'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('cancelled', $order->refresh()->lifecycle);
        $this->get(route('admin.orders.show', $order))->assertOk()->assertDontSee('Opsi lanjutan')->assertDontSee('Penyesuaian harga');

        $order->adjustments()->create(['amount' => '-10000.00', 'reason' => 'Botol penyok', 'requested_by' => $this->staff->id, 'status' => 'approved']);
        $this->get(route('admin.orders.show', $order))->assertSee('Opsi lanjutan')->assertSee('Botol penyok')->assertDontSee('Penyesuaian harga, batalkan pesanan');
    }

    public function test_the_paperbag_is_ticked_with_the_products_but_never_sent(): void
    {
        $order = $this->paidV2Order();
        $order->forceFill(['packaging' => 'paperbag'])->save();
        $html = $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()->getContent();
        $form = substr($html, strpos($html, 'data-pack-form'), strpos($html, 'data-pack-submit') - strpos($html, 'data-pack-form'));
        $this->assertSame($order->items->count() + 1, substr_count($form, 'data-pack-line'));
        $this->assertSame($order->items->count(), substr_count($form, 'name="packed['));
        $this->assertMatchesRegularExpression('/data-pack-paperbag>\s*<input type="checkbox" class="[^"]*" data-pack-line>/', $form);

        $order->forceFill(['packaging' => 'no_paperbag'])->save();
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-pack-paperbag', false);
    }

    /**
     * MEMBER-02 (Owner 2026-12-13): the ADM-04 "Poin member" type lowered the total without touching the member's balance
     * in Qammaris App, so the same points could be spent again at the store. It is gone from the form and refused by the
     * server; every adjustment needs a reason. Adjustments already recorded as "Poin member" stay as they are.
     */
    public function test_member_points_adjustment_is_gone_and_every_adjustment_needs_a_reason(): void
    {
        $order = $this->v2Order();
        $total = Rupiah::minorUnits($order->customerTotal());
        $html = $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()->getContent();
        $this->assertStringNotContainsString('member_points', $html);
        $this->assertStringNotContainsString('Poin member', $html);
        $this->assertStringNotContainsString('data-adjustment', $html);
        $adjustmentForm = substr($html, strpos($html, 'id="harga"'), strpos($html, 'id="batal"') - strpos($html, 'id="harga"'));
        $this->assertStringContainsString('<option value="discount"', $adjustmentForm);
        $this->assertStringContainsString('<input name="reason" required minlength="5" maxlength="300"', $adjustmentForm);

        $this->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->revision, 'direction' => 'member_points', 'amount' => '15.000'])
            ->assertSessionHasErrors(['direction' => 'Pilih Potongan atau Tambahan.']);
        $this->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->revision, 'direction' => 'member_points', 'amount' => '15.000', 'reason' => 'Poin member'])
            ->assertSessionHasErrors('direction');
        $this->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->revision, 'direction' => 'discount', 'amount' => '10.000'])
            ->assertSessionHasErrors('reason');
        $this->assertSame(0, $order->adjustments()->count());
        $this->assertSame($total, Rupiah::minorUnits($order->fresh()->customerTotal()));

        $this->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->revision, 'direction' => 'discount', 'amount' => '10.000', 'reason' => 'Botol penyok'])
            ->assertSessionHasNoErrors()->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['Botol penyok', 'approved', '-10000.00'], [$order->adjustments()->sole()->reason, $order->adjustments()->sole()->status, $order->adjustments()->sole()->amount]);
        $this->assertSame($total - 1000000, Rupiah::minorUnits($order->fresh()->customerTotal()));
    }

    public function test_a_member_points_adjustment_recorded_before_stays_on_the_order(): void
    {
        $order = $this->v2Order();
        $total = Rupiah::minorUnits($order->customerTotal());
        $order->adjustments()->create(['amount' => '-15000.00', 'reason' => 'Poin member', 'status' => 'approved', 'requested_by' => $this->staff->id, 'decided_by' => $this->staff->id, 'decided_at' => now()]);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()->assertSee('Poin member')->assertSee('Diterapkan');
        $this->assertSame($total - 1500000, Rupiah::minorUnits($order->fresh()->customerTotal()));
    }
}
