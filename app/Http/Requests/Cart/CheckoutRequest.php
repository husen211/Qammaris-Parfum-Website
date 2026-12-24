<?php

namespace App\Http\Requests\Cart;

use App\Actions\Orders\ShippingQuotes;
use App\Models\OnlineOrder;
use App\Support\DeliveryPin;
use App\Support\PaymentMethods;
use App\Support\PhoneNumber;
use App\Support\Wilayah;
use Illuminate\Foundation\Http\FormRequest;

class CheckoutRequest extends FormRequest
{
    /**
     * A refused checkout always returns to the checkout. The "previous URL" can be one of the page's own JSON lookups
     * (destination search, pin kecamatan), which would show the customer raw JSON instead of the error.
     */
    protected $redirectRoute = 'cart.checkout.show';

    public function authorize(): bool
    {
        return true;
    }

    /** ORD-04: the checkout saves an order (delivery, paperbag, payment preference); otherwise it only opens WhatsApp. */
    public static function savesOrder(): bool
    {
        return config('orders.website_checkout') && config('orders.v2_enabled');
    }

    public function rules(): array
    {
        $rules = [
            'customer_name' => ['required', 'string', 'min:2', 'max:100'],
            'customer_phone' => ['required', 'string', 'regex:'.PhoneNumber::TYPED_PATTERN],
            'customer_address' => ['required', 'string', 'min:15', 'max:500'],
            'customer_postcode' => ['nullable', 'string', 'regex:/^[0-9]{5}$/'],
            'customer_note' => ['nullable', 'string', 'max:300'],
            'checkout_quote' => ['required', 'string', 'size:64'],
        ];
        if (! self::savesOrder()) {
            return $rules;
        }

        // ORD-13: with checkout pricing on, delivery needs a priced option, or "manual" when staff confirm ongkir.
        $priced = ShippingQuotes::enabled();

        return array_replace($rules, [
            // MEMBER-03: "Kirim ke orang lain" asks for the customer's own number next to the recipient's.
            'other_buyer' => ['nullable', 'boolean'],
            'buyer_phone' => ['exclude_unless:other_buyer,1', 'required', 'string', 'regex:'.PhoneNumber::TYPED_PATTERN],
            // What stood there before a proven number took its place ("0": no tick), for the page's "Ganti nomor" after a reload.
            'buyer_typed' => $priced ? ['nullable', 'string', 'max:25'] : ['exclude'],
            'delivery' => ['required', 'string', 'in:'.implode(',', array_keys(config('orders.checkout_deliveries')))],
            // Pickup needs no address; delivery addresses are checked like before.
            'customer_address' => ['exclude_if:delivery,pickup', 'required', 'string', 'min:10', 'max:500'],
            'customer_postcode' => ['exclude_if:delivery,pickup', 'nullable', 'string', 'regex:/^[0-9]{5}$/'],
            // ORD-30 review: with checkout pricing the kecamatan and kelurahan come from the area this site resolved
            // (CartController::placeOrder), never as posted.
            'district' => $priced ? ['exclude'] : ['exclude_if:delivery,pickup', 'nullable', 'string', 'max:80'],
            'subdistrict' => $priced ? ['exclude'] : ['exclude_if:delivery,pickup', 'nullable', 'string', 'max:80'],
            'packaging' => ['required', 'string', 'in:paperbag,no_paperbag'],
            // ORD-32 (Owner 2026-12-07): with checkout pricing the order is made only once a way to pay is chosen
            // (step 2), from the methods the store offers now (QRIS only with its image). MEMBER-03: points and vouchers can
            // cover the whole order, so with them the order decides whether a way to pay is still missing.
            'payment_preference' => [$priced && $this->picksMember() ? 'nullable' : 'required', 'string', 'in:'.implode(',', $priced ? PaymentMethods::available() : array_keys(config('orders.payment_preferences')))],
            // MEMBER-03: what to use of the member's wallet; CheckoutMember reads the wallet itself before the order is made.
            'points' => $priced ? ['nullable', 'integer', 'min:0', 'max:1000000'] : ['exclude'],
            'vouchers' => $priced ? ['nullable', 'array', 'max:8'] : ['exclude'],
            'vouchers.*' => $priced ? ['required', 'uuid', 'distinct'] : ['exclude'],
            // ORD-10: only a local courier is paid either way; J&T ongkir is always part of the transfer.
            'shipping_payment' => ['exclude_unless:delivery,local_delivery', ...($priced ? ['exclude_unless:shipping_option,manual'] : []), 'required', 'string', 'in:'.implode(',', array_keys(OnlineOrder::CUSTOMER_SHIPPING_PAYMENTS))],
            'shipping_option' => $priced ? ['exclude_if:delivery,pickup', 'required', 'string', 'regex:/^(manual|[A-Za-z0-9]{20})$/'] : ['exclude'],
            // ORD-16: the destination the customer searched (Biteship area); kept to show it again and for the order's kecamatan.
            'delivery_area_id' => $priced ? ['exclude_if:delivery,pickup', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,64}$/'] : ['exclude'],
            'delivery_area_label' => $priced ? ['exclude_if:delivery,pickup', 'nullable', 'string', 'max:160'] : ['exclude'],
            // ORD-30: the kelurahan picked from our own list; the server only trusts it with the area it resolved to.
            'delivery_area_kode' => $priced ? ['exclude_if:delivery,pickup', 'nullable', 'string', 'regex:'.Wilayah::KODE_PATTERN] : ['exclude'],
            'checkout_key' => ['required', 'uuid'],
        ], $priced ? DeliveryPin::deliveryRules('delivery', $this->pinRequired()) : []);
    }

