<?php

return [
    // ORD-02 cutover point: orders created while true use the V2 state model; existing orders keep theirs.
    'v2_enabled' => (bool) env('ORDERS_V2_ENABLED', false),

    // ORD-03 (UAT flag): customer payment preference on the order link, and Staff Order may set the
    // customer-charged shipping fee while no payment is recorded. Off unless the environment enables it.
    'simple_ux' => (bool) env('ORDERS_SIMPLE_UX', false),

    // ORD-04: "Pakai paperbag" adds this many rupiah per order to the customer total (snapshotted on the order).
    'paperbag_fee' => 4000,

    // Payment methods a customer may prefer on the order link. A preference never marks an order paid.
    'payment_preferences' => ['transfer' => 'Transfer bank', 'qris' => 'QRIS'],

    // ORD-04 (UAT flag, needs v2_enabled): the cart checkout saves a guest order that waits for Staff Order
    // confirmation before it becomes active work. Off: the cart only opens WhatsApp and stores nothing (ADR-028).
    'website_checkout' => (bool) env('ORDERS_WEBSITE_CHECKOUT', false),

    // STOCK-01 (Owner 2026-12-18): the cart and checkout refuse a quantity above Qammaris App shelf stock, minus what
    // confirmed Website orders still need. Off, or when the App cannot answer: the cart works as before (admin checks).
    'stock_check' => (bool) env('ORDERS_STOCK_CHECK', true),

    // POS-02 (Owner 2026-12-02, ADR-063): true = the store still uses the Majoo cashier, so Tandai Lunas needs
    // "Sudah dicatat di kasir (Majoo)" (ADM-03). The store moved to Qammaris POS on 2026-12-13, so the default is off
    // (W10): a lost .env line no longer brings the Majoo tick back. Removed with the old code in POS-04.
    'majoo_cashier' => (bool) env('ORDERS_MAJOO_CASHIER', false),

    /*
     * MEMBER-01 (Owner 2026-12-09, ADR-067; flag, needs ORDERS_SHIPPING_QUOTES and the Qammaris App key): the checkout
     * asks Qammaris App which member tier a WhatsApp number has. A tier with free local ongkir pays nothing for an
     * instant courier to a kelurahan in `free_shipping_areas` once the goods reach the tier's minimum, which comes
     * from the App's tier settings. Off, or when the App cannot answer: ongkir as before.
     */
    'member_benefits' => [
        'enabled' => (bool) env('ORDERS_MEMBER_BENEFITS', false),
        // An answer of the App is reused this long for the same number; a failed lookup is not asked again for a minute.
        'cache_minutes' => 10,
        'retry_seconds' => 60,
        // WEB-05 (Owner 2026-12-12): different numbers one website checkout may ask the benefit for; later ones pay the usual ongkir.
        'checkout_numbers' => 3,
        // Matched exactly on the kelurahan table's `kota` and `provinsi`, like `pin_required_areas`. The pin must be in the
        // city as well: MemberBenefits checks it against Palu's kecamatan in `shipping_quotes.kecamatan`, so another
        // city added here needs its kecamatan there too.
        'free_shipping_areas' => [
            ['kota' => 'Palu', 'provinsi' => 'Sulawesi Tengah'],
        ],
        'tiers' => ['silver' => 'Silver', 'gold' => 'Gold', 'platinum' => 'Platinum', 'diamond' => 'Diamond'],
    ],

    /*
     * MEMBER-02 step 4 (Owner 2026-12-13; flag, needs the Qammaris App key): points and App vouchers (stamp and tier gift) on
     * an order, used by staff or, MEMBER-03, by the customer at the checkout (also needs the Owner's switch at the App).
     * Qammaris App keeps the only point ledger and checks every use; the Website keeps the App's answer as one locked
     * discount. Off: nothing is shown or asked; a discount already applied stays on its order.
     */
    'member_redeem' => [
        'enabled' => (bool) env('ORDERS_MEMBER_REDEEM', false),
    ],

    // Delivery choices offered at checkout, mapped to order fulfillment types. The instant courier is chosen by staff.
    'checkout_deliveries' => [
        'pickup' => ['label' => 'Ambil di toko', 'help' => 'Ambil sendiri di toko Qammaris setelah pesanan dikonfirmasi.'],
        'local_delivery' => ['label' => 'Pengiriman Dalam Kota', 'help' => 'Kurir online, Kota Palu. Tiba 1–2 jam setelah pesanan diproses.'],
        'intercity' => ['label' => 'Pengiriman Luar Kota — J&T', 'help' => 'Dikirim lewat J&T. Ongkir dihitung staf sesuai alamat.'],
    ],

    // Where a shipping estimate came from. The final charge is shipping_fee.
    'shipping_estimate_sources' => ['manual' => 'Diisi staf', 'zone' => 'Zona', 'distance' => 'Jarak', 'api' => 'API kurir'],

    /*
     * ORD-13 (flag, needs website_checkout and a Biteship key): checkout prices the courier itself. Instant couriers
     * are priced from the customer's map pin, J&T from the destination area; the store's discount is applied here and
     * the charged amount is locked on the order. Off, or when Biteship cannot answer: ongkir is confirmed by staff.
     */
    // ORD-15 (Owner 2026-11-11): hours an order may stay unpaid once it can be paid; then it is cancelled. 0 = off.
    'unpaid_cancel_hours' => (int) env('ORDERS_UNPAID_CANCEL_HOURS', 48),
    // Owner 2026-12-19: days a Website draft that cannot be paid may sit with no event and no money; then cancelled. 0 = off.
    'abandoned_draft_days' => (int) env('ORDERS_ABANDONED_DRAFT_DAYS', 7),

    'shipping_quotes' => [
        'enabled' => (bool) env('ORDERS_SHIPPING_QUOTES', false),
        // Pickup point (store pin in Biteship) and its Biteship postal area for J&T.
        'origin' => ['latitude' => -0.8981125, 'longitude' => 119.8594844, 'postal_code' => 94221,
            // ORD-14: pickup contact for Biteship drivers; empty uses the store name, phone and address in Info Toko.
            'contact_name' => env('BITESHIP_ORIGIN_NAME', ''), 'contact_phone' => env('BITESHIP_ORIGIN_PHONE', ''), 'address' => env('BITESHIP_ORIGIN_ADDRESS', '')],
        // Owner 2026-11-11: every product counts as 800 g including box and bubble wrap.
        'item_weight_grams' => 800,
        'quote_minutes' => 30,
        // Charged ongkir is rounded down to this step, so a discount never shrinks through rounding.
        'round_down_to' => 500,
        'instant' => [
            'couriers' => ['grab' => 'GrabExpress', 'gojek' => 'GoSend'],
            'discount_percent' => 15,
            'discount_from' => 20000,
            'discount_max' => null,
        ],
        'jnt' => [
            'discount_percent' => 30,
            'discount_from' => 0,
            'discount_max' => 30000,
        ],
        // Pins outside this box are refused before Biteship is asked (Palu and its surroundings).
        'service_area' => ['south' => -1.2, 'north' => -0.6, 'west' => 119.6, 'east' => 120.1],
        // ORD-30 (Owner 2026-12-07): a delivery to a kelurahan in these areas needs a map pin, whatever the courier.
        // Matched exactly on the kelurahan table's `kota` and `provinsi`; add an area here to widen the rule.
        'pin_required_areas' => [
            ['kota' => 'Palu', 'provinsi' => 'Sulawesi Tengah'],
            ['kota' => 'Kab. Sigi', 'provinsi' => 'Sulawesi Tengah'],
            ['kota' => 'Kab. Donggala', 'provinsi' => 'Sulawesi Tengah'],
        ],
        // Card #209 (Owner 2026-12-06): a delivery pin this close to the store (metres) is the map's opening view left
        // untouched, never a customer's address; it is refused wherever a pin is entered and before a courier is booked.
        'store_pin_radius_metres' => 100,
        // Starting views for the map; approximate centres, the customer still places the pin.
        'kecamatan' => [
            'Palu Barat' => [-0.8950, 119.8560],
            'Palu Timur' => [-0.8850, 119.8760],
            'Palu Selatan' => [-0.9160, 119.8860],
            'Tatanga' => [-0.9230, 119.8500],
            'Ulujadi' => [-0.8650, 119.8300],
            'Mantikulore' => [-0.8650, 119.9050],
            'Palu Utara' => [-0.7950, 119.8780],
            'Tawaeli' => [-0.7300, 119.8600],
        ],
    ],
];
