<?php

namespace Tests\Feature;

use App\Support\InquiryWhatsApp;
use App\Support\OnlineOrderMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/** WA-GREET-01 (Owner 2026-12-21): customer messages greet with the saved name only, never "Kak" in front of it. */
class WhatsAppCustomerGreetingTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    public function test_the_greeting_is_the_saved_name_and_kak_only_stands_in_for_a_missing_name(): void
    {
        $whatsApp = app(InquiryWhatsApp::class);

        $this->assertSame('Halo Pak Abdul Rahman', $whatsApp->customerGreeting('Pak Abdul Rahman'));
        $this->assertSame('Halo Kak Nabila', $whatsApp->customerGreeting("  Kak \n Nabila "));
        $this->assertSame('Halo Eko', $whatsApp->customerGreeting('Eko'));
        $this->assertSame('Halo Kak', $whatsApp->customerGreeting(null));
        $this->assertSame('Halo Kak', $whatsApp->customerGreeting('   '));
    }

    public function test_every_customer_message_with_a_name_opens_without_kak(): void
    {
        $this->withoutVite();
        $order = $this->v2Order('local_delivery', ['customer_name' => 'Pak Abdul Rahman']);
        $order->forceFill(['courier_booking' => ['courier' => 'grab', 'status' => 'allocated', 'driver_name' => 'Andri', 'driver_plate' => 'DN 6320 IK']])->saveQuietly();
        $customerUrl = route('orders.customer.show', $order->customer_token_encrypted);
        $messages = app(OnlineOrderMessages::class);

        $courier = app(InquiryWhatsApp::class)->courierUpdateMessage($order);
        $this->assertStringStartsWith("Halo Pak Abdul Rahman,\nkurir GrabExpress untuk pesanan Qammaris ".$order->code, $courier);
        $changed = $messages->orderChanged($order, $customerUrl);
        $this->assertStringStartsWith('Halo Pak Abdul Rahman, pesanan Qammaris *'.$order->code.'* sudah kami ubah:', $changed);
        $invite = $messages->customerInvite($order, $customerUrl);
        $this->assertStringStartsWith('Halo Pak Abdul Rahman, terima kasih sudah memesan di Qammaris.', $invite);
        foreach ([$courier, $changed, $invite] as $message) {
            $this->assertStringNotContainsString('Kak', $message);
        }

        // The "WhatsApp customer" button on the admin order page.
        $this->actingAs($this->orderOwner)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee(rawurlencode('Halo Pak Abdul Rahman, terkait pesanan Qammaris '.$order->code.'.'), false)
            ->assertDontSee(rawurlencode('Halo Kak'), false);
    }

    public function test_an_order_without_a_name_yet_is_still_greeted(): void
    {
        $order = $this->v2Order(null);
        $messages = app(OnlineOrderMessages::class);

        $this->assertNull($order->customer_name);
        $this->assertStringStartsWith('Halo Kak, terima kasih sudah memesan di Qammaris.', $messages->customerInvite($order, 'https://example.test/pesanan'));
        $this->assertStringStartsWith('Halo Kak, pesanan Qammaris *'.$order->code.'* sudah kami ubah:', $messages->orderChanged($order, 'https://example.test/pesanan'));
    }
}
