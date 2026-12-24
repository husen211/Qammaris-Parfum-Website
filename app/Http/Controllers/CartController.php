<?php

namespace App\Http\Controllers;

use App\Actions\Orders\CheckoutMember;
use App\Actions\Orders\CheckoutStock;
use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\MemberBenefits;
use App\Actions\Orders\ShippingQuotes;
use App\Actions\Orders\WilayahAreas;
use App\Exceptions\CheckoutMemberRefused;
use App\Exceptions\OnlineOrderRejected;
use App\Exceptions\PaymentMethodMissing;
use App\Http\Requests\Cart\AddToCartRequest;
use App\Http\Requests\Cart\CheckoutRequest;
use App\Http\Requests\Cart\UpdateCartRequest;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreInfo;
use App\Models\StorePaymentAccount;
use App\Services\PinKecamatan;
use App\Support\CartBackup;
use App\Support\CatalogAvailability;
use App\Support\CustomerOrderHistory;
use App\Support\DeliveryPin;
use App\Support\InquiryWhatsApp;
use App\Support\PaymentMethods;
use App\Support\RefusedStock;
use App\Support\Rupiah;
use App\Support\Wilayah;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;

class CartController extends Controller
{
    private const STOCK_SHORT_MESSAGE = 'Stok tidak cukup. Kurangi jumlah di keranjang.';

    private const UNAVAILABLE_MESSAGE = 'Tinjau keranjang: hanya produk Tersedia yang dapat dipesan.';

    public function __construct(private readonly InquiryWhatsApp $inquiryWhatsApp, private readonly CheckoutStock $stock) {}

    public function index()
    {
        $cart = session('cart', []);
        $resolvedItems = $cart === [] ? [] : $this->resolveCartItems($cart);
        $hasUnavailableItems = $cart !== [] && $resolvedItems === null;
        $items = $resolvedItems ?? [];
        $estimateTotal = Rupiah::sum(array_column($items, 'line_total'));
        $whatsappAvailable = $this->inquiryWhatsApp->hasValidNumber($this->whatsappNumber());
        // STOCK-01: a line above stock is marked and blocks checkout until the customer lowers it.
        $stockShort = $items === [] ? [] : $this->stock->shortages($items);
        // ORD-04: a saved order does not need WhatsApp to exist; without a number the customer copies the message.
        $canCheckout = $items !== [] && $this->canOrder($items) && $stockShort === [] && ($whatsappAvailable || CheckoutRequest::savesOrder());

        return view('cart.index', compact(
            'items',
            'estimateTotal',
            'hasUnavailableItems',
            'whatsappAvailable',
            'canCheckout',
            'stockShort',
        ));
    }

