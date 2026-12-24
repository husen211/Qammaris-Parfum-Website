<?php

namespace App\Http\Controllers;

use App\Actions\Orders\MemberRedemptions;
use App\Actions\Orders\OnlineOrderChangeRequests;
use App\Actions\Orders\OnlineOrderDetails;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Actions\Orders\OnlineOrderWorkflow;
use App\Actions\Orders\ShippingQuotes;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\OnlineOrderRejected;
use App\Http\Requests\Orders\CustomerOrderDetailsRequest;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\StoreInfo;
use App\Models\StorePaymentAccount;
use App\Support\CustomerOrderHistory;
use App\Support\DeliveryPin;
use App\Support\InquiryWhatsApp;
use App\Support\OnlineOrderMessages;
use App\Support\OnlineOrderMoney;
use App\Support\OnlineOrderStepper;
use App\Support\OnlineOrderTimeline;
use App\Support\OrderActor;
use App\Support\PaymentMethods;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Customer link: complete or correct recipient details, then follow the order status. */
class OnlineOrderController extends Controller
{
    public function show(Request $request, string $token, InquiryWhatsApp $whatsApp, OnlineOrderMessages $messages)
    {
        $order = $this->usableOrder($token);
        if (! $order) {
            return $this->private(response()->view('orders.unavailable', ['whatsappUrl' => $this->storeChatUrl($whatsApp)], 404));
        }
        $order->load(['items', 'events']);
        CustomerOrderHistory::remember($order, $token);
        // ORD-04/ORD-13: once the total is final (and, for a website draft, nothing needs a stock check), the verified
        // accounts, the store QRIS and the way to send the proof.
        $showPayment = $order->customerCanPay();
        $qrisUrl = $showPayment ? StoreInfo::qrisImageUrl() : null;
        // ORD-32: a way to pay chosen at checkout (or earlier here) is shown alone; without one the chooser stays.
        $payMethods = $showPayment ? PaymentMethods::available($qrisUrl) : [];
        $paymentAccounts = $showPayment ? StorePaymentAccount::query()->usable()->get() : collect();
        $proofMessage = $whatsApp->paymentProofMessage($order, $order->payment_preference ?? 'transfer');
        // ORD-13: why a website order waits for staff before it can be paid (shown with a clock on the page).
        $stockToCheck = $order->items->filter(fn ($item) => $item->needsStockCheck())->values();
        $waitingFor = $order->lifecycle === 'draft' && config('orders.shipping_quotes.enabled')
            && ($stockToCheck->isNotEmpty() || ! OnlineOrderStepper::totalIsFinal($order)) ? ['stock' => $stockToCheck] : null;
        // V2: after payment or once packing started, the same form sends a change request for review.
        $requestsChange = $order->isV2() && $order->lifecycle === 'active' && $order->handover_status === 'pending'
            && OnlineOrderChangeRequests::customerMustRequest($order);
        $canEdit = $order->customerCanEdit() || $requestsChange;
        $editing = $canEdit && ($order->stage === OnlineOrder::STAGE_AWAITING_CUSTOMER
            || $request->boolean('ubah') || session('errors')?->hasBag());
        // ORD-13: a delivery pin from checkout (or one staff saved) is already the location; no Sharelok is asked again.
        $locationUrl = $order->fulfillment === 'local_delivery' && ! $order->location_url
            ? $whatsApp->textUrl($this->storeNumber(), $messages->customerLocation($order))
            : null;

        $images = Product::with('primaryImage')->whereIn('id', $order->items->pluck('product_id'))->get()
            ->mapWithKeys(fn (Product $product) => [$product->id => $product->primaryImage?->image_url]);

        return $this->private(response()->view('orders.customer', [
            'order' => $order,
            'images' => $images,
            'token' => $token,
            'editing' => $editing,
            'canEdit' => $canEdit,
            'requestsChange' => $requestsChange,
            'pendingChange' => $order->isV2() && $order->changeRequests()->where('status', 'pending')->exists(),
            'timeline' => OnlineOrderTimeline::items($order, 'customer'),
            'locationUrl' => $locationUrl,
            'whatsappUrl' => $this->storeChatUrl($whatsApp, $order),
            'checkoutWhatsappUrl' => $order->lifecycle === 'draft' ? $whatsApp->websiteOrderUrl($this->storeNumber(), $order) : null,
            'checkoutMessage' => $order->lifecycle === 'draft' ? $whatsApp->websiteOrderMessage($order) : null,
            'showPayment' => $showPayment,
            'paymentAccounts' => $paymentAccounts,
            'payMethods' => $payMethods,
            'chosenMethod' => in_array($order->payment_preference, $payMethods, true) ? $order->payment_preference : null,
            'transferLabel' => PaymentMethods::transferLabel($paymentAccounts),
            'qrisUrl' => $qrisUrl,
            // ORD-27: net of what was returned after a change, so a later increase shows what is left to pay.
            'receivedCents' => $showPayment ? (fn ($money) => $money['received'] - $money['refunded'])(OnlineOrderMoney::totals($order)) : 0,
            'proofWhatsappUrl' => $showPayment ? $whatsApp->textUrl($this->storeNumber(), $proofMessage) : null,
            'proofMessage' => $proofMessage,
            'waitingFor' => $waitingFor,
            // MEMBER-03: points and vouchers without an answer yet, the customer's own request or one of staff.
            'memberPending' => ! $order->totalIsCertain(),
            'memberAsked' => MemberRedemptions::customerAsked($order),
            'memberRefused' => session('member_refused') ?? MemberRedemptions::customerNotice($order),
        ]));
    }

