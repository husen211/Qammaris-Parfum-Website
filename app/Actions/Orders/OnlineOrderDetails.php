<?php

namespace App\Actions\Orders;

use App\Actions\Orders\Concerns\MutatesV2Order;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\OrderActionNotAllowed;
use App\Exceptions\OrderValidationFailed;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\CustomerOrderHistory;
use App\Support\OnlineOrderLabels;
use App\Support\OnlineOrderMoney;
use App\Support\PhoneNumber;
use App\Support\Rupiah;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Recipient/order details and the customer link for V2 orders (ORD-02d). V2 orders never go through the
 * ORD-01 workflow; this is the V2 counterpart of its data operations.
 */
class OnlineOrderDetails
{
    use MutatesV2Order;

    public const CUSTOMER_FIELDS = ['customer_name', 'customer_phone', 'fulfillment', 'address', 'postcode', 'packaging', 'customer_note'];

    private const FINANCIAL_FIELDS = ['shipping_fee', 'shipping_payer', 'driver_funding'];

    private const ADMIN_FIELDS = [...self::CUSTOMER_FIELDS, 'wilayah_kode', 'location_url', 'recorded_in_majoo', 'staff_note', ...self::FINANCIAL_FIELDS];

    public function __construct(private readonly OnlineOrderChangeRequests $changeRequests, private readonly RememberCustomer $customers, private readonly MemberBenefits $members) {}

    /**
     * Customer form. Applied directly while unpaid and packing has not started; otherwise it becomes a change
     * request for admin review. Returns whether a review is needed.
     */
    public function submitByCustomer(OnlineOrder $order, array $details): bool
    {
        if (! $order->customerLinkUsable()) {
            throw new InvalidOrderTransition('Link pesanan ini sudah tidak berlaku. Hubungi kami lewat WhatsApp.');
        }
        if ($order->lifecycle === 'draft') {
            throw new InvalidOrderTransition('Pesanan sedang menunggu konfirmasi. Sampaikan perubahan lewat WhatsApp.');
        }
        $pin = isset($details['pin_latitude'], $details['pin_longitude']) ? [(float) $details['pin_latitude'], (float) $details['pin_longitude']] : null;
        if ($order->isV2() && OnlineOrderChangeRequests::customerMustRequest($order) && $order->lifecycle !== 'awaiting_customer') {
            // ORD-23: the pin is not a reviewed change; it is saved at once while a courier is not yet on the way.
            if ($pin && $order->fulfillment === 'local_delivery' && $order->customerCanSetPin()) {
                $order = $this->setPinByCustomer($order, ...$pin);
            }
            $this->changeRequests->submit($order, array_intersect_key($details, array_flip(self::CUSTOMER_FIELDS)));

            return true;
        }
        $this->members->primePaperbag($order, $details, true);
        $this->mutateV2($order, null, null, function (OnlineOrder $order) use ($details, $pin): bool {
            // ORD-10: decided on the stored order, before the form changes the delivery choice.
            $setsShippingPayment = $order->customerSetsShippingPayment();
            // MEMBER-03: the form asks for the recipient; a number staff took from the chat stays the buyer's when it is someone else.
            $memberPhone = MemberBenefits::memberPhone($order);
            $buyerKnown = MemberBenefits::namesAnotherRecipient($order, $details);
            $order->fill(array_intersect_key($details, array_flip(self::CUSTOMER_FIELDS)));
            $order->keepBuyerApart($buyerKnown);
            if ($shipping = $details['shipping'] ?? null) {
                // ORD-33: the kelurahan the link resolved, or none (a Biteship row, or Ambil di toko).
                $order->wilayah_kode = $order->fulfillment !== 'pickup' ? ($shipping['place']['kode'] ?? null) : null;
                // ORD-26: the price chosen on the link, or none yet (Ambil di toko, or ongkir confirmed by the admin).
                if ($shipping['quote']) {
                    $order->applyShippingQuote($shipping['quote'], $shipping['area_label'], 'customer_link');
                } else {
                    $order->dropChosenShippingQuote();
                    if ($order->fulfillment !== 'pickup') {
                        $order->setDestinationArea($shipping['area_label']);
                    }
                }
                // ORD-30: the pin placed on the shared address block, kept with every courier (instant writes the same point).
                if ($pin && $order->fulfillment !== 'pickup' && ($shipping['quote']['kind'] ?? null) !== 'instant') {
                    $order->location_url = sprintf('https://www.google.com/maps?q=%.6F,%.6F', ...$pin);
                }
                if (($place = $shipping['place'] ?? null) && $order->fulfillment !== 'pickup') {
                    $order->subdistrict = $place['kelurahan'];
                    $order->district = $place['kecamatan'];
                    $order->postcode = $place['kodepos'] ?? $order->postcode;
                }
            } elseif ($setsShippingPayment && $order->fulfillment !== 'pickup') {
                $order->shipping_payer = OnlineOrder::customerShippingPayer($order->fulfillment, $details['shipping_payment'] ?? null) ?? $order->shipping_payer;
            }
            // ORD-03: a preference only while unpaid; the admin still records the payment itself.
            if (isset($details['payment_preference']) && $order->payment_status === 'unpaid') {
                $order->payment_preference = $details['payment_preference'];
            }
            // ORD-23: the pin from the form, in the same Google Maps form as a checkout or order-link pin.
            if ($pin && $order->fulfillment === 'local_delivery' && $order->customerFormAsksPin()) {
                $order->location_url = sprintf('https://www.google.com/maps?q=%.6F,%.6F', ...$pin);
            }
            // MEMBER-01 (QC review): a number that counts for the member but was typed on the link proves nothing; the
            // order is then not free automatically, so the link's holder cannot take a member's number.
            if ($order->created_by !== null && $memberPhone !== MemberBenefits::memberPhone($order)) {
                $this->orderEvent($order, null, MemberBenefits::NUMBER_BY_CUSTOMER, 'Nomor HP diisi customer di link pesanan');
            }
            $this->customers->link($order, null);
            if ($order->lifecycle === 'awaiting_customer') {
                $order->stage = OnlineOrder::STAGE_DETAILS_RECEIVED;
                $this->orderEvent($order, null, 'advance', 'Data penerima dikirim customer');
            } elseif ($order->isDirty()) {
                $this->orderEvent($order, null, 'details_updated', 'Data diubah customer');
            }

            return false;
        });

        return false;
    }

