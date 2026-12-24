<?php

namespace App\Support\OwnerApi;

use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\MemberBenefits;
use App\Actions\Orders\MemberRedemptions;
use App\Actions\Orders\OnlineOrderAdjustments;
use App\Actions\Orders\OnlineOrderCustomers;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderAdjustment;
use App\Models\OnlineOrderChangeRequest;
use App\Models\OnlineOrderEvent;
use App\Models\OnlineOrderPayment;
use App\Support\InquiryWhatsApp;
use App\Support\MapsLink;
use App\Support\OnlineOrderLabels;
use App\Support\OnlineOrderMessages;
use App\Support\OnlineOrderMoney;
use App\Support\OnlineOrderState;
use App\Support\OnlineOrderStepper;
use App\Support\OrderApi\OrderSerializer;
use App\Support\OrderTaskLink;
use App\Support\PhoneNumber;
use App\Support\Rupiah;
use App\Support\Wilayah;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

/**
 * OWNER-API-01: an online order as its Owner reads it on the admin page. It starts from the App contract (OrderSerializer)
 * and adds what that contract leaves out on purpose: people, addresses, the money entries, history and ready messages.
 * Amounts are whole rupiah.
 */
final class OrderData
{
    private const RELATIONS = [...OrderSerializer::ORDER_RELATIONS, 'events.actor', 'payments.recorder', 'changeRequests', 'customer.addresses'];

    public static function row(OnlineOrder $order): array
    {
        return [
            'id' => $order->public_id,
            'number' => $order->code,
            'created_at' => OwnerApi::time($order->created_at),
            'source' => CreateOnlineOrder::SOURCES[$order->source] ?? $order->source,
            'buyer' => ['name' => $order->buyerName(), 'phone' => self::phone($order->buyerPhone())],
            'recipient_name' => $order->customer_name,
            'items' => $order->itemSummary(),
            'fulfillment' => OnlineOrder::FULFILLMENTS[$order->fulfillment] ?? null,
            'total' => OwnerApi::rupiah($order->customerTotal()),
            'status' => self::status($order, (int) $order->open_issues_count),
            'open_issues' => (int) $order->open_issues_count,
            'cancel_reason' => $order->cancel_reason,
        ];
    }

    public static function detail(OnlineOrder $order): array
    {
        $order->loadMissing(self::RELATIONS);

        return OwnerApi::storeTimes(Arr::except(OrderSerializer::order($order), ['member', 'buyer', 'fulfillment.recipient', 'links'])) + [
            'status' => self::status($order, $order->issues->where('status', 'open')->count()),
            'cancel_reason' => $order->cancel_reason,
            'buyer' => ['name' => $order->buyerName(), 'phone' => self::phone($order->buyerPhone()), 'is_recipient' => ! $order->hasOtherBuyer()],
            'recipient' => self::recipient($order),
            'customer' => $order->customer === null ? null : CustomerData::brief($order->customer),
            'staff_note' => $order->staff_note,
            'money' => self::money($order),
            'shipping' => self::shipping($order),
            'change_requests' => $order->changeRequests->map(fn (OnlineOrderChangeRequest $change) => $change->only(['id', 'status', 'changes', 'review_note'])
                + ['requested_at' => OwnerApi::time($change->created_at)])->values()->all(),
            'history' => $order->events->map(fn (OnlineOrderEvent $event) => [
                'at' => OwnerApi::time($event->created_at),
                'by' => $event->actorLabel(),
                'what' => OnlineOrderLabels::event($event),
                'note' => $event->note,
            ])->values()->all(),
            'links' => [
                'admin' => route('admin.orders.show', $order),
                'customer_link' => $order->customerLinkUsable() ? self::customerUrl($order) : null,
            ],
        ];
    }

    /** What is asked elsewhere, so only when one order is read: the member's points (Qammaris App) and the ready messages. */
    public static function extras(OnlineOrder $order): array
    {
        return [
            'customer_matches' => $order->customer_id !== null ? []
                : app(OnlineOrderCustomers::class)->matches($order->buyerPhone())->map(fn (Customer $customer) => CustomerData::brief($customer))->values()->all(),
            'member' => $order->isV2() ? self::member($order) : null,
            'messages' => $order->isV2() ? self::messages($order) : null,
        ];
    }