    /**
     * ORD-13: the customer chose transfer or QRIS and paid; the choice is kept on the order and WhatsApp opens with
     * the proof message. Nothing is marked paid here: staff check the proof and record the payment.
     */
    public function pay(Request $request, string $token, OnlineOrderDetails $details, InquiryWhatsApp $whatsApp)
    {
        $order = $this->usableOrder($token);
        abort_unless($order, 404);
        $method = $this->chosenMethod($request, $token);

        try {
            $order = $details->choosePaymentByCustomer($order, $method);
        } catch (InvalidOrderTransition $error) {
            return $this->private(redirect()->route('orders.customer.show', $token)->with('error', $error->getMessage()));
        }
        $url = $whatsApp->textUrl($this->storeNumber(), $whatsApp->paymentProofMessage($order, $method));

        // ORD-07: without a store number (test environments) the message is shown for copying instead.
        return $this->private($url ? redirect()->away($url) : redirect()->route('orders.customer.show', $token)->with('proof_copy', true));
    }

    /**
     * ORD-32: "Ganti metode pembayaran" saves the other way to pay without opening WhatsApp, while the order is unpaid.
     */
    public function changePayment(Request $request, string $token, OnlineOrderDetails $details)
    {
        $order = $this->usableOrder($token);
        abort_unless($order, 404);
        $method = $this->chosenMethod($request, $token);
        try {
            $details->choosePaymentByCustomer($order, $method);
        } catch (InvalidOrderTransition $error) {
            return $this->private(redirect()->route('orders.customer.show', $token)->with('error', $error->getMessage()));
        }

        return $this->private(redirect()->route('orders.customer.show', $token)->with('success', 'Cara bayar diganti ke '.($method === 'transfer'
            ? PaymentMethods::transferLabel(StorePaymentAccount::query()->usable()->get()) : PaymentMethods::label($method)).'.'));
    }

    /**
     * MEMBER-03: points and vouchers Qammaris App has not answered for. "Coba lagi" asks again; "Lanjut tanpa poin" gives them
     * up, so the order can be paid at the full price. Both only touch a request that is still open, so a second press or a
     * second tab changes nothing.
     */
    public function memberPoints(Request $request, string $token, MemberRedemptions $redemptions)
    {
        $order = $this->usableOrder($token);
        abort_unless($order, 404);
        abort_unless(in_array($request->input('action'), ['retry', 'release'], true), 422);
        $back = redirect()->route('orders.customer.show', $token);

        try {
            if ($request->input('action') === 'release') {
                $redemptions->withdrawForCustomer($order);
            } elseif (($refused = $redemptions->settleForCustomer($order)[1]) !== null) {
                $back->with('member_refused', $refused);
            }
        } catch (OnlineOrderRejected) {
            $back->with('member_waiting', true);
        }

        return $this->private($back);
    }

    /**
     * ORD-32 review: a refused way to pay always returns to the order page, with the error by the method block. Its own
     * error bag keeps it out of the "Ubah data" form, and that form's errors out of the payment card.
     */
    private function chosenMethod(Request $request, string $token): string
    {
        $validator = Validator::make($request->only('payment_preference'), ['payment_preference' => ['required', 'in:'.implode(',', PaymentMethods::available())]],
            ['payment_preference.required' => 'Pilih cara bayar dulu.', 'payment_preference.in' => 'Pilih cara bayar yang tersedia.']);
        if ($validator->fails()) {
            throw (new ValidationException($validator))->errorBag('payment')->redirectTo(route('orders.customer.show', $token));
        }

        return $validator->validated()['payment_preference'];
    }

    /** ORD-04 "Pesanan Saya": orders this browser session opened; no login, details still behind their tokens. */
    public function mine()
    {
        return $this->private(response()->view('orders.mine', ['entries' => CustomerOrderHistory::entries()]));
    }

    public function forgetMine()
    {
        CustomerOrderHistory::forget();

        return $this->private(redirect()->route('orders.customer.mine')->with('success', 'Riwayat pesanan di perangkat ini dihapus.'));
    }