    /** ORD-20: the delivery pin from the order link, saved as a Google Maps link (the same form as a checkout pin). */
    public function setPinByCustomer(OnlineOrder $order, float $latitude, float $longitude): OnlineOrder
    {
        if (! $order->customerLinkUsable()) {
            throw new InvalidOrderTransition('Link pesanan ini sudah tidak berlaku. Hubungi kami lewat WhatsApp.');
        }

        return $this->mutateV2($order, null, null, function (OnlineOrder $order) use ($latitude, $longitude): bool {
            if (! $order->customerCanSetPin()) {
                throw new InvalidOrderTransition('Titik antar tidak bisa diubah lagi. Hubungi kami lewat WhatsApp.');
            }
            $order->location_url = sprintf('https://www.google.com/maps?q=%.6F,%.6F', $latitude, $longitude);
            if ($order->isDirty('location_url')) {
                $this->orderEvent($order, null, 'details_updated', 'Titik antar diisi customer');
            }

            return false;
        });
    }

    /** ORD-13: the customer's choice of transfer or QRIS on the payment page; a preference, never a payment. */
    public function choosePaymentByCustomer(OnlineOrder $order, string $method): OnlineOrder
    {
        if (! $order->customerCanPay()) {
            throw new InvalidOrderTransition('Pembayaran untuk pesanan ini belum dibuka atau sudah selesai.');
        }

        return $this->mutateV2($order, null, null, function (OnlineOrder $order) use ($method): bool {
            // ORD-32 review: checked again on the locked row, so a payment recorded meanwhile wins.
            if (! $order->customerCanPay()) {
                throw new InvalidOrderTransition('Pembayaran untuk pesanan ini belum dibuka atau sudah selesai.');
            }
            if ($order->payment_preference === $method) {
                return false;
            }
            $order->payment_preference = $method;
            $this->orderEvent($order, null, 'details_updated', 'Customer memilih bayar lewat '.(config('orders.payment_preferences')[$method] ?? $method));

            return true;
        });
    }

