<?php

namespace App\Models;

use App\Actions\Orders\MemberBenefits;
use App\Actions\Orders\ShippingQuotes;
use App\Support\DeliveryPin;
use App\Support\OnlineOrderLegacyState;
use App\Support\OnlineOrderMoney;
use App\Support\OnlineOrderStepper;
use App\Support\OnlineOrderV2State;
use App\Support\OrderApi\OrderWebhookOutbox;
use App\Support\PhoneNumber;
use App\Support\Rupiah;
use App\Support\Wilayah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class OnlineOrder extends Model
{
    public const STAGE_AWAITING_CUSTOMER = 'awaiting_customer';

    public const STAGE_DETAILS_RECEIVED = 'details_received';

    public const STAGE_PAID = 'paid';

    public const STAGE_SHIPPED = 'shipped';

    public const STAGE_COMPLETED = 'completed';

    public const STAGE_CANCELLED = 'cancelled';

    public const FULFILLMENTS = [
        'pickup' => 'Ambil di toko',
        'local_delivery' => 'Pengiriman Dalam Kota',
        'intercity' => 'Kirim ke luar kota',
    ];

    public const PACKAGING = ['paperbag' => 'Pakai paperbag', 'no_paperbag' => 'Tanpa paperbag'];

    public const COURIERS = ['maxim' => 'Maxim', 'gosend' => 'GoSend', 'grab' => 'GrabExpress', 'jnt' => 'J&T', 'other' => 'Kurir lain'];

    public const PAYMENT_METHODS = ['transfer' => 'Transfer bank', 'qris' => 'QRIS', 'cash' => 'Tunai'];

    public const SHIPPING_PAYERS = [
        'added_to_transfer' => 'Ditambahkan ke pembayaran customer',
        'cash_to_driver' => 'Customer bayar langsung ke driver',
        'store_free' => 'Gratis ongkir (ditanggung toko)',
    ];

    // ORD-10: "Metode pembayaran ongkir" the customer picks for a local courier; stored as shipping_payer.
    public const CUSTOMER_SHIPPING_PAYMENTS = [
        'added_to_transfer' => 'Sekalian transfer',
        'cash_to_driver' => 'Bayar langsung ke driver',
    ];

    public const DRIVER_FUNDING = [
        'cashier_cash' => 'Ambil cash kasir',
        'owner_gopay' => 'Admin kirim ke GoPay staf',
        'staff_advance' => 'Staf talangi dulu, lalu diganti',
    ];

    public const BOOKERS = ['admin' => 'Saya (admin) yang pesan', 'staff' => 'Minta staf pesankan'];

    public const CUSTOMER_LINK_DAYS = 7;

    protected $fillable = [
        'customer_name', 'customer_phone', 'buyer_name', 'buyer_phone', 'fulfillment', 'address', 'postcode', 'wilayah_kode', 'location_url', 'packaging',
        'customer_note', 'courier', 'courier_booked_by', 'tracking_number', 'shipping_fee', 'shipping_payer',
        'driver_funding', 'payment_method', 'recorded_in_majoo', 'staff_note',
    ];

    protected $hidden = ['customer_token_hash', 'customer_token_encrypted', 'staff_token_hash', 'staff_token_encrypted', 'shipping_quote', 'courier_booking', 'member_redemption_pending', 'member_phone_proof'];

    protected $casts = [
        'customer_token_encrypted' => 'encrypted',
        'staff_token_encrypted' => 'encrypted',
        'customer_link_expires_at' => 'datetime',
        'shipping_fee' => 'decimal:2',
        'shipping_estimate' => 'decimal:2',
        'shipping_quote' => 'array',
        'courier_booking' => 'array',
        'payment_due_at' => 'datetime',
        'packaging_fee' => 'decimal:2',
        'staff_advance_amount' => 'decimal:2',
        'staff_reimbursed_at' => 'datetime',
        'recorded_in_majoo' => 'boolean',
        'revision' => 'integer',
        'closed_at' => 'datetime',
        'payment_confirmed_at' => 'datetime',
        'jnt_pickup_requested_at' => 'datetime',
        'jnt_picked_up_at' => 'datetime',
        'handed_over_at' => 'datetime',
        'delivered_at' => 'datetime',
        'refund_due_amount' => 'decimal:2',
        'refund_decided_at' => 'datetime',
        'packed_items' => 'array',
        'courier_requested_at' => 'datetime',
        'keep_until' => 'datetime',
        'keep_stock_confirmed_at' => 'datetime',
        'member_redemption_pending' => 'array',
    ];

    public const STATE_LEGACY = 'legacy';

    public const STATE_V2 = 'v2';

    protected static function booted(): void
    {
        static::creating(function (OnlineOrder $order): void {
            $order->public_id ??= (string) Str::ulid();
            $order->source ??= 'whatsapp';
            $order->state_model ??= self::STATE_LEGACY;
        });

        // V2 order changed (new or new revision): tell the App through the outbox (ORD-02e, contract §12).
        static::created(function (OnlineOrder $order): void {
            if ($order->isV2()) {
                OrderWebhookOutbox::record($order);
            }
        });
        static::updated(function (OnlineOrder $order): void {
            if ($order->isV2() && $order->wasChanged('revision')) {
                OrderWebhookOutbox::record($order);
            }
        });

        // ORD-33: a kelurahan from the list writes its own kelurahan, kecamatan and postcode (never the browser's).
        static::saving(function (OnlineOrder $order): void {
            if ($order->isDirty('wilayah_kode') && ($place = Wilayah::find($order->wilayah_kode)) !== null) {
                $order->subdistrict = mb_substr($place['kelurahan'], 0, 80);
                $order->district = mb_substr($place['kecamatan'], 0, 80);
                $order->postcode = $place['kodepos'] ?? $order->postcode;
            }
        });

        static::saving(fn (OnlineOrder $order) => $order->keepBuyerApart());

        // Legacy rows: ORD-01 screens drive `stage` and the ORD-02 dimensions follow it one way.
        // V2 rows: the V2 operations drive the dimensions and `stage` is derived from them.
        static::saving(function (OnlineOrder $order): void {
            if ($order->state_model === self::STATE_V2) {
                OnlineOrderV2State::normalize($order);

                return;
            }
            $order->forceFill(OnlineOrderLegacyState::dimensions($order->getAttributes(), fn () => now()));
            $basePayment = $order->payment_status;

            if ($order->isDirty('stage') && $order->refund_due_amount === null) {
                // ORD-01 has no refund records, so a cancel after payment is flagged for reconciliation, never assumed.
                if ($order->stage === self::STAGE_CANCELLED && $basePayment === 'paid') {
                    $order->refund_status = 'needs_reconciliation';
                } elseif ($order->getOriginal('stage') === self::STAGE_CANCELLED && $order->refund_status === 'needs_reconciliation') {
                    $order->refund_status = null;
                }
            }
            OnlineOrderMoney::apply($order, $basePayment);
        });
    }

    /** A URL names an order by its row number, or by what people and the App know it by: QAM-0091, or its public id. */
    public function resolveRouteBinding($value, $field = null)
    {
        return $field !== null || ctype_digit((string) $value) ? parent::resolveRouteBinding($value, $field)
            : $this->newQuery()->where('code', strtoupper($value))->orWhere('public_id', strtoupper($value))->first();
    }

    public function isV2(): bool
    {
        return $this->state_model === self::STATE_V2;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(OnlineOrderClaim::class);
    }

    public function costs(): HasMany
    {
        return $this->hasMany(OnlineOrderCost::class)->orderBy('id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(OnlineOrderAdjustment::class)->orderBy('id');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(OnlineOrderChangeRequest::class)->orderBy('id');
    }

    /** Contract keep status: an active keep past its deadline is `expired` (needs action, never auto-cancelled). */
    public function keepState(): ?string
    {
        if ($this->keep_status === 'active' && $this->keep_until !== null && $this->keep_until->isPast()) {
            return 'expired';
        }

        return $this->keep_status;
    }

    public function issues(): HasMany
    {
        return $this->hasMany(OnlineOrderIssue::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OnlineOrderPayment::class)->orderBy('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OnlineOrderItem::class)->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OnlineOrderEvent::class)->orderBy('created_at')->orderBy('id');
    }

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByCustomerToken(string $token): ?self
    {
        return self::query()->where('customer_token_hash', self::tokenHash($token))->first();
    }

    public static function findByStaffToken(string $token): ?self
    {
        return self::query()->where('staff_token_hash', self::tokenHash($token))->first();
    }

    /**
     * Ordered steps for this order's fulfillment. Owner keeps manual tracking short: "Dikirim" means the
     * driver/J&T is booked and the parcel leaves; pickup goes straight from paid to collected.
     */
    public function steps(): array
    {
        $steps = [self::STAGE_AWAITING_CUSTOMER, self::STAGE_DETAILS_RECEIVED, self::STAGE_PAID];
        if ($this->fulfillment !== 'pickup') {
            $steps[] = self::STAGE_SHIPPED;
        }
        $steps[] = self::STAGE_COMPLETED;

        return $steps;
    }

    public function nextStage(): ?string
    {
        if ($this->stage === self::STAGE_CANCELLED) {
            return null;
        }
        $steps = $this->steps();
        $index = array_search($this->stage, $steps, true);

        return $index === false ? null : ($steps[$index + 1] ?? null);
    }

    public function stepIndex(?string $stage = null): int
    {
        $index = array_search($stage ?? $this->stage, $this->steps(), true);

        return $index === false ? -1 : $index;
    }

    public function isClosed(): bool
    {
        return in_array($this->stage, [self::STAGE_COMPLETED, self::STAGE_CANCELLED], true);
    }

    /**
     * WEB-03 QC: a payment entry stays once the order is Selesai, handed over or has a Biteship driver booked. Without it
     * the order would be unpaid with no Pembayaran step left to record a payment in. Refund entries can always be undone.
     */
    public function paymentEntriesLocked(): bool
    {
        return $this->lifecycle === 'completed'
            || ($this->lifecycle === 'active' && ($this->handover_status === 'handed_over' || $this->biteshipBusy()));
    }

    /**
     * WEB-03: a refund decision takes the order out of "Lunas", and packing, handover and Selesai all need Lunas. So it
     * is only for an order that has ended (batal, selesai); before that a price change goes through Ubah pesanan or
     * Penyesuaian harga, and an overpayment through "Sudah dikembalikan".
     */
    public function refundDecidable(): bool
    {
        return in_array($this->lifecycle, ['cancelled', 'completed'], true);
    }

    public function hasCustomerDetails(): bool
    {
        return $this->customer_name !== null && $this->fulfillment !== null;
    }

    /**
     * MEMBER-03 (Owner 2026-12-24): the buyer (Pemesan) ordered and pays: member benefits, points, chats and order notices
     * are theirs. The recipient (Penerima, `customer_*`) gets the parcel: courier, label and address. The buyer is stored
     * only while it is someone else.
     */
    public function hasOtherBuyer(): bool
    {
        return $this->buyer_phone !== null;
    }

    public function buyerPhone(): ?string
    {
        return $this->buyer_phone ?? $this->customer_phone;
    }

    /** What to call the buyer next to the recipient's name: a name or a number, null when it would repeat the recipient. */
    public function otherBuyerLabel(): ?string
    {
        $name = trim((string) $this->buyer_name);

        return match (true) {
            ! $this->hasOtherBuyer(), $name !== '' && mb_strtolower($name) === mb_strtolower(trim((string) $this->customer_name)) => null,
            default => $name !== '' ? $name : PhoneNumber::local($this->buyer_phone),
        };
    }

    /** Null while only the buyer's number is known. */
    public function buyerName(): ?string
    {
        return $this->hasOtherBuyer() ? $this->buyer_name : $this->customer_name;
    }

    /**
     * MEMBER-03: the number before a change stays the buyer's when someone else becomes the recipient, and a buyer who is the
     * recipient is not stored. Every save applies it; a change that needs the member number before the save calls it right
     * after filling the order.
     *
     * @param  bool  $another  someone else is the recipient now (`MemberBenefits::changeRecipient`); without it only a number
     *                         that was matched with the chat stays
     */
    public function keepBuyerApart(bool $another = false): void
    {
        if (! $this->isDirty(['customer_phone', 'buyer_name', 'buyer_phone'])) {
            return;
        }
        $before = PhoneNumber::normalize($this->getOriginal('customer_phone'));
        if ($before !== null && $this->customer_phone !== null && ! $this->hasOtherBuyer() && ! $this->isDirty(['buyer_phone', 'member_phone_proof'])
            && ($another || $this->member_phone_proof === MemberBenefits::phoneHash($before))) {
            $this->buyer_name = $this->getOriginal('customer_name');
            $this->buyer_phone = $before;
        }
        $buyer = PhoneNumber::normalize($this->buyer_phone);
        $apart = $buyer !== null && $buyer !== PhoneNumber::normalize($this->customer_phone);
        $this->buyer_name = $apart ? $this->buyer_name : null;
        $this->buyer_phone = $apart ? $buyer : null;
    }

    /** Customers may correct their own data until payment is confirmed; a website checkout waits for the chat (ORD-04). */
    public function customerCanEdit(): bool
    {
        return $this->lifecycle !== 'draft' && in_array($this->stage, [self::STAGE_AWAITING_CUSTOMER, self::STAGE_DETAILS_RECEIVED], true);
    }

    /**
     * ORD-10: the customer link sets "Metode pembayaran ongkir" while no money has come in (a partial payment keeps
     * payment_status unpaid, but the total is then fixed), the store has not made the ongkir free, and the form is
     * applied directly rather than sent as a change request.
     */
    public function customerSetsShippingPayment(): bool
    {
        // ORD-13: ongkir priced at checkout is part of the transfer; paying the driver would bypass the locked price.
        return $this->isV2() && $this->lifecycle !== 'draft' && $this->shipping_payer !== 'store_free' && $this->shipping_quote === null
            && ($this->lifecycle === 'awaiting_customer' || ($this->customerCanEdit() && $this->preparation_status === 'not_started'))
            && OnlineOrderMoney::totals($this)['received'] === 0;
    }

    /**
     * ORD-13 (Owner 2026-11-11): a website order may be paid before staff confirm it when nothing needs checking:
     * the total is final and every product is a single unit ("Tersedia" says one exists, not how many).
     * STOCK-02: lines of App-linked products count as checked at any quantity (STOCK-01 checked them at checkout).
     */
    public function payableBeforeConfirmation(): bool
    {
        return $this->isV2() && $this->source === 'website' && $this->lifecycle === 'draft'
            && (bool) config('orders.shipping_quotes.enabled') && OnlineOrderStepper::totalIsFinal($this)
            && $this->items->every(fn (OnlineOrderItem $item) => ! $item->needsStockCheck());
    }

    /**
     * ORD-14: a store-booked instant courier with the customer's checkout pin can be booked through Biteship.
     * Card #209: never to a pin on the store itself (an older order may still hold one).
     */
    public function biteshipBookable(): bool
    {
        return $this->isV2() && $this->fulfillment === 'local_delivery' && $this->courier_booking_responsibility === 'store'
            && $this->handover_status === 'pending' && $this->deliveryPin() !== null && ! $this->pinAtStore();
    }

    /** Card #209: the delivery pin lies on the store, so no courier may be priced or booked to it. */
    public function pinAtStore(): bool
    {
        return DeliveryPin::atStore($this->deliveryPin());
    }

    /**
     * Card #209 (Owner 2026-12-06): the admin forms require a readable delivery pin for Pengiriman Dalam Kota while a
     * courier can still be sent to it. Not once a courier is booked or the parcel is handed over, and not for a
     * closed order, so correcting such an order never fails on its pin.
     */
    public function pinStillMatters(): bool
    {
        return $this->isV2() && (bool) config('orders.shipping_quotes.enabled') && $this->handover_status === 'pending'
            && in_array($this->lifecycle, ['draft', 'awaiting_customer', 'active'], true)
            && in_array($this->courier_status, [null, 'unassigned', 'not_needed'], true) && ! $this->biteshipBusy();
    }

    /**
     * Owner 2026-12-06 (PR #210): when the customer books their own courier the store sends no driver, so the admin
     * forms leave the pin optional. Back to "Toko", it is required again, and Biteship booking keeps its own gate.
     */
    public function staffFormNeedsPin(): bool
    {
        return $this->pinStillMatters() && ! $this->customerBooksCourier();
    }

    public function customerBooksCourier(): bool
    {
        return $this->fulfillment === 'local_delivery' && $this->courier_booking_responsibility === 'customer';
    }

    /** The delivery pin is part of the order forms: V2 orders with courier prices and Biteship booking switched on. */
    public static function pinsDeliveries(): bool
    {
        return (bool) config('orders.shipping_quotes.enabled') && (bool) config('orders.v2_enabled');
    }

    /**
     * ORD-13/ORD-20: where the driver goes. The checkout pin of an instant quote; otherwise a pin the customer set on
     * the order link, or a Google Maps link with coordinates staff saved, inside the Palu service area.
     *
     * @return array{latitude: float, longitude: float}|null
     */
    public function deliveryPin(): ?array
    {
        $quote = $this->shipping_quote ?? [];
        // ORD-26: a price chosen after the order was made saved its pin in location_url too, where staff may move it.
        if (($quote['kind'] ?? null) === 'instant' && ! isset($quote['chosen_by']) && is_numeric($quote['destination']['latitude'] ?? null) && is_numeric($quote['destination']['longitude'] ?? null)) {
            return ['latitude' => (float) $quote['destination']['latitude'], 'longitude' => (float) $quote['destination']['longitude']];
        }

        return self::pinFromUrl($this->location_url);
    }

    /** ORD-20: coordinates from a plain Google Maps link ("…google.com/maps?q=-0.9,119.87"); short links have none. */
    public static function pinFromUrl(?string $url): ?array
    {
        if (! is_string($url) || ! preg_match('~^https://(?:www\.|maps\.)?google\.com/(?:maps/?)?\?q=(-?\d{1,2}(?:\.\d{1,8})?),\s*(-?\d{1,3}(?:\.\d{1,8})?)$~', trim($url), $match)) {
            return null;
        }
        [$latitude, $longitude] = [(float) $match[1], (float) $match[2]];
        $area = config('orders.shipping_quotes.service_area');
        if ($latitude < $area['south'] || $latitude > $area['north'] || $longitude < $area['west'] || $longitude > $area['east']) {
            return null;
        }

        return ['latitude' => $latitude, 'longitude' => $longitude];
    }

    /** ORD-20: the customer may place (or move) the delivery pin on the order link until a courier is on the way. */
    public function customerCanSetPin(): bool
    {
        return $this->isV2() && $this->fulfillment === 'local_delivery' && $this->handover_status === 'pending'
            && in_array($this->lifecycle, ['draft', 'awaiting_customer', 'active'], true)
            && ($this->shipping_quote['kind'] ?? null) !== 'instant'
            && $this->courier_status === 'unassigned' && ! $this->biteshipBusy();
    }

    /**
     * ORD-26 (Owner 2026-11-16): like the checkout, the order link asks the address first and then shows every way to
     * receive with its price, while the customer's details still apply directly, nothing is paid, no courier is on
     * the way, and staff have not set the ongkir by hand or made it free (a checkout price stays as it was).
     */
    public function customerPicksShipping(): bool
    {
        return $this->isV2() && ShippingQuotes::pricesOrders() && $this->handover_status === 'pending'
            && ($this->lifecycle === 'awaiting_customer' || ($this->customerCanEdit() && $this->preparation_status === 'not_started'))
            && in_array($this->courier_status, [null, 'unassigned', 'not_needed'], true) && ! $this->biteshipBusy()
            && $this->shipping_payer !== 'store_free'
            && ($this->shipping_fee === null || isset($this->shipping_quote['chosen_by']))
            && OnlineOrderMoney::totals($this)['received'] === 0;
    }

    /**
     * ORD-13/ORD-26: a priced courier option becomes the order's ongkir, part of the transfer, with its destination:
     * the kecamatan and postcode of the area ("Makassar, Makassar, Sulawesi Selatan. 90141"), and for an instant
     * courier the pin. `chosenBy` marks a price chosen after the order was made (order link or staff).
     */
    public function applyShippingQuote(array $quote, ?string $areaLabel = null, ?string $chosenBy = null): void
    {
        $this->shipping_fee = Rupiah::decimal($quote['charged'] * 100);
        $this->shipping_payer = 'added_to_transfer';
        $this->shipping_estimate = Rupiah::decimal($quote['price'] * 100);
        $this->shipping_estimate_source = 'api';
        $this->shipping_quote = array_intersect_key($quote, array_flip(['kind', 'provider', 'label', 'service', 'eta', 'price', 'charged', 'discount', 'percent', 'destination', 'weight_grams', 'quoted_at']))
            + ($chosenBy ? ['chosen_by' => $chosenBy] : [])
            // MEMBER-01: which tier made the ongkir free and what it waived; the member's number is not copied here.
            + (isset($quote['benefit']) ? ['benefit' => array_intersect_key($quote['benefit'], array_flip(['kind', 'tier', 'label', 'min_spend', 'waived']))] : []);
        $this->setDestinationArea($quote['destination']['area_label'] ?? $areaLabel);
        // The pin replaces the Sharelok: staff group message, App and recipient details all use location_url.
        if (isset($quote['destination']['latitude'], $quote['destination']['longitude'])) {
            $this->location_url = 'https://www.google.com/maps?q='.$quote['destination']['latitude'].','.$quote['destination']['longitude'];
        }
    }

    /** MEMBER-01: "Benefit Gold" while the ongkir is still the free one a member tier gave at checkout. */
    public function shippingBenefitLabel(): ?string
    {
        $label = $this->shipping_quote['benefit']['label'] ?? null;

        return is_string($label) && $this->shipping_payer === 'added_to_transfer' && $this->shipping_fee !== null
            && Rupiah::minorUnits((string) $this->shipping_fee) === 0 ? $label : null;
    }

    /**
     * ORD-26 (Owner 2026-11-16, A): staff price an order they filled themselves with the same Biteship prices and
     * discount as the checkout: an instant courier to the pin, or J&T to the kelurahan's Biteship area (ORD-33; the
     * postcode for an older order without one). Only before any payment, before
     * a courier is booked, and never over a checkout price or a free delivery.
     */
    public function staffPricesShipping(): bool
    {
        return $this->isV2() && ShippingQuotes::pricesOrders() && $this->handover_status === 'pending'
            && in_array($this->lifecycle, ['awaiting_customer', 'active'], true)
            && in_array($this->courier_status, [null, 'unassigned', 'not_needed'], true) && ! $this->biteshipBusy()
            && $this->shipping_payer !== 'store_free' && ($this->shipping_quote === null || isset($this->shipping_quote['chosen_by']))
            && OnlineOrderMoney::totals($this)['received'] === 0
            && (($this->fulfillment === 'local_delivery' && $this->deliveryPin() !== null)
                || ($this->fulfillment === 'intercity' && ($this->wilayah_kode !== null || preg_match('/^[0-9]{5}$/', (string) $this->postcode) === 1)));
    }

    /**
     * ORD-26: staff may move the pin in Data penerima while the link may ask for it, and also after a price chosen on
     * the link or by staff (moving it drops that price, to be chosen again). A checkout price keeps its pin.
     */
    public function staffCanMovePin(): bool
    {
        return $this->customerFormAsksPin() || (isset($this->shipping_quote['chosen_by']) && $this->isV2()
            && $this->handover_status === 'pending' && in_array($this->courier_status, ['unassigned', 'not_needed'], true) && ! $this->biteshipBusy());
    }

    /** The kecamatan and postcode of a Biteship area label ("Makassar, Makassar, Sulawesi Selatan. 90141"). */
    public function setDestinationArea(?string $label): void
    {
        // ORD-33: a kelurahan picked from the list is more precise than the Biteship area's kecamatan and postcode.
        if ($this->wilayah_kode !== null) {
            return;
        }
        if (preg_match('/^([^,]+),.*?(\d{5})$/u', (string) $label, $area)) {
            $this->district = mb_substr(trim($area[1]), 0, 80);
            $this->postcode = $area[2];
        }
    }

    /** ORD-26: a price chosen on the link or by staff is dropped again (pickup, ongkir by admin, or a moved pin). */
    public function dropChosenShippingQuote(): void
    {
        if (! isset($this->shipping_quote['chosen_by'])) {
            return;
        }
        $this->shipping_quote = null;
        $this->shipping_fee = null;
        $this->shipping_payer = null;
        $this->shipping_estimate = null;
        $this->shipping_estimate_source = null;
    }

    /**
     * ORD-23 (Owner 2026-11-15): the order link's form asks for the delivery pin with "Pengiriman Dalam Kota", so a
     * WhatsApp order can be booked through Biteship like a website order. Not for a website instant order (its
     * checkout pin priced the ongkir) or once a courier is on the way.
     */
    public function customerFormAsksPin(): bool
    {
        return $this->isV2() && (bool) config('orders.shipping_quotes.enabled') && $this->handover_status === 'pending'
            && in_array($this->lifecycle, ['awaiting_customer', 'active'], true)
            && ($this->shipping_quote['kind'] ?? null) !== 'instant'
            // "not_needed": no delivery chosen yet (a new WhatsApp order), so no courier either.
            && in_array($this->courier_status, ['unassigned', 'not_needed'], true) && ! $this->biteshipBusy();
    }

    /** #250: shown when a change would raise what the customer owes once the goods are out or a driver is booked. */
    public const CHARGES_LOCKED = 'Barang sudah diserahkan atau kurir Biteship sudah dipesan, jadi tagihan tidak bisa naik lagi.';

    /**
     * #250: once the goods are handed over, or a Biteship driver is booked and may pick them up, nothing asks for
     * payment again. A higher bill would leave the order handed over and unpaid, never Selesai. So the total may
     * still go down (Potongan) but never up: Tambahan, Ubah pesanan, paperbag, ongkir, change requests.
     */
    public function chargesLocked(): bool
    {
        return $this->handover_status === 'handed_over' || $this->biteshipBusy();
    }

    /** ORD-14: a Biteship driver is booked, or a booking started less than two minutes ago is still waiting for Biteship. */
    public function biteshipBusy(): bool
    {
        $booking = $this->courier_booking ?? [];

        return ($booking['state'] ?? null) === 'active'
            || (($booking['state'] ?? null) === 'booking' && now()->getTimestamp() - (int) ($booking['started_at'] ?? 0) < 120);
    }

    /**
     * Card #209 (Owner 2026-12-06): while a Biteship driver is on the order, pickup and receipt are recorded only by
     * Biteship's own status (webhook or "Perbarui status"), never by hand. Over once Biteship itself gave up on the
     * delivery (returned, cancelled, ...): nothing automatic follows then.
     */
    public function biteshipTracksDelivery(): bool
    {
        return $this->biteshipBusy()
            && ! in_array($this->courier_booking['status'] ?? null, ['returned', 'disposed', 'cancelled', 'rejected', 'courier_not_found'], true);
    }

    /**
     * ORD-04/ORD-13: the customer page shows how to pay: final total that points and vouchers cannot change anymore,
     * unpaid, and confirmed or payable before confirmation.
     */
    public function customerCanPay(): bool
    {
        return $this->isV2() && $this->payment_status !== 'paid' && OnlineOrderStepper::totalIsFinal($this) && $this->totalIsCertain()
            && ($this->lifecycle === 'active' || $this->payableBeforeConfirmation());
    }

    /** ORD-10: shipping payer from the customer's form: their choice for a local courier, always the transfer for J&T. */
    public static function customerShippingPayer(?string $fulfillment, ?string $choice): ?string
    {
        return match ($fulfillment) {
            'local_delivery' => array_key_exists((string) $choice, self::CUSTOMER_SHIPPING_PAYMENTS) ? $choice : null,
            'intercity' => 'added_to_transfer',
            default => null,
        };
    }

    public function customerLinkUsable(): bool
    {
        if ($this->stage === self::STAGE_AWAITING_CUSTOMER) {
            return $this->customer_link_expires_at->isFuture();
        }

        return $this->closed_at === null || $this->closed_at->gt(now()->subDays(30));
    }

    public function staffLinkUsable(): bool
    {
        // D6: V2 orders are handled by signed-in staff in the Admin PWA (and later the App), never by a bearer link.
        if ($this->isV2()) {
            return false;
        }

        return $this->closed_at === null || $this->closed_at->gt(now()->subDays(7));
    }

    public function stageLabel(?string $stage = null): string
    {
        $stage ??= $this->stage;
        $pickup = $this->fulfillment === 'pickup';
        $jnt = $this->courier === 'jnt';

        return match ($stage) {
            self::STAGE_AWAITING_CUSTOMER => 'Menunggu data customer',
            self::STAGE_DETAILS_RECEIVED => 'Data diterima',
            self::STAGE_PAID => 'Dibayar',
            self::STAGE_SHIPPED => $jnt ? 'Dikirim via J&T' : 'Dikirim',
            self::STAGE_COMPLETED => $pickup ? 'Sudah diambil' : 'Diterima',
            self::STAGE_CANCELLED => 'Dibatalkan',
            default => $stage,
        };
    }

    public function subtotal(): string
    {
        return Rupiah::sum($this->items->map(fn (OnlineOrderItem $item) => $item->lineTotal())->all());
    }

    /** ORD-04: paperbag charge for this order (snapshot; 0 without paperbag or for older orders). */
    public function packagingFee(): string
    {
        return Rupiah::decimal(Rupiah::minorUnits($this->packaging_fee ?? '0'));
    }

    /** PAPERBAG-01: "Benefit Gold" when the member's tier made the paperbag free. */
    public function packagingBenefitLabel(): ?string
    {
        return $this->packaging === 'paperbag' && $this->packaging_benefit !== null ? MemberBenefits::label($this->packaging_benefit) : null;
    }

    /** Shipping is only part of the customer's payment when it was added to the transfer. */
    public function customerTotal(): string
    {
        $cents = Rupiah::minorUnits($this->subtotal()) + Rupiah::minorUnits($this->packagingFee());
        if ($this->shipping_payer === 'added_to_transfer' && $this->shipping_fee !== null) {
            $cents += Rupiah::minorUnits($this->shipping_fee);
        }
        $cents += $this->approvedAdjustmentCents();

        return Rupiah::decimal($cents);
    }

    /** MEMBER-02 step 4: the locked discount for a member's points and App vouchers, when the order holds one. */
    public function memberRedemption(): ?OnlineOrderAdjustment
    {
        return $this->exists ? $this->adjustments->first(fn (OnlineOrderAdjustment $adjustment) => $adjustment->isMemberRedemption() && $adjustment->status === 'approved') : null;
    }

    /** MEMBER-02 step 4: points or vouchers are on the order, or a request to the App is still unanswered. */
    public function holdsMemberRedemption(): bool
    {
        return $this->member_redemption_pending !== null || $this->memberRedemption() !== null;
    }

    /**
     * MEMBER-03: the App's answer about points and vouchers can no longer change what the customer owes. Giving back what
     * never came off the total changes nothing, so such a request does not hold up a payment (packing still waits for it).
     * Nobody owes anything for a closed order, whatever request it still carries.
     */
    public function totalIsCertain(): bool
    {
        return $this->member_redemption_pending === null || $this->isClosed()
            || ($this->member_redemption_pending['action'] === 'release' && $this->memberRedemption() === null);
    }

    /** MEMBER-03: points and vouchers took off the whole final total, so there is nothing to pay and no payment follows. */
    public function coveredByPoints(): bool
    {
        $member = $this->memberRedemption();

        return $member !== null && Rupiah::minorUnits($member->amount) < 0 && OnlineOrderStepper::totalIsFinal($this)
            && Rupiah::minorUnits($this->customerTotal()) === 0;
    }

    /** "Lunas dengan poin & voucher": settled, without a payment method to name. */
    public function paidWithPoints(): bool
    {
        return $this->payment_status === 'paid' && $this->coveredByPoints();
    }

    /** Sum of Super Admin approved price adjustments (signed, whole cents). */
    public function approvedAdjustmentCents(): int
    {
        if (! $this->exists) {
            return 0;
        }

        return (int) $this->adjustments()->where('status', 'approved')->get(['amount'])
            ->sum(fn (OnlineOrderAdjustment $adjustment) => Rupiah::minorUnits($adjustment->amount));
    }

    /**
     * What else moved the total, as the customer reads it: the member's points and vouchers, then what the store took off
     * or added. The reason staff typed stays internal.
     *
     * @return list<array{label: string, amount: ?string}> signed decimal amounts; none while the points are not certain
     */
    public function adjustmentLines(): array
    {
        $member = $this->memberRedemption();
        $memberCents = $member ? Rupiah::minorUnits($member->amount) : 0;
        $storeCents = $this->approvedAdjustmentCents() - $memberCents;
        $certain = $this->totalIsCertain();

        return array_values(array_filter([
            $member || ! $certain ? ['label' => OnlineOrderAdjustment::MEMBER_REDEMPTION_LABEL, 'amount' => $certain ? Rupiah::decimal($memberCents) : null] : null,
            $storeCents !== 0 ? ['label' => $storeCents < 0 ? 'Potongan' : 'Tambahan', 'amount' => Rupiah::decimal($storeCents)] : null,
        ]));
    }

    public function needsReimbursement(): bool
    {
        return $this->driver_funding === 'staff_advance' && $this->staff_advance_amount !== null && $this->staff_reimbursed_at === null;
    }

    public function itemSummary(): string
    {
        return $this->items->map(fn (OnlineOrderItem $item) => $item->label().' × '.$item->quantity)->implode(', ');
    }
}