    /** @param  array<string, mixed>  $extra */
    public static function changed(OnlineOrder $order, string $message, array $extra = [], int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message, 'order' => self::detail($order)] + $extra, $status);
    }

    /**
     * The texts the admin page offers to copy, only those that fit where the order stands, each with its WhatsApp link.
     *
     * @return array<string, array{text: string, whatsapp_url: ?string}>
     */
    public static function messages(OnlineOrder $order): array
    {
        $texts = app(OnlineOrderMessages::class);
        $whatsApp = app(InquiryWhatsApp::class);
        $toBuyer = fn (string $text) => ['text' => $text, 'whatsapp_url' => $order->buyerPhone() ? $whatsApp->textUrl($order->buyerPhone(), $text) : $whatsApp->shareUrl($text)];
        $open = in_array($order->lifecycle, ['draft', 'awaiting_customer', 'active'], true);
        $courier = $order->courier_booking ?? [];
        $messages = [];
        if ($order->lifecycle === 'awaiting_customer') {
            $messages['invite'] = $toBuyer($texts->customerInvite($order, self::customerUrl($order)));
        } elseif ($open && $order->payment_status === 'unpaid' && $order->totalIsCertain()) {
            $messages['payment'] = $toBuyer($texts->paymentInstructions($order));
        }
        if ($order->lifecycle === 'active' && $order->handover_status === 'pending') {
            $task = OrderTaskLink::for($order);
            $text = $texts->staffGroupV2($order, $task['url'], $task['in_app']);
            $messages['staff_group'] = ['text' => $text, 'whatsapp_url' => $whatsApp->shareUrl($text)];
        }
        if (($courier['state'] ?? null) === 'active' && filled($courier['driver_name'] ?? null) && $order->delivery_status !== 'delivered') {
            $messages['courier_update'] = $toBuyer($whatsApp->courierUpdateMessage($order));
            if (filled($courier['driver_phone'] ?? null)) {
                $text = $whatsApp->driverMessage($order);
                $messages['driver'] = ['text' => $text, 'whatsapp_url' => $whatsApp->textUrl($courier['driver_phone'], $text)];
            }
        }

        return $messages;
    }

    /** Where the order stands, in the words of the admin page. */
    private static function status(OnlineOrder $order, int $openIssues): array
    {
        $queue = OnlineOrderState::queue($order, $openIssues);
        $step = OnlineOrderStepper::current($order);

        return [
            'order' => OnlineOrderLabels::LIFECYCLE[$order->lifecycle] ?? $order->lifecycle,
            'step' => $step === null ? null : OnlineOrderStepper::STEPS[$step],
            'payment' => OnlineOrderLabels::PAYMENT[$order->payment_status] ?? $order->payment_status,
            'handling' => $queue === null ? null : OnlineOrderLabels::QUEUE[$queue],
            'next_step' => OnlineOrderLabels::nextStep($order, $queue, $openIssues),
        ];
    }

    /** Never hidden after closing, unlike in the App contract: this is the Owner's own view. */
    private static function recipient(OnlineOrder $order): array
    {
        $place = Wilayah::find($order->wilayah_kode);

        return [
            'name' => $order->customer_name,
            'phone' => self::phone($order->customer_phone),
            'address' => $order->address,
            'area' => $place === null ? (collect([$order->subdistrict, $order->district])->filter()->implode(', ') ?: null) : Wilayah::label($place),
            'wilayah_kode' => $order->wilayah_kode,
            'postcode' => $order->postcode,
            'maps_link' => self::mapsLink($order),
        ];
    }

    private static function money(OnlineOrder $order): array
    {
        $totals = OnlineOrderMoney::totals($order);
        $total = Rupiah::minorUnits($order->customerTotal());

        return [
            'total' => intdiv($total, 100),
            'total_is_final' => OnlineOrderStepper::totalIsFinal($order),
            'received' => intdiv($totals['received'], 100),
            'refunded' => intdiv($totals['refunded'], 100),
            // What the buyer still owes. Money that is to be returned is not owed, so a refund does not look like a debt.
            'remaining' => $order->lifecycle === 'cancelled' ? 0
                : intdiv(max(0, $total - Rupiah::minorUnits($order->refund_due_amount ?? 0) - ($totals['received'] - $totals['refunded'])), 100),
            'overpaid' => intdiv(OnlineOrderAdjustments::overpaidCents($order), 100),
            'refund_decision' => $order->refund_status === null ? null : [
                'status' => OnlineOrderLabels::REFUND[$order->refund_status] ?? $order->refund_status,
                'due' => OwnerApi::rupiah($order->refund_due_amount),
                'reason' => $order->refund_reason,
            ],
            'entries' => $order->payments->map(fn (OnlineOrderPayment $entry) => [
                'id' => $entry->id,
                'kind' => $entry->basis === 'reversal' ? 'reversal' : $entry->type,
                'amount' => OwnerApi::rupiah($entry->amount),
                'method' => OnlineOrder::PAYMENT_METHODS[$entry->method] ?? $entry->method,
                'checked_from' => OnlineOrderLabels::CONFIRMATION_SOURCES[$entry->confirmation_source] ?? $entry->confirmation_source,
                'reference' => $entry->reference,
                'note' => $entry->note,
                'recorded_by' => $entry->recorder?->name,
                'at' => OwnerApi::time($entry->created_at),
                'reversed' => $order->payments->contains('reverses_id', $entry->id),
            ])->values()->all(),
            'adjustments' => $order->adjustments->map(fn (OnlineOrderAdjustment $adjustment) => [
                'id' => $adjustment->id,
                'amount' => OwnerApi::rupiah($adjustment->amount),
                'reason' => $adjustment->isMemberRedemption() ? OnlineOrderAdjustment::MEMBER_REDEMPTION_LABEL : $adjustment->reason,
                'status' => $adjustment->status,
                'decision_note' => $adjustment->decision_note,
            ])->values()->all(),
            'paperbag_benefit' => $order->packagingBenefitLabel(),
        ];
    }

    private static function shipping(OnlineOrder $order): array
    {
        $courier = $order->courier_booking ?? [];

        return [
            'fee' => OwnerApi::rupiah($order->shipping_fee),
            'payer' => $order->shipping_payer,
            'payer_label' => OnlineOrder::SHIPPING_PAYERS[$order->shipping_payer] ?? null,
            'benefit' => $order->shippingBenefitLabel(),
            'chosen_price' => $order->shipping_quote === null ? null : Arr::only($order->shipping_quote, ['label', 'eta', 'price', 'charged', 'discount']),
            'can_ask_prices' => $order->staffPricesShipping(),
            'biteship' => $courier === [] ? null : ['status' => OnlineOrderLabels::BITESHIP[$courier['status'] ?? ''] ?? null]
                + Arr::only($courier, ['state', 'courier', 'price', 'driver_name', 'driver_plate', 'driver_phone', 'link', 'error']),
        ];
    }

    /** MEMBER-02 step 4: the buyer as a member of Qammaris App, asked there now, and what their points can do here. */
    private static function member(OnlineOrder $order): array
    {
        $refusal = MemberRedemptions::applyRefusal($order);
        $held = $order->memberRedemption()?->details;

        return [
            'tier' => app(MemberBenefits::class)->tierLabel($order->buyerPhone()),
            'used' => is_array($held) ? Arr::only($held, ['points', 'points_discount', 'vouchers', 'voucher_discount', 'discount']) : null,
            'uncertain' => $order->member_redemption_pending !== null,
            'can_use' => $refusal === null,
            'why_not' => $refusal,
            'can_release' => $order->holdsMemberRedemption() && MemberRedemptions::releaseRefusal($order) === null,
            'wallet' => $refusal === null ? app(MemberRedemptions::class)->wallet($order) : null,
            'goods_total' => MemberRedemptions::goodsTotal($order),
        ];
    }

    private static function customerUrl(OnlineOrder $order): string
    {
        return route('orders.customer.show', $order->customer_token_encrypted);
    }

    private static function mapsLink(OnlineOrder $order): ?string
    {
        return $order->location_url ?: (($pin = $order->deliveryPin()) ? MapsLink::url($pin) : null);
    }

    private static function phone(?string $number): ?string
    {
        return $number === null ? null : PhoneNumber::local($number);
    }
}