    /** Owner D5: Staff Order corrects recipient details until handover; money fields are Super Admin only. */
    public function updateByAdmin(OnlineOrder $order, int $revision, User $actor, array $data): OnlineOrder
    {
        abort_unless($actor->exists && Gate::forUser($actor)->allows('orders.manage'), 403);
        // MEMBER-01: the App is asked before the order is locked; inside, the answer comes from the cache.
        if (array_key_exists('shipping_fee', $data) && $order->created_by !== null) {
            $this->members->lookup(MemberBenefits::memberPhone($order));
        }
        if (isset($data['packaging']) || isset($data['customer_phone'])) {
            $this->members->primePaperbag($order, $data);
        }

        return $this->mutateV2($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $data): bool {
            // MEMBER-03: points on the order stay with the member who gave them, also when the parcel now goes to someone else.
            $buyerKnown = MemberBenefits::holdsBuyersPoints($order);
            $order->fill(array_intersect_key($data, array_flip(self::ADMIN_FIELDS)));
            $order->keepBuyerApart($buyerKnown);
            // MEMBER-01 step 4: an ongkir typed for a member's order staff made is not charged.
            $benefit = $order->isDirty(['shipping_fee', 'shipping_payer']) ? $this->members->waiveTypedFee($order, ShippingQuotes::orderItems($order)) : null;
            if (! Gate::forUser($actor)->allows('orders.finance')) {
                if ($order->isDirty('driver_funding')) {
                    throw new OrderActionNotAllowed('Pendanaan driver hanya dapat diubah Super Admin.');
                }
                if ($order->isDirty(['shipping_fee', 'shipping_payer']) && ! Gate::forUser($actor)->allows('orders.charge-shipping', $order)) {
                    throw new OrderActionNotAllowed(config('orders.simple_ux')
                        ? 'Ongkir hanya bisa diubah sebelum ada pembayaran. Setelah itu, ajukan penyesuaian harga untuk disetujui Super Admin.'
                        : 'Perubahan ongkir atau pendanaan driver hanya dapat dilakukan Super Admin.');
                }
                if ($order->isDirty([...self::CUSTOMER_FIELDS, 'wilayah_kode', 'location_url'])
                    && (in_array($order->lifecycle, ['completed', 'cancelled'], true) || $order->handover_status === 'handed_over')) {
                    throw new OrderActionNotAllowed('Data penerima tidak dapat diubah setelah pesanan diserahkan atau ditutup. Hubungi Super Admin.');
                }
            }
            // ORD-26: a price chosen for the old pin no longer fits a moved pin; staff or the customer choose again.
            // ORD-33: so does a J&T price chosen for another kelurahan.
            $droppedPrice = (($order->isDirty('location_url') && ($order->shipping_quote['kind'] ?? null) === 'instant')
                    || ($order->isDirty('wilayah_kode') && ($order->shipping_quote['kind'] ?? null) === 'jnt'))
                && isset($order->shipping_quote['chosen_by']) && OnlineOrderMoney::totals($order)['received'] === 0;
            if ($droppedPrice) {
                $order->dropChosenShippingQuote();
            }
            // ORD-13 (Owner 2026-11-11): ongkir priced at checkout never goes up for the customer; a costlier courier
            // is the store's difference. Lowering it, or making it free, stays possible.
            $locked = $order->shipping_quote['charged'] ?? null;
            if ($locked !== null && ($order->isDirty('shipping_fee') && $order->shipping_fee !== null && Rupiah::minorUnits((string) $order->shipping_fee) > $locked * 100
                || $order->isDirty('shipping_payer') && $order->shipping_payer === 'cash_to_driver')) {
                throw new OrderActionNotAllowed('Ongkir dari checkout sudah dikunci untuk customer dan tidak bisa dinaikkan. Selisih biaya kurir ditanggung toko.');
            }
            // ORD-04: switching paperbag changes the total; after money came in that is a Super Admin correction.
            if ($order->isDirty('packaging') && ($order->getOriginal('packaging') === 'paperbag') !== ($order->packaging === 'paperbag')
                && OnlineOrderMoney::totals($order)['received'] > 0 && ! Gate::forUser($actor)->allows('orders.finance')) {
                throw new OrderActionNotAllowed('Paperbag mengubah total pesanan yang sudah dibayar. Minta Super Admin mengubahnya.');
            }
            if ($order->isDirty('fulfillment') && $order->handover_status === 'handed_over') {
                throw new InvalidOrderTransition('Cara pengiriman tidak dapat diubah setelah diserahkan.');
            }
            $this->customers->link($order, $actor);
            if (! $order->isDirty()) {
                return false;
            }
            // ORD-03 audit: the shipping charge is money, so its old and new value are written out.
            $shipping = $order->isDirty('shipping_fee')
                ? ' · ongkir '.($order->getOriginal('shipping_fee') === null ? '-' : Rupiah::format((string) $order->getOriginal('shipping_fee'))).' → '.($order->shipping_fee === null ? '-' : Rupiah::format((string) $order->shipping_fee))
                : '';
            $this->orderEvent($order, $actor, 'details_updated', 'Diubah: '.OnlineOrderLabels::fields(array_keys($order->getDirty())).$shipping.($benefit ? ' · gratis ('.$benefit.')' : ''));
            if ($droppedPrice) {
                $this->orderEvent($order, $actor, 'details_updated', 'Titik antar dipindah: ongkir kurir instan perlu dihitung lagi');
            }
            if ($order->lifecycle === 'awaiting_customer' && $order->hasCustomerDetails() && $order->customer_phone && $order->packaging) {
                $order->stage = OnlineOrder::STAGE_DETAILS_RECEIVED;
            }

            return true;
        });
    }

    /** MEMBER-03: like the recipient's data, the buyer is a Super Admin correction once the parcel is out or the order is closed. */
    public static function buyerEditable(OnlineOrder $order, User $actor): bool
    {
        return $order->isV2() && ((! $order->isClosed() && $order->handover_status !== 'handed_over') || Gate::forUser($actor)->allows('orders.finance'));
    }

    /**
     * MEMBER-03 (Owner 2026-12-24): who ordered (Pemesan), apart from the recipient; no number = the recipient ordered.
     * Staff read it from the chat, so the number is proven from here on. The order moves to that customer, and Qammaris App
     * moves its points and stamps when it reads the new number.
     */
    public function setBuyer(OnlineOrder $order, int $revision, User $actor, ?string $name, ?string $phone): OnlineOrder
    {
        abort_unless($actor->exists && Gate::forUser($actor)->allows('orders.manage'), 403);
        if ($phone !== null && PhoneNumber::normalize($phone) === null) {
            throw new OrderValidationFailed('Isi nomor WhatsApp yang valid, misalnya 08…', ['buyer_phone' => 'Tidak valid']);
        }
        $buyer = ['buyer_name' => $phone === null ? null : $name, 'buyer_phone' => $phone];
        // The App is asked before the order is locked; inside, the answer comes from the cache.
        $this->members->primePaperbag($order, $buyer);

        return $this->mutateV2($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $buyer): bool {
            if (! self::buyerEditable($order, $actor)) {
                throw new OrderActionNotAllowed('Pemesan tidak dapat diubah setelah pesanan diserahkan atau ditutup. Hubungi Super Admin.');
            }
            $before = MemberBenefits::memberPhone($order);
            $order->fill($buyer);
            $order->keepBuyerApart();
            $after = MemberBenefits::memberPhone($order);
            if ($after === null) {
                throw new OrderValidationFailed('Isi nomor WhatsApp pemesan.', ['buyer_phone' => 'Wajib']);
            }
            // Points stay with their member: any other number has to wait for Lepas.
            if ($after !== $before && $order->holdsMemberRedemption() && ! MemberBenefits::sameNumber($order->memberRedemption()?->details ?? [], $after)) {
                throw new InvalidOrderTransition(MemberRedemptions::releaseRefusal($order) === null ? MemberRedemptions::LOCKS_BUYER : MemberRedemptions::LOCKS_BUYER_FOR_GOOD);
            }
            $order->member_phone_proof = MemberBenefits::phoneHash($after);
            if ($after !== $before) {
                // ORD-05: the order belongs to the buyer; the saved address of the previous customer is not theirs.
                $order->customer_id = null;
                $order->customer_address_id = null;
            }
            $this->customers->link($order, $actor);
            if (! $order->isDirty()) {
                return false;
            }
            // No name or number in the history: it outlives a deleted customer.
            $this->orderEvent($order, $actor, 'buyer_updated', match (true) {
                $after === $before && ! $order->isDirty(['buyer_name', 'buyer_phone']) => 'Nomor pemesan cocok dengan chat',
                $order->hasOtherBuyer() => 'Pemesan beda dengan penerima',
                default => 'Pemesan sama dengan penerima',
            });

            return true;
        });
    }

    /**
     * ORD-26 (Owner 2026-11-16, A): staff use a priced option (instant to the pin, J&T to the postcode) as the
     * ongkir, with the same discount as the checkout. Recorded with its old and new value like any ongkir change.
     */
    public function priceByAdmin(OnlineOrder $order, int $revision, User $actor, array $quote): OnlineOrder
    {
        abort_unless($actor->exists && Gate::forUser($actor)->allows('orders.manage'), 403);

        return $this->mutateV2($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $quote): bool {
            if (! $order->staffPricesShipping() || ! Gate::forUser($actor)->allows('orders.charge-shipping', $order)) {
                throw new OrderActionNotAllowed('Ongkir pesanan ini tidak bisa dihitung otomatis lagi (sudah ada pembayaran, kurir dipesan, atau ongkir dari checkout).');
            }
            $before = $order->shipping_fee === null ? '-' : Rupiah::format((string) $order->shipping_fee);
            $order->applyShippingQuote($quote, null, 'staff');
            $this->orderEvent($order, $actor, 'details_updated', 'Ongkir dihitung otomatis: '.$quote['label'].' · ongkir '.$before.' → '
                .(($benefit = $order->shippingBenefitLabel()) ? 'Gratis ('.$benefit.')' : Rupiah::format((string) $order->shipping_fee)));

            return true;
        });
    }

    /** New customer link (7 days); the old link stops working immediately. Returns the raw token. */
    public function regenerateCustomerLink(OnlineOrder $order, User $actor): string
    {
        abort_unless($actor->exists && Gate::forUser($actor)->allows('orders.manage'), 403);
        $token = Str::random(40);
        $this->mutateV2($order, null, $actor, function (OnlineOrder $order) use ($actor, $token): bool {
            $order->customer_token_hash = OnlineOrder::tokenHash($token);
            $order->customer_token_encrypted = $token;
            $order->customer_link_expires_at = now()->addDays(OnlineOrder::CUSTOMER_LINK_DAYS);
            // ORD-34: no browser's Pesanan Saya keeps this order under the old link.
            CustomerOrderHistory::forgetOrder($order);
            $this->orderEvent($order, $actor, 'link_regenerated', 'Link customer');

            return true;
        });

        return $token;
    }
}
