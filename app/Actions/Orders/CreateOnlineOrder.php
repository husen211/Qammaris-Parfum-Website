<?php

namespace App\Actions\Orders;

use App\Exceptions\CheckoutChanged;
use App\Exceptions\DuplicateOnlineOrderSubmission;
use App\Exceptions\MemberRedemptionUnanswered;
use App\Exceptions\OnlineOrderRejected;
use App\Exceptions\OrderValidationFailed;
use App\Exceptions\PaymentMethodMissing;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\AdminPush;
use App\Support\DeliveryPin;
use App\Support\OnlineOrderStepper;
use App\Support\Rupiah;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

class CreateOnlineOrder
{
    /**
     * @param  array<int, int>  $lines  variant ID => quantity
     * @param  array<string, mixed>|null  $customer  optional details typed by the admin from the chat
     * @param  string|null  $submissionToken  form UUID; a repeated submission returns the first order instead of a new one
     * @param  array{source?: string, customer_id?: ?int, customer_address_id?: ?int}  $options
     *                                                                                           where the order came from, and an explicitly chosen repeat customer / saved address (ORD-02d)
     * @return array{0: OnlineOrder, 1: string, 2: string} order, raw customer token, raw staff token
     *
     * @throws DuplicateOnlineOrderSubmission
     */
    public const FIXTURE_BRAND = 'E2E Sintetis';

