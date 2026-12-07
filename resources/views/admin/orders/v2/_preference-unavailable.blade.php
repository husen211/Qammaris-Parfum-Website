{{-- ORD-32 review: what the customer picked stays named; staff see when the store can no longer offer it (QRIS image removed). --}}
@if ($order->payment_preference && ! in_array($order->payment_preference, \App\Support\PaymentMethods::available(), true))
    <p class="mt-1 text-xs text-amber-900" data-preference-unavailable>{{ \App\Support\PaymentMethods::label($order->payment_preference) }} tidak tersedia lagi. Customer diminta memilih cara bayar lagi di halaman pesanan.</p>
@endif