    public function submit(CustomerOrderDetailsRequest $request, string $token, OnlineOrderWorkflow $workflow, OnlineOrderDetails $details)
    {
        $order = $this->usableOrder($token);
        abort_unless($order, 404);
        $firstSubmit = $order->stage === OnlineOrder::STAGE_AWAITING_CUSTOMER;

        try {
            $review = false;
            if ($order->isV2()) {
                $review = $details->submitByCustomer($order, $request->validated() + ['shipping' => $request->shipping()]);
            } else {
                $workflow->submitCustomerDetails($order, $request->validated());
            }
        } catch (OnlineOrderRejected $error) {
            return $this->private(redirect()->route('orders.customer.show', $token)->with('error', $error->getMessage()));
        }

        return $this->private(redirect()->route('orders.customer.show', $token)->with('success', match (true) {
            $review => 'Permintaan perubahan terkirim. Kami akan memeriksanya dan mengabari lewat WhatsApp.',
            $firstSubmit => 'Terima kasih, data pesanan sudah kami terima.',
            default => 'Perubahan data sudah disimpan.',
        }));
    }

    /** ORD-26: courier prices on the order link, for this order's lines (instant from a pin, J&T from an area). */
    public function shippingQuote(Request $request, string $token, ShippingQuotes $quotes): JsonResponse
    {
        $order = $this->usableOrder($token);
        abort_unless($order && ShippingQuotes::pricesOrders(), 404);
        // MEMBER-03: the recipient typed so far, which decides whether a member's free ongkir still is this order's.
        $data = $request->validate(ShippingQuotes::requestRules() + ['customer_name' => ['nullable', 'string', 'max:100'], 'customer_phone' => ['nullable', 'string', 'max:25']]);
        if (! $order->customerPicksShipping()) {
            return $this->private(response()->json(['options' => [], 'reason' => 'cart'], 409));
        }
        $quotes = $quotes->forOrder($order, array_intersect_key($data, array_flip(['customer_name', 'customer_phone'])));

        return $this->private(response()->json($quotes->answer($data, ShippingQuotes::orderItems($order), ShippingQuotes::orderCart($order))));
    }

    /** ORD-20: the delivery pin placed on the order link's map (Palu only), so staff can book the instant courier. */
    public function savePin(Request $request, string $token, OnlineOrderDetails $details)
    {
        $order = $this->usableOrder($token);
        abort_unless($order, 404);
        $area = config('orders.shipping_quotes.service_area');
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:'.$area['south'].','.$area['north']],
            'longitude' => ['required', 'numeric', 'between:'.$area['west'].','.$area['east']],
        ], ['latitude.between' => 'Titik antar harus di Palu dan sekitarnya.', 'longitude.between' => 'Titik antar harus di Palu dan sekitarnya.']);
        // Card #209: a pin on the store is the map left where it opened, not the customer's address.
        if (DeliveryPin::atStore($data)) {
            return $this->private(redirect()->route('orders.customer.show', $token)->with('error', DeliveryPin::AT_STORE_CUSTOMER));
        }
        try {
            $details->setPinByCustomer($order, (float) $data['latitude'], (float) $data['longitude']);
        } catch (OnlineOrderRejected $error) {
            return $this->private(redirect()->route('orders.customer.show', $token)->with('error', $error->getMessage()));
        }

        return $this->private(redirect()->route('orders.customer.show', $token)->with('success', 'Titik antar tersimpan. Terima kasih.'));
    }

    public function confirmReceived(string $token, OnlineOrderWorkflow $workflow, OnlineOrderFulfillment $fulfillment)
    {
        $order = $this->usableOrder($token);
        abort_unless($order, 404);

        try {
            if ($order->isV2()) {
                $fulfillment->confirmDelivery($order, $order->revision, OrderActor::customer());
            } else {
                $workflow->advance($order, OnlineOrder::STAGE_SHIPPED, OnlineOrder::STAGE_COMPLETED, 'customer');
            }
        } catch (OnlineOrderRejected $error) {
            return $this->private(redirect()->route('orders.customer.show', $token)->with('error', $error->getMessage()));
        }

        return $this->private(redirect()->route('orders.customer.show', $token)
            ->with('success', 'Terima kasih! Pesanan ditandai sudah diterima.'));
    }

    private function usableOrder(string $token): ?OnlineOrder
    {
        // Unknown, replaced and expired links share one response so a link reveals nothing about other orders.
        $order = strlen($token) === 40 ? OnlineOrder::findByCustomerToken($token) : null;

        return $order?->customerLinkUsable() ? $order : null;
    }

    private function storeNumber(): ?string
    {
        return (StoreInfo::query()->first() ?? new StoreInfo)->whatsapp_number;
    }

    private function storeChatUrl(InquiryWhatsApp $whatsApp, ?OnlineOrder $order = null): ?string
    {
        return $whatsApp->textUrl($this->storeNumber(), $order
            ? 'Halo Qammaris, saya ingin bertanya tentang pesanan '.$order->code.'.'
            : 'Halo Qammaris, link pesanan saya tidak bisa dibuka.');
    }

    private function private($response)
    {
        return $response->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