    /**
     * ORD-30: whether this delivery needs the customer's pin. An instant price is already priced to a pin (it becomes
     * the order's pin), so only the other options ask.
     */
    private function pinRequired(): bool
    {
        $option = $this->input('shipping_option');
        if (is_string($option) && app(ShippingQuotes::class)->kind($option) === 'instant') {
            return false;
        }

        return DeliveryPin::requiredForDestination($this->input('delivery_area_kode'), $this->input('delivery_area_id'), $this->input('delivery'));
    }

    private function picksMember(): bool
    {
        $points = $this->input('points');

        return (is_numeric($points) && $points > 0) || filled($this->input('vouchers'));
    }

    /** @return array{points: int, vouchers: list<string>} the points and vouchers to use, from the validated form */
    public function picked(): array
    {
        $data = $this->validated();

        return ['points' => (int) ($data['points'] ?? 0), 'vouchers' => array_values($data['vouchers'] ?? [])];
    }

    /** @return list<string> every field the customer fills in or picks, for what is kept while they are in WhatsApp (CheckoutMember) */
    public static function typedFields(): array
    {
        return array_values(array_diff(array_keys((new self)->rules()), ['checkout_quote', 'checkout_key', 'vouchers.*']));
    }

    /** @return array<string, ?string> order details from the validated form */
    public function orderDetails(): array
    {
        $data = $this->validated();

        return [
            'customer_name' => $data['customer_name'],
            'customer_phone' => $data['customer_phone'],
            'buyer_phone' => $data['buyer_phone'] ?? null,
            'fulfillment' => $data['delivery'],
            'address' => $data['customer_address'] ?? null,
            'postcode' => $data['customer_postcode'] ?? null,
            'district' => $data['district'] ?? null,
            'subdistrict' => $data['subdistrict'] ?? null,
            'packaging' => $data['packaging'],
            'customer_note' => $data['customer_note'] ?? null,
            'payment_preference' => $data['payment_preference'] ?? null,
            // ORD-30: the customer's own pin, for every courier (an instant quote writes the same point again).
            'location_url' => DeliveryPin::urlFrom($data['pin_latitude'] ?? null, $data['pin_longitude'] ?? null),
            'shipping_payer' => isset($data['shipping_option']) && $data['shipping_option'] !== 'manual'
                ? 'added_to_transfer'
                : OnlineOrder::customerShippingPayer($data['delivery'], $data['shipping_payment'] ?? null),
        ];
    }