    public const SOURCES = ['whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'website' => 'Website', 'manual' => 'Langsung/lainnya'];

    public function handle(User $actor, array $lines, ?array $customer = null, ?string $submissionToken = null, array $options = []): array
    {
        abort_unless($actor->exists && Gate::forUser($actor)->allows('orders.manage'), 403);
        if ($lines === []) {
            throw new OnlineOrderRejected('Pilih minimal satu produk.');
        }
        $this->rejectRepeatedSubmission($actor, $submissionToken);
        // PAPERBAG-01: the App is asked before the order is written; inside, the answer comes from the cache.
        $buyer = Customer::find($options['customer_id'] ?? null);
        app(MemberBenefits::class)->primePaperbag(new OnlineOrder($buyer ? self::buyer($buyer) : []), $customer ?? []);

        try {
            return $this->create($actor, $lines, $customer, $submissionToken, $options);
        } catch (UniqueConstraintViolationException $error) {
            // Two requests with the same form token raced; the loser reports the winner's order.
            $this->rejectRepeatedSubmission($actor, $submissionToken);
            throw $error;
        }
    }

    private function rejectRepeatedSubmission(User $actor, ?string $submissionToken): void
    {
        $existing = $submissionToken === null ? null
            : OnlineOrder::where('created_by', $actor->id)->where('submission_token', $submissionToken)->first();
        if ($existing) {
            throw new DuplicateOnlineOrderSubmission($existing);
        }
    }

    private function create(User $actor, array $lines, ?array $customer, ?string $submissionToken, array $options): array
    {
        return DB::transaction(function () use ($actor, $lines, $customer, $submissionToken, $options): array {
            [$repeatCustomer, $address] = $this->chosenCustomer($options);
            if ($address !== null) {
                // A confirmed saved address is copied into the order; later edits never change the saved one.
                $customer = array_merge($customer ?? [], [
                    'fulfillment' => CustomerAddress::TYPES[$address->type], 'address' => $address->address,
                    'postcode' => $address->type === 'intercity' ? $address->postcode : null,
                    // ORD-33: an older saved address has no kelurahan; then the one staff picked in the form stays.
                    'wilayah_kode' => $address->type === 'intercity' ? ($address->wilayah_kode ?? ($customer['wilayah_kode'] ?? null)) : null,
                    // ORD-23: a pin staff just placed on the map wins over the saved address's link.
                    'location_url' => ($customer['location_url'] ?? null) ?: DeliveryPin::withoutStorePin($address->location_url),
                ]);
            }
            // Admins confirm stock in the chat, so any published offer or App draft offer (ORD-12) with a valid price may be ordered.
            // Staging fixtures (never production) use draft products of the synthetic brand only.
            $fixture = ($options['fixture'] ?? false) === true && ! app()->environment('production');
            $variants = ProductVariant::with('product.brand')->active()
                ->when(! $fixture, fn ($query) => $query->whereHas('product', fn ($product) => $product->orderableByAdmin()))
                ->when($fixture, fn ($query) => $query->whereHas('product.brand', fn ($brand) => $brand->where('name', self::FIXTURE_BRAND)))
                ->whereIn('id', array_keys($lines))->get()->keyBy('id');
            if ($variants->count() !== count($lines)) {
                throw new OnlineOrderRejected('Ada produk yang tidak lagi tersedia di katalog. Pilih ulang produknya.');
            }

            $customerToken = Str::random(40);
            $staffToken = Str::random(40);
            $order = new OnlineOrder;
            $order->customer_token_hash = OnlineOrder::tokenHash($customerToken);
            $order->customer_token_encrypted = $customerToken;
            $order->staff_token_hash = OnlineOrder::tokenHash($staffToken);
            $order->staff_token_encrypted = $staffToken;
            $order->customer_link_expires_at = now()->addDays(OnlineOrder::CUSTOMER_LINK_DAYS);
            $order->stage = OnlineOrder::STAGE_AWAITING_CUSTOMER;
            $order->created_by = $actor->id;
            $order->submission_token = $submissionToken;
            $order->source = $options['source'] ?? 'whatsapp';
            // Cutover point (ADR-051): the state model is fixed when the order is created.
            $order->state_model = config('orders.v2_enabled') ? OnlineOrder::STATE_V2 : OnlineOrder::STATE_LEGACY;
            $order->save();
            $order->code = 'QAM-'.str_pad((string) $order->id, 4, '0', STR_PAD_LEFT);
            $order->save();

            foreach ($lines as $variantId => $quantity) {
                $this->addLine($order, $variants->get($variantId), $quantity);
            }
            $order->events()->create(['kind' => 'created', 'stage' => OnlineOrder::STAGE_AWAITING_CUSTOMER, 'actor_type' => 'admin', 'actor_user_id' => $actor->id]);

            if ($repeatCustomer !== null) {
                $order->customer_id = $repeatCustomer->id;
                // MEMBER-03: the chosen customer ordered. The recipient, typed now or on the link, can be someone else.
                if ($order->isV2()) {
                    $order->fill(self::buyer($repeatCustomer));
                }
                $order->customer_address_id = $address?->id;
                $address?->forceFill(['last_used_at' => now()])->save();
                $order->save();
                $order->events()->create(['kind' => 'customer_linked', 'stage' => $order->stage, 'actor_type' => 'admin', 'actor_user_id' => $actor->id, 'note' => OnlineOrderCustomers::CHOSEN]);
            }

            if ($customer !== null) {
                MemberBenefits::changeRecipient($order, $customer);
                app(MemberBenefits::class)->pricePaperbag($order);
                $order->save();
                // Complete details from the admin mean the customer never has to open the form.
                if (filled($customer['customer_name'] ?? null)) {
                    $order->stage = OnlineOrder::STAGE_DETAILS_RECEIVED;
                    $order->save();
                    $order->events()->create(['kind' => 'advance', 'stage' => OnlineOrder::STAGE_DETAILS_RECEIVED, 'actor_type' => 'admin', 'actor_user_id' => $actor->id]);
                }
                // ORD-05: without a chosen customer, the name and number are remembered automatically.
                if ($repeatCustomer === null && app(RememberCustomer::class)->link($order, $actor)) {
                    $order->save();
                }
            }

            return [$order->fresh(), $customerToken, $staffToken];
        });
    }

    /**
     * ORD-04: guest order from the website cart. Nobody is signed in, so the order has no creator; the event names
     * the customer. It starts as `draft` ("Menunggu konfirmasi website"): no App queue and no payment until Staff
     * Order confirms it after the chat. The catalog is checked again here: every line must still be published,
     * available and at the unit price the customer reviewed. A repeated checkout key returns the first order.
     *
     * @param  array<int, array{quantity: int, price: string, stock_checked?: bool}>  $lines  variant ID => reviewed quantity, unit price, App stock confirmed (STOCK-02)
     * @param  array<string, mixed>  $details  recipient, buyer's number when it is someone else, delivery, packaging, payment preference,
     *                                         and `member` when the buyer proved their number: phone, name, points, voucher_ids and
     *                                         the discount the checkout showed for them
     * @return array{0: OnlineOrder, 1: string, 2: bool, 3: ?string} order, raw customer token, created now (false: replayed
     *                                                               key), why the member's points could not be used
     *
     * @throws CheckoutChanged
     * @throws PaymentMethodMissing
     */
    public function fromWebsiteCheckout(array $lines, array $details, string $checkoutKey): array
    {
        if (! config('orders.website_checkout') || ! config('orders.v2_enabled')) {
            throw new OnlineOrderRejected('Checkout website belum aktif. Silakan pesan lewat WhatsApp.');
        }
        if ($lines === [] || ! Str::isUuid($checkoutKey)) {
            throw new OnlineOrderRejected('Keranjang kosong atau sesi checkout tidak valid.');
        }
        if ($existing = $this->checkoutReplay($checkoutKey)) {
            return $existing;
        }
        // PAPERBAG-01: the App is asked before the order is written. The lines are the goods: checked against the catalog
        // below, and a new checkout has no discounts yet.
        $goods = array_sum(array_map(fn (array $line) => Rupiah::minorUnits($line['price']) * $line['quantity'], $lines));
        $paperbagTier = ($details['packaging'] ?? null) === 'paperbag'
            ? app(MemberBenefits::class)->checkoutPaperbagTier($details['buyer_phone'] ?? $details['customer_phone'] ?? null, intdiv($goods, 100), $checkoutKey) : null;

        try {
            [$order, $customerToken] = DB::transaction(function () use ($lines, $details, $checkoutKey, $paperbagTier): array {
                $variants = ProductVariant::with('product.brand')->active()
                    ->whereHas('product', fn ($query) => $query->published())
                    ->whereIn('id', array_keys($lines))->get()->keyBy('id');
                foreach ($lines as $variantId => $line) {
                    $variant = $variants->get($variantId);
                    if (! $variant || $variant->product->effective_availability !== Product::AVAILABILITY_AVAILABLE) {
                        throw new CheckoutChanged('Ada produk yang sudah tidak tersedia. Periksa keranjang Anda.');
                    }
                    if (Rupiah::minorUnits($variant->price) <= 0 || Rupiah::minorUnits($variant->price) !== Rupiah::minorUnits($line['price'])) {
                        throw new CheckoutChanged('Harga produk berubah. Periksa ringkasan terbaru, lalu kirim lagi.');
                    }
                }

                $customerToken = Str::random(40);
                $staffToken = Str::random(40);
                $order = new OnlineOrder;
                $order->customer_token_hash = OnlineOrder::tokenHash($customerToken);
                $order->customer_token_encrypted = $customerToken;
                $order->staff_token_hash = OnlineOrder::tokenHash($staffToken);
                $order->staff_token_encrypted = $staffToken;
                $order->customer_link_expires_at = now()->addDays(OnlineOrder::CUSTOMER_LINK_DAYS);
                $order->created_by = null;
                $order->checkout_key = $checkoutKey;
                $order->source = 'website';
                $order->state_model = OnlineOrder::STATE_V2;
                $order->lifecycle = 'draft';
                $order->fill(array_intersect_key($details, array_flip(['customer_name', 'customer_phone', 'buyer_phone', 'fulfillment', 'address', 'postcode', 'packaging', 'customer_note'])));
                $discount = 0;
                // MEMBER-03: the buyer sent the code from this number, so it is proven, with or without points.
                if ($member = $details['member'] ?? null) {
                    $order->buyer_name = $order->buyer_phone !== null ? $member['name'] : null;
                    $order->member_phone_proof = MemberBenefits::phoneHash($member['phone']);
                    if ($member['points'] > 0 || $member['voucher_ids'] !== []) {
                        $order->member_redemption_pending = MemberRedemptions::customerRequest($member['points'], $member['voucher_ids']);
                        $discount = $member['discount'] * 100;
                    }
                }
                $order->packaging_benefit = $paperbagTier;
                $order->district = $details['district'] ?? null;
                $order->subdistrict = $details['subdistrict'] ?? null;
                $order->payment_preference = $details['payment_preference'] ?? null;
                $order->shipping_payer = $details['shipping_payer'] ?? null;
                // ORD-30: the pin the customer placed, also with J&T (staff see it; an instant quote sets the same point).
                if (($details['location_url'] ?? null) && $order->fulfillment !== 'pickup') {
                    $order->location_url = $details['location_url'];
                }
                // ORD-13: a courier option priced at checkout becomes the locked ongkir, part of the transfer.
                if ($shipping = $details['shipping'] ?? null) {
                    $order->applyShippingQuote($shipping, $details['area_label'] ?? null);
                }
                // ORD-30: a kelurahan picked from the list is more precise than the Biteship area's kecamatan and postcode,
                // but only the one the server matched to that area (never district and subdistrict as posted).
                if (($details['kelurahan_matched'] ?? false) === true && ($details['district'] ?? null) !== null) {
                    $order->district = $details['district'];
                    $order->postcode = $details['postcode'] ?? $order->postcode;
                    $order->wilayah_kode = $details['wilayah_kode'] ?? null;
                }
                $order->save();
                $order->code = 'QAM-'.str_pad((string) $order->id, 4, '0', STR_PAD_LEFT);
                $order->save();
                foreach ($lines as $variantId => $line) {
                    $this->addLine($order, $variants->get($variantId), $line['quantity'], (bool) ($line['stock_checked'] ?? false));
                }
                // Points and vouchers can cover the goods, but whatever else is or may still be left needs a way to pay.
                if ($order->payment_preference === null
                    && (! OnlineOrderStepper::totalIsFinal($order) || Rupiah::minorUnits($order->customerTotal()) > $discount)) {
                    throw new PaymentMethodMissing;
                }
                $order->events()->create(['kind' => 'created', 'stage' => $order->stage, 'actor_type' => 'customer', 'source' => 'customer', 'note' => 'Checkout website']);

                return [$order->fresh(), $customerToken];
            });
        } catch (UniqueConstraintViolationException $error) {
            // A double tap raced the first request; report the order that won.
            return $this->checkoutReplay($checkoutKey) ?? throw $error;
        }
        [$order, $refused] = $this->useMemberPoints($order);
        // ORD-09: tell the order team (push) only for a new order, never for a replayed checkout.
        AdminPush::newWebsiteOrder($order);

        return [$order, $customerToken, true, $refused];
    }

    /**
     * MEMBER-03: Qammaris App is asked once the order is stored, so an order is never lost because of points. Whatever goes
     * wrong here leaves the request on the order, where the order page and the command send it again.
     *
     * @return array{0: OnlineOrder, 1: ?string} the order with the App's answer, and why its points could not be used
     */
    private function useMemberPoints(OnlineOrder $order): array
    {
        if ($order->member_redemption_pending === null) {
            return [$order, null];
        }
        try {
            return app(MemberRedemptions::class)->settleForCustomer($order, first: true);
        } catch (MemberRedemptionUnanswered) {
            // Kept in the log already; the order page says that the points are still being used.
        } catch (Throwable $failure) {
            report($failure);
        }

        return [$order, null];
    }

    /** @return array{0: OnlineOrder, 1: string, 2: bool, 3: null}|null */
    private function checkoutReplay(string $checkoutKey): ?array
    {
        $order = OnlineOrder::where('checkout_key', $checkoutKey)->first();

        return $order ? [$order, $order->customer_token_encrypted, false, null] : null;
    }

    /** The agreed price is a snapshot; later catalog changes never rewrite this order. */
    private function addLine(OnlineOrder $order, ProductVariant $variant, int $quantity, bool $stockChecked = false): void
    {
        if (Rupiah::minorUnits($variant->price) <= 0) {
            throw new OnlineOrderRejected('Produk '.$variant->product->name.' belum memiliki harga yang valid.');
        }
        $order->items()->create([
            'product_id' => $variant->product_id,
            'variant_id' => $variant->id,
            'brand_name' => $variant->product->brand?->name ?? 'Brand belum diisi',
            'product_name' => $variant->product->name,
            'volume' => $variant->volume,
            'unit_price' => $variant->price,
            'quantity' => $quantity,
            // Unknown weight stays null: phase 2 needs real weights, never an assumed 1 kg.
            'weight_grams' => $variant->weight_grams,
            'stock_checked' => $stockChecked,
        ]);
    }

    /** @return array{buyer_name: string, buyer_phone: string} */
    private static function buyer(Customer $customer): array
    {
        return ['buyer_name' => $customer->name, 'buyer_phone' => $customer->phone];
    }

    /** @return array{0: ?Customer, 1: ?CustomerAddress} */
    private function chosenCustomer(array $options): array
    {
        if (isset($options['source']) && ! array_key_exists($options['source'], self::SOURCES)) {
            throw new OrderValidationFailed('Sumber pesanan tidak dikenal.', ['source' => 'Pilih WhatsApp, Instagram, Website, atau lainnya']);
        }
        $customer = isset($options['customer_id']) ? Customer::find($options['customer_id']) : null;
        if (isset($options['customer_id']) && ! $customer) {
            throw new OrderValidationFailed('Pelanggan tidak ditemukan.', ['customer_id' => 'Tidak ada']);
        }
        $address = null;
        if (isset($options['customer_address_id'])) {
            $address = $customer?->addresses()->whereKey($options['customer_address_id'])->first();
            if (! $address) {
                throw new OrderValidationFailed('Alamat ini bukan milik pelanggan yang dipilih.', ['customer_address_id' => 'Tidak valid']);
            }
        }

        return [$customer, $address];
    }
}