    public function add(AddToCartRequest $request)
    {
        $variant = ProductVariant::with(['product.brand', 'product.primaryImage'])
            ->active()
            ->whereHas('product', fn ($query) => $query->published())
            ->findOrFail($request->variant_id);

        if ($variant->product->effective_availability !== Product::AVAILABILITY_AVAILABLE || $variant->price <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Produk ini belum bisa dipesan. Pilih produk berstatus Tersedia.',
            ], 422);
        }

        $cart = session('cart', []);
        $quantity = (int) $request->quantity;
        $nextQuantity = (int) ($cart[$variant->id]['quantity'] ?? 0) + $quantity;

        if ($nextQuantity > 99) {
            return response()->json([
                'success' => false,
                'message' => 'Jumlah maksimum dalam keranjang adalah 99.',
            ], 422);
        }
        if ($short = $this->stockRefusal($variant, $nextQuantity)) {
            return $short;
        }

        $cart[$variant->id] = CartBackup::entry($variant, $nextQuantity);

        session(['cart' => $cart]);

        return response()->json([
            'success' => true,
            'message' => 'Produk ditambahkan ke keranjang.',
            'cart_count' => cart_count(),
            'cart_total' => $this->currentCartTotal($cart),
        ]);
    }

    public function update(UpdateCartRequest $request, $id)
    {
        $cart = session('cart', []);

        if (! isset($cart[$id])) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan di keranjang.'], 404);
        }

        $variant = ProductVariant::active()
            ->whereHas('product', fn ($query) => $query->published())
            ->findOrFail($id);

        // STOCK-01: lowering is always allowed, so a cart above stock can be fixed one step at a time.
        $quantity = (int) $request->quantity;
        if ($quantity > (int) ($cart[$id]['quantity'] ?? 0) && ($short = $this->stockRefusal($variant, $quantity))) {
            return $short;
        }

        $cart[$id]['quantity'] = $quantity;
        session(['cart' => $cart]);

        return response()->json([
            'success' => true,
            'cart_count' => cart_count(),
            'cart_total' => $this->currentCartTotal($cart),
        ]);
    }

    public function remove($id)
    {
        $cart = session('cart', []);

        if (! isset($cart[$id])) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan di keranjang.'], 404);
        }

        unset($cart[$id]);
        session(['cart' => $cart]);

        return response()->json([
            'success' => true,
            'cart_count' => cart_count(),
            'cart_total' => $this->currentCartTotal($cart),
        ]);
    }

    public function clear()
    {
        session()->forget('cart');

        return redirect()->back()->with('success', 'Keranjang berhasil dikosongkan.');
    }

    public function showCheckout()
    {
        $items = $this->resolveCartItems(session('cart', []));
        if (! $items || ! $this->canOrder($items)) {
            return redirect()->route('cart.index')->with('error', self::UNAVAILABLE_MESSAGE);
        }
        $stock = $this->stock->review($items);
        if ($stock['short'] !== []) {
            return redirect()->route('cart.index')->with('error', self::STOCK_SHORT_MESSAGE);
        }
        // What the customer typed before the cart had to be fixed (sendBackToCart) is filled in again, once.
        $typed = session()->pull('checkout_typed');
        if (is_array($typed) && ! session()->hasOldInput()) {
            session()->now('_old_input', $typed);
        }
        // STOCK-02: lines the App just confirmed need no admin stock check, at any quantity (only for the button label;
        // the order itself is checked again when it is made).
        foreach ($items as &$item) {
            $item['stock_checked'] = in_array($item['id'], $stock['checked'], true);
        }
        unset($item);
        $checkoutQuote = $this->quote($items);
        session(['checkout_quote' => $checkoutQuote]);
        $savesOrder = CheckoutRequest::savesOrder();
        $checkoutKey = null;
        if ($savesOrder) {
            // One key per checkout attempt, kept across re-renders until an order uses it (idempotent submit).
            $checkoutKey = session('checkout_key');
            if (! is_string($checkoutKey) || OnlineOrder::where('checkout_key', $checkoutKey)->exists()) {
                $checkoutKey = (string) Str::uuid();
                session(['checkout_key' => $checkoutKey]);
            }
            // MEMBER-03: the phone dropped this page while WhatsApp was open: it comes back as it was, on step 2.
            if (! session()->hasOldInput() && ($draft = CheckoutMember::draft($checkoutKey))) {
                session()->now('_old_input', $draft + ['checkout_step' => 2]);
            }
        }
        $subtotal = Rupiah::sum(array_column($items, 'line_total'));
        $whatsappAvailable = $this->inquiryWhatsApp->hasValidNumber($this->whatsappNumber());

        $paperbagFee = (int) config('orders.paperbag_fee');
        $autoShipping = ShippingQuotes::enabled();
        // ORD-13: after a failed submit the courier the customer picked is shown again, if still valid for this cart.
        $oldOption = old('shipping_option');
        $shippingSelected = $autoShipping && is_string($oldOption) && $oldOption !== 'manual'
            ? app(ShippingQuotes::class)->remembered($oldOption, $checkoutQuote) : null;
        // ORD-17: the customer's own pin, to show it again on the small map after a failed submit.
        $pinPoint = ($shippingSelected['kind'] ?? null) === 'instant' && isset($shippingSelected['destination']['latitude'])
            ? [$shippingSelected['destination']['latitude'], $shippingSelected['destination']['longitude']] : null;
        // ORD-30: a pin sent with J&T (or outside the instant area) comes back as well.
        if (! $pinPoint && is_numeric(old('pin_latitude')) && is_numeric(old('pin_longitude'))) {
            $pinPoint = [(float) old('pin_latitude'), (float) old('pin_longitude')];
        }
        $shippingSelected = $shippingSelected ? ShippingQuotes::public($shippingSelected) : null;
        // ORD-32: step 2 "Pembayaran" offers the ways to pay the store has now (QRIS only with its image).
        $twoSteps = $savesOrder && $autoShipping;
        $payMethods = $twoSteps ? PaymentMethods::available() : [];
        $paymentAccounts = $twoSteps ? StorePaymentAccount::query()->usable()->get() : collect();
        $transferLabel = PaymentMethods::transferLabel($paymentAccounts);
        $memberPoints = $twoSteps ? CheckoutMember::forPage($checkoutKey, session()->getOldInput()) : null;

        return response()->view('cart.checkout', compact('items', 'subtotal', 'checkoutQuote', 'whatsappAvailable', 'savesOrder', 'checkoutKey', 'paperbagFee', 'autoShipping', 'shippingSelected', 'pinPoint', 'twoSteps', 'payMethods', 'paymentAccounts', 'transferLabel', 'memberPoints'))
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function checkout(CheckoutRequest $request, CreateOnlineOrder $create, CheckoutMember $member)
    {
        if (CheckoutRequest::savesOrder()) {
            try {
                return $this->placeOrder($request, $create, $member);
            } catch (OnlineOrderRejected $rejected) {
                // MEMBER-03: pressed twice, the other request may have made the order meanwhile, with the points this one missed.
                return $this->madeBefore((string) $request->validated('checkout_key')) ?? $this->noOrder($request, $rejected);
            }
        }
        $items = $this->resolveCartItems(session('cart', []));
        if (! $items || ! $this->canOrder($items)) {
            return $this->sendBackToCart($request, self::UNAVAILABLE_MESSAGE);
        }
        if ($this->stock->shortages($items) !== []) {
            return $this->sendBackToCart($request, self::STOCK_SHORT_MESSAGE);
        }
        $quote = $request->validated('checkout_quote');
        if (! hash_equals((string) session('checkout_quote', ''), $quote) || ! hash_equals($this->quote($items), $quote)) {
            return redirect()->route('cart.checkout.show')->withInput($request->safe()->except('checkout_quote'))
                ->with('error', 'Harga atau isi keranjang berubah. Periksa ringkasan terbaru, lalu lanjutkan kembali.');
        }
        $url = $this->inquiryWhatsApp->orderUrl($this->whatsappNumber(), $items, $request->safe()->except('checkout_quote'));
        if ($url === null) {
            return redirect()->route('cart.checkout.show')->withInput($request->safe()->except('checkout_quote'))
                ->with('error', 'Kontak WhatsApp belum tersedia. Silakan coba lagi nanti.');
        }

        // Opening the composer is not proof of delivery: retain the cart for retries.
        return redirect()->away($url)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * ORD-04: the order is saved before WhatsApp opens, so a failed or unsent chat never loses it. The status link
     * is the success page; it offers WhatsApp again. A replayed key (double tap, refresh, retry) shows the same order.
     *
     * @throws OnlineOrderRejected when no order was made (`noOrder`)
     */
    private function placeOrder(CheckoutRequest $request, CreateOnlineOrder $create, CheckoutMember $member)
    {
        $key = (string) $request->validated('checkout_key');
        if (! hash_equals((string) session('checkout_key', ''), $key)) {
            return $this->privateResponse(redirect()->route(session('cart') ? 'cart.checkout.show' : 'cart.index')->withInput(self::typed($request))
                ->with('error', 'Sesi checkout sudah berakhir. Periksa ringkasan pesanan, lalu kirim lagi.'));
        }
        if ($made = $this->madeBefore($key)) {
            return $made;
        }

        $items = $this->resolveCartItems(session('cart', []));
        if (! $items || ! $this->canOrder($items)) {
            return $this->sendBackToCart($request, self::UNAVAILABLE_MESSAGE);
        }
        // STOCK-01: checked again at the moment the order is made; the review page may be minutes old.
        $stock = $this->stock->review($items);
        if ($stock['short'] !== []) {
            return $this->sendBackToCart($request, self::STOCK_SHORT_MESSAGE);
        }
        $quote = $request->validated('checkout_quote');
        if (! hash_equals((string) session('checkout_quote', ''), $quote) || ! hash_equals($this->quote($items), $quote)) {
            return $this->privateResponse(redirect()->route('cart.checkout.show')->withInput(self::typed($request))
                ->with('error', 'Harga atau isi keranjang berubah. Periksa ringkasan terbaru, lalu lanjutkan kembali.'));
        }
        $lines = [];
        foreach ($items as $item) {
            // STOCK-02: remembered per line, so a later App link, outage or switch change never re-decides this order.
            $lines[$item['id']] = ['quantity' => $item['quantity'], 'price' => $item['price'], 'stock_checked' => in_array($item['id'], $stock['checked'], true)];
        }
        // MEMBER-03: first, because every benefit below is the buyer's, and a proven number is the buyer.
        $details = $member->forOrder($key, $request->orderDetails(), self::goods($items), $request->picked());
        // ORD-16: Biteship's own label of the searched destination (never the browser's text), for the order's kecamatan.
        $details['area_label'] = ShippingQuotes::areaLabel((string) $request->validated('delivery_area_id'));
        // ORD-30: the kelurahan the customer picked (only the one this site resolved to that Biteship area).
        if ($place = WilayahAreas::destination($request->validated('delivery_area_kode'), $request->validated('delivery_area_id'))) {
            $details['subdistrict'] = $place['kelurahan'];
            $details['district'] = $place['kecamatan'];
            $details['postcode'] = $place['kodepos'] ?? $details['postcode'];
            $details['kelurahan_matched'] = true;
            // ORD-33: kept on the order, so staff can price J&T again from the same kelurahan.
            $details['wilayah_kode'] = $place['kode'];
        }
        // ORD-13: the picked courier option must be one this session priced for this very cart.
        $option = $request->validated('shipping_option');
        if (is_string($option) && $option !== 'manual') {
            $details['shipping'] = app(ShippingQuotes::class)->resolve($option, $quote, $details['fulfillment']);
            // ORD-30 review: a J&T option is priced to one area; it must be the destination posted with it.
            $quotedArea = $details['shipping']['destination']['area_id'] ?? null;
            if ($details['shipping'] === null || ($quotedArea !== null && $quotedArea !== $request->validated('delivery_area_id'))) {
                return $this->privateResponse(redirect()->route('cart.checkout.show')->withInput(self::typed($request))
                    ->with('error', 'Pilihan ongkir sudah tidak berlaku (lewat 30 menit atau keranjang berubah). Pasang titik atau pilih kurir lagi, lalu kirim.'));
            }
            // MEMBER-01: a member's free ongkir was priced for one number and one kelurahan; the order must carry both.
            $benefit = $details['shipping']['benefit'] ?? null;
            if ($benefit !== null && (! MemberBenefits::enabled() || ! MemberBenefits::sameNumber($benefit, $details['buyer_phone'] ?? $details['customer_phone'])
                || ($details['wilayah_kode'] ?? null) !== $benefit['kode'])) {
                return $this->privateResponse(redirect()->route('cart.checkout.show')->withInput(Arr::except(self::typed($request), ['shipping_option']))
                    ->with('error', 'Nomor HP atau daerah berubah. Pilih kurir lagi.'));
            }
        }

        [$order, $token, , $memberRefused] = $create->fromWebsiteCheckout($lines, $details, $key);
        CustomerOrderHistory::remember($order, $token);
        session()->forget(['cart', 'checkout_quote', 'checkout_typed']);
        CheckoutMember::forget($key);

        return $this->placed($token, $memberRefused);
    }

    /** The order this checkout already made, or null. */
    private function madeBefore(string $key)
    {
        $order = OnlineOrder::where('checkout_key', $key)->first();
        if ($order === null) {
            return null;
        }
        // ORD-34: once staff made a new customer link, a replayed checkout no longer hands it out.
        if ($order->events()->where('kind', 'link_regenerated')->exists()) {
            return $this->privateResponse(redirect()->route('cart.index')->with('error', 'Pesanan sudah dibuat. Buka lewat link dari toko.'));
        }
        CustomerOrderHistory::remember($order, $order->customer_token_encrypted);

        return $this->placed($order->customer_token_encrypted);
    }

    /**
     * Back to the checkout with everything typed. What is chosen on step 2 (the way to pay, MEMBER-03 points and vouchers) says
     * there why no order was made.
     */
    private function noOrder(CheckoutRequest $request, OnlineOrderRejected $reason)
    {
        $field = match (true) {
            $reason instanceof PaymentMethodMissing => 'payment_preference',
            $reason instanceof CheckoutMemberRefused => 'member',
            default => null,
        };
        $back = redirect()->route('cart.checkout.show');

        return $this->privateResponse($field === null
            ? $back->withInput(self::typed($request))->with('error', $reason->getMessage())
            : $back->withInput(self::typed($request) + ['checkout_step' => 2])->withErrors([$field => $reason->getMessage()]));
    }

    /** What the customer typed and picked, as far as it is valid. */
    private static function typed(CheckoutRequest $request): array
    {
        return $request->safe()->except(['checkout_quote', 'checkout_key']);
    }

    /** ORD-13: courier options for the checkout (instant from a map pin, J&T from a destination area). */
    public function shippingQuote(Request $request, ShippingQuotes $quotes): JsonResponse
    {
        abort_unless(ShippingQuotes::enabled(), 404);
        $data = $request->validate(ShippingQuotes::requestRules() + [
            // MEMBER-01: the buyer's number and the kelurahan typed so far, for a member's free ongkir; both are optional.
            'phone' => ['nullable', 'string', 'max:25'],
            'area_kode' => ['nullable', 'string', 'regex:'.Wilayah::KODE_PATTERN],
        ]);
        $items = $this->resolveCartItems(session('cart', []));
        if (! $items || ! $this->canOrder($items)) {
            return response()->json(['options' => [], 'reason' => 'cart'], 409);
        }
        // WEB-05: at most 3 different numbers per checkout are asked; later ones are priced like any number.
        $members = app(MemberBenefits::class);
        $benefit = $data['mode'] === 'instant' && MemberBenefits::enabled() && filled($data['phone'] ?? null)
            && $members->checkoutMayAsk(CheckoutRequest::phone($data['phone']), session('checkout_key'))
            ? $members->freeLocalShipping(CheckoutRequest::phone($data['phone']), self::goods($items), $data['area_kode'] ?? null,
                (float) $data['latitude'], (float) $data['longitude'])
            : null;

        return response()->json($quotes->answer($data, $items, $this->quote($items), $benefit))->header('Cache-Control', 'no-store, private');
    }

    /** PAPERBAG-01: which benefit makes the paperbag free for the buyer's number typed so far ("Benefit Gold"), or none. */
    public function paperbagBenefit(Request $request, MemberBenefits $members): JsonResponse
    {
        abort_unless(CheckoutRequest::savesOrder() && MemberBenefits::enabled(), 404);
        $data = $request->validate(['phone' => ['required', 'string', 'max:25']]);
        $items = $this->resolveCartItems(session('cart', []));
        if (! $items || ! $this->canOrder($items)) {
            return response()->json(['benefit' => null], 409);
        }
        $tier = $members->checkoutPaperbagTier(CheckoutRequest::phone($data['phone']), self::goods($items), session('checkout_key'));

        return response()->json(['benefit' => $tier === null ? null : MemberBenefits::label($tier)])->header('Cache-Control', 'no-store, private');
    }

    /** ORD-17: the kecamatan OpenStreetMap gives for the customer's pin, to warn when it differs from the chosen one. */
    public function pinKecamatan(Request $request, PinKecamatan $lookup, WilayahAreas $areas): JsonResponse
    {
        abort_unless(ShippingQuotes::enabled(), 404);
        $area = config('orders.shipping_quotes.service_area');
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:'.$area['south'].','.$area['north']],
            'longitude' => ['required', 'numeric', 'between:'.$area['west'].','.$area['east']],
        ]);
        $latitude = (float) $data['latitude'];
        $longitude = (float) $data['longitude'];
        $kecamatan = $lookup->find($latitude, $longitude);
        // ORD-19: the Biteship area the pin fills in (one), or two to choose from when the signals disagree.
        $found = [];
        foreach (self::pinKecamatanNames($kecamatan, $latitude, $longitude) as $name) {
            try {
                $area = self::exactPaluArea($areas->search($name), $name);
            } catch (RuntimeException) {
                $area = null;
            }
            if ($area) {
                $found[] = $area;
            }
        }

        return response()->json(['kecamatan' => $kecamatan, 'areas' => $found])->header('Cache-Control', 'no-store, private');
    }

    /**
     * ORD-19: which kecamatan a Palu pin is in. OpenStreetMap and the nearest Palu kecamatan centre agree: that one.
     * They disagree inside Palu (OpenStreetMap reads Balaroa as Ulujadi while Biteship says Palu Barat): both, for the
     * customer to choose. OpenStreetMap names a kecamatan outside Palu (Sigi, Donggala): that one. No OpenStreetMap
     * answer: the nearest centre within 5 km.
     *
     * @return list<string>
     */
    private static function pinKecamatanNames(?string $kecamatan, float $latitude, float $longitude): array
    {
        $centres = config('orders.shipping_quotes.kecamatan');
        $nearest = null;
        $nearestKm = INF;
        foreach ($centres as $name => [$centreLatitude, $centreLongitude]) {
            $km = ShippingQuotes::distanceKm(['latitude' => $centreLatitude, 'longitude' => $centreLongitude], $latitude, $longitude);
            if ($km < $nearestKm) {
                [$nearest, $nearestKm] = [$name, $km];
            }
        }
        $nearest = $nearestKm <= 5 ? $nearest : null;
        if ($kecamatan === null) {
            return $nearest ? [$nearest] : [];
        }
        $inPalu = in_array(mb_strtolower($kecamatan), array_map('mb_strtolower', array_keys($centres)), true);
        if (! $inPalu || $nearest === null || mb_strtolower($kecamatan) === mb_strtolower($nearest)) {
            return [$kecamatan];
        }

        return [$kecamatan, $nearest];
    }

    /** ORD-19: the search result that is exactly this kecamatan in Palu, Sigi or Donggala. */
    private static function exactPaluArea(array $areas, string $name): ?array
    {
        foreach ($areas as $area) {
            $parts = array_map(fn ($part) => mb_strtolower(trim($part)), explode(',', (string) $area['label']));
            if ($parts[0] === mb_strtolower($name) && preg_grep('/^(kota |kab\. |kabupaten )?(palu|sigi|donggala)\b/u', array_slice($parts, 1))) {
                return ['id' => $area['id'], 'label' => $area['label']];
            }
        }

        return null;
    }

    /**
     * ORD-13/ORD-30: the destination search. `q`: kelurahan from our own list (ranked, at most 20), or Biteship's
     * kecamatan/city/postcode areas when the list finds nothing. `kode`: the Biteship area of the picked kelurahan,
     * so J&T prices as before; when Biteship has none for its kecamatan and city, Biteship's own rows to choose from.
     */
    public function shippingAreas(Request $request, WilayahAreas $areas): JsonResponse
    {
        abort_unless(ShippingQuotes::enabled(), 404);
        $data = $request->validate([
            'q' => ['required_without:kode', 'nullable', 'string', 'min:3', 'max:60'],
            'kode' => ['nullable', 'string', 'regex:'.Wilayah::KODE_PATTERN],
        ]);
        $place = isset($data['kode']) ? Wilayah::find($data['kode']) : null;
        abort_if(isset($data['kode']) && $place === null, 404);
        try {
            if ($place) {
                $found = $areas->resolve($place);
                $answer = $found ? ['area' => ['id' => $found['id'], 'label' => Wilayah::label($place), 'kode' => $place['kode'], 'kecamatan' => $place['kecamatan'],
                    // ORD-30: a delivery here needs the map pin (config pin_required_areas).
                    'pin_required' => DeliveryPin::requiredFor($place)]]
                    : ['area' => null, 'areas' => self::withPinRule($areas->search(WilayahAreas::query($place)))];
            } else {
                $places = Wilayah::search($data['q']);
                $answer = ['areas' => $places !== [] ? $places : self::withPinRule($areas->search($data['q']))];
            }
        } catch (RuntimeException) {
            return response()->json(['areas' => [], 'reason' => 'unavailable']);
        }

        return response()->json($answer)->header('Cache-Control', 'no-store, private');
    }

    /**
     * ORD-30 review: Biteship's own rows (no kelurahan) carry the same pin rule the server applies on submit.
     *
     * @param  list<array{id: string, label: string}>  $rows
     */
    private static function withPinRule(array $rows): array
    {
        return array_map(fn (array $row) => $row + ['pin_required' => DeliveryPin::requiredForLabel($row['label'] ?? null)], $rows);
    }

    /** @param  string|null  $memberRefused  why the member's points and vouchers could not be used, shown there once */
    private function placed(string $token, ?string $memberRefused = null)
    {
        // Flash: the success page opens WhatsApp once by itself; reloads and the back button do not reopen it.
        return $this->privateResponse(redirect()->route('orders.customer.show', $token)
            ->with(array_filter(['checkout_placed' => true, 'member_refused' => $memberRefused])));
    }

    /**
     * The cart no longer fits while the customer is ordering: they fix it there. Their name, number and address stay in
     * this session (never in the database), so the checkout does not start empty when they come back.
     */
    private function sendBackToCart(CheckoutRequest $request, string $message)
    {
        session(['checkout_typed' => self::typed($request)]);

        return $this->privateResponse(redirect()->route('cart.index')->with('error', $message));
    }

    private function privateResponse($response)
    {
        return $response->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * STOCK-01: a JSON refusal when this variant at this quantity is above stock, otherwise null. STOCK-04: `sold_out`
     * tells the product page that nothing is left, so it can offer "Kabari saya".
     */
    private function stockRefusal(ProductVariant $variant, int $quantity): ?JsonResponse
    {
        $short = $this->stock->shortages([['id' => $variant->id, 'product_id' => $variant->product_id, 'quantity' => $quantity]]);
        if ($short === []) {
            return null;
        }
        if ($soldOut = $short[$variant->id] === CheckoutStock::SOLD_OUT) {
            RefusedStock::remember($variant->product_id);
        }

        return response()->json([
            'success' => false,
            'message' => $soldOut ? 'Stok habis.' : 'Stok tidak cukup.',
            'sold_out' => $soldOut,
        ], 422);
    }

    private function canOrder(array $items): bool
    {
        foreach ($items as $item) {
            if ($item['effective_availability'] !== Product::AVAILABILITY_AVAILABLE || $item['price'] <= 0) {
                return false;
            }
        }

        return true;
    }

    /** The cart's goods in whole rupiah, without ongkir and paperbag: what a member benefit's minimum counts. */
    private static function goods(array $items): int
    {
        return intdiv(Rupiah::minorUnits(Rupiah::sum(array_column($items, 'line_total'))), 100);
    }

    private function quote(array $items): string
    {
        // Bind the review to server-resolved identity, quantities, prices and status, never client totals.
        return hash('sha256', json_encode(array_map(fn ($item) => [
            $item['id'], $item['product_id'], $item['product_name'], $item['brand_name'], $item['volume'],
            $item['quantity'], $item['price'], $item['effective_availability'],
        ], $items), JSON_THROW_ON_ERROR));
    }

    public function getCartData()
    {
        $cart = session('cart', []);

        if ($cart === []) {
            return response()->json([
                'items' => [],
                'formatted_total' => Rupiah::format(0),
                'count' => 0,
            ]);
        }

        $items = $this->resolveCartItems($cart);
        if ($items === null) {
            return response()->json([
                'items' => [],
                'message' => 'Keranjang berubah. Buka daftar untuk meninjau produk yang tidak lagi tersedia.',
                'cart_url' => route('cart.index'),
            ], 409);
        }

        $total = Rupiah::sum(array_column($items, 'line_total'));

        return response()->json([
            // Preserve the existing numeric JSON fields; arithmetic uses exact decimal strings internally.
            'items' => array_map(fn ($item) => array_replace($item, [
                'price' => (float) $item['price'], 'line_total' => (float) $item['line_total'],
            ]), $items),
            'formatted_total' => Rupiah::format($total),
            'count' => array_sum(array_column($items, 'quantity')),
            'notice' => $this->inquiryWhatsApp->listNotice($items),
        ]);
    }

    /**
     * Resolve every session entry against current catalog data. A partial list is never presented or sent.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function resolveCartItems(array $cart): ?array
    {
        $variantIds = collect($cart)
            ->map(fn ($item, $key) => is_array($item) ? ($item['variant_id'] ?? $key) : null)
            ->filter(fn ($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($variantIds->count() !== count($cart)) {
            return null;
        }

        $variants = ProductVariant::with(['product.brand', 'product.primaryImage'])
            ->active()
            ->whereHas('product', fn ($query) => $query->published())
            ->whereIn('id', $variantIds)
            ->get()
            ->keyBy('id');

        if ($variants->count() !== $variantIds->count()) {
            return null;
        }

        $items = [];

        foreach ($cart as $key => $sessionItem) {
            if (! is_array($sessionItem)) {
                return null;
            }

            $variantId = (int) ($sessionItem['variant_id'] ?? $key);
            $quantity = filter_var(
                $sessionItem['quantity'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 99]],
            );
            $variant = $variants->get($variantId);

            if (! $variant || $quantity === false) {
                return null;
            }

            $product = $variant->product;
            $price = Rupiah::minorUnits($variant->price);
            $lineTotal = Rupiah::decimal($price * $quantity);

            $items[] = [
                'id' => $variant->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'brand_name' => $product->brand?->name ?? 'Brand belum diisi',
                'image' => $product->primaryImage?->image_url ?? asset('images/product-placeholder.svg'),
                'volume' => $variant->volume,
                'quantity' => $quantity,
                'price' => Rupiah::decimal($price),
                'line_total' => $lineTotal,
                'formatted_price' => Rupiah::format($lineTotal),
                'formatted_unit_price' => Rupiah::format($variant->price),
                'slug' => $product->slug,
                'product_url' => route('products.show', $product),
                'effective_availability' => $product->effective_availability,
                'availability_label' => CatalogAvailability::label($product),
                'requires_stock_confirmation' => $product->availability_source !== 'qammaris_app',
            ];
        }

        return $items;
    }

    private function whatsappNumber(): ?string
    {
        return (StoreInfo::query()->first() ?? new StoreInfo)->whatsapp_number;
    }

    private function currentCartTotal(array $cart): ?float
    {
        $items = $this->resolveCartItems($cart);

        return $items === null ? null : (float) Rupiah::sum(array_column($items, 'line_total'));
    }
}