    protected function prepareForValidation(): void
    {
        $values = [];
        foreach (['customer_name', 'customer_phone', 'buyer_phone', 'customer_address', 'customer_postcode', 'customer_note', 'district', 'subdistrict'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
                $values[$field] = in_array($field, ['customer_phone', 'buyer_phone'], true) ? self::phone($value) : $value;
            }
        }
        if (self::savesOrder() && ShippingQuotes::enabled() && is_string($delivery = $this->input('delivery'))) {
            $values['delivery'] = DeliveryPin::manualDelivery($delivery, $this->input('shipping_option'), $this->input('pin_latitude'), $this->input('pin_longitude'));
        }
        $this->merge($values);
    }

    /**
     * ORD-30: the field shows "+62" in front, so a number typed without it (812…) is +62812…; 08…, 62… and +62… stay
     * as typed. Spaces, dots, dashes and brackets are dropped; the regex rule and PhoneNumber do the rest as before.
     */
    public static function phone(string $value): string
    {
        $digits = preg_replace('/[\s().-]/', '', $value) ?? '';

        return preg_match('/^8[0-9]{7,13}$/', $digits) ? '+62'.$digits : $digits;
    }

    public function attributes(): array
    {
        return [
            'customer_name' => 'nama penerima',
            'customer_phone' => 'nomor HP',
            'buyer_phone' => 'nomor WhatsApp Anda',
            'customer_address' => 'alamat lengkap',
            'customer_postcode' => 'kode pos',
            'customer_note' => 'catatan pesanan',
            'checkout_quote' => 'ringkasan pesanan',
            'delivery' => 'cara pengiriman',
            'delivery_area_id' => 'kecamatan atau kota',
            'district' => 'kecamatan',
            'subdistrict' => 'kelurahan',
            'packaging' => 'pilihan paperbag',
            'payment_preference' => 'metode pembayaran',
            'shipping_payment' => 'metode pembayaran ongkir',
            'shipping_option' => 'ongkir',
            'checkout_key' => 'sesi checkout',
            'pin_latitude' => 'titik alamat',
            'pin_longitude' => 'titik alamat',
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'Isi :attribute sebelum melanjutkan.',
            'string' => ':attribute harus berupa teks.',
            'min' => ':attribute minimal :min karakter.',
            'max' => ':attribute maksimal :max karakter.',
            'customer_phone.regex' => 'Isi nomor HP yang valid, misalnya 08… atau +62… (8–15 angka).',
            'buyer_phone.regex' => 'Isi nomor WhatsApp yang valid, misalnya 08… atau +62… (8–15 angka).',
            'customer_postcode.regex' => 'Kode pos harus terdiri dari 5 angka.',
            'checkout_quote.size' => 'Buka kembali checkout untuk meninjau ringkasan terbaru.',
            'delivery.required' => 'Pilih cara menerima, lalu pilih pengiriman.',
            'packaging.required' => 'Pilih pakai paperbag atau tidak.',
            'payment_preference.required' => 'Pilih metode pembayaran.',
            'payment_preference.in' => 'Pilih metode pembayaran yang tersedia.',
            'shipping_payment.required' => 'Pilih metode pembayaran ongkir.',
            'shipping_option.required' => 'Isi kecamatan atau kota tujuan, lalu pilih pengiriman.',
            'shipping_option.regex' => 'Pilih kurir lagi; ongkir perlu dihitung ulang.',
            'in' => 'Pilih :attribute dari pilihan yang tersedia.',
            'pin_latitude.required' => DeliveryPin::REQUIRED_IN_AREA,
            'pin_longitude.required_with' => DeliveryPin::REQUIRED_IN_AREA,
            'checkout_key.uuid' => 'Buka kembali checkout untuk meninjau ringkasan terbaru.',
            ...array_fill_keys(['points.integer', 'points.min', 'points.max', 'vouchers.array', 'vouchers.max',
                'vouchers.*.required', 'vouchers.*.uuid', 'vouchers.*.distinct'], 'Pilih poin atau voucher lagi.'),
        ];
    }
}
