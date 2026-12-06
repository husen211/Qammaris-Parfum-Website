@use('App\Models\OnlineOrder')
@use('App\Support\OnlineOrderLabels')
{{-- ORD-03 shipping: one primary action per state. J&T: request pickup -> waiting for the courier -> picked up; QR and tracking number optional. --}}
@php
    $jntWaiting = in_array($order->jnt_status, ['pickup_requested', 'qr_available'], true);
    $shippingSummary = match (true) {
        ! $order->fulfillment => 'Cara menerima belum diisi',
        ! $pending && $order->delivery_status === 'delivered' => 'Diterima customer',
        ! $pending => 'Diserahkan ke '.(OnlineOrderLabels::HANDED_TO[$order->handed_to] ?? '-'),
        $order->fulfillment === 'intercity' && $jntWaiting => 'Menunggu kurir J&T',
        $order->fulfillment === 'intercity' => 'Pickup J&T belum diminta',
        $order->fulfillment === 'pickup' => 'Menunggu diambil customer',
        default => 'Belum diserahkan',
    };
    $notPacked = $order->preparation_status !== 'packed';
    // ORD-08: once the store has booked a courier (or one is recorded), the fee is shown and can be corrected.
    // Includes a store courier handed over without "Kurir sudah dipesan": the fee is still asked for afterwards.
    // ORD-14: an instant courier with the checkout pin is booked through Biteship; the manual form stays as a fallback.
    $biteshipActive = ($order->courier_booking['state'] ?? null) === 'active';
    $biteshipReady = $biteshipEnabled && $order->biteshipBookable();
    $storeBooked = ($order->fulfillment === 'local_delivery' && $order->courier_booking_responsibility === 'store' && (in_array($order->courier_status, ['requested', 'arrived'], true) || $order->handed_to === 'courier'))
        || ($order->fulfillment === 'intercity' && in_array($order->jnt_status, ['pickup_requested', 'qr_available', 'picked_up'], true));
@endphp
<details id="pengiriman" class="{{ $card }}" @if ($openSection) open @endif>
    <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2" @if ($openSection) data-next-step @endif>
        <span><span class="block text-lg font-semibold text-gray-900">{{ OnlineOrder::FULFILLMENTS[$order->fulfillment] ?? 'Pengiriman' }}</span><span class="block text-sm text-gray-600">{{ $shippingSummary }}</span></span>
        @include('admin.orders.v2._chevron')
    </summary>
    @include('admin.orders.v2._notice', ['section' => 'pengiriman'])

    @if (! $order->fulfillment)
        <p class="mt-3 text-sm text-gray-600">Isi cara menerima di Data penerima.</p>
    @elseif (! $pending)
        <p class="mt-3 text-sm text-gray-700">Diserahkan {{ $time($order->handed_over_at) }}.@if ($order->tracking_number) Resi <span class="font-mono">{{ $order->tracking_number }}</span>.@endif</p>
        @if ($biteshipActive && $order->delivery_status !== 'delivered')
            @include('admin.orders.v2._biteship')
        @endif
        @if ($order->fulfillment === 'intercity' && ! $order->tracking_number && $order->lifecycle !== 'cancelled')
            <form method="POST" action="{{ route('admin.orders.v2.jnt', $order) }}" class="mt-2 flex flex-wrap items-end gap-2">
                @csrf {!! $hidden('pengiriman') !!}
                <label class="min-w-0 flex-1 text-sm font-medium text-gray-700">Nomor resi <span class="font-normal text-gray-500">(opsional)</span>
                    <input name="tracking_number" maxlength="40" autocapitalize="characters" class="{{ $input }} font-mono">
                </label>
                <button class="{{ $secondary }}" data-busy-label="Menyimpan…">Simpan resi</button>
            </form>
        @endif
        {{-- Card #209 (Owner 2026-12-06): with a Biteship driver the receipt comes from Biteship only; the button is for couriers booked by hand. --}}
        @if ($order->fulfillment !== 'pickup' && $order->delivery_status !== 'delivered' && $order->lifecycle !== 'cancelled' && ! $order->biteshipTracksDelivery())
            <form method="POST" action="{{ route('admin.orders.v2.delivery', $order) }}" class="mt-3" data-delivery-form>
                @csrf {!! $hidden('pengiriman') !!}
                <button class="{{ $secondary }} w-full sm:w-auto" data-busy-label="Menyimpan…">Tandai diterima customer</button>
            </form>
        @endif
    @elseif ($order->fulfillment === 'pickup')
        @if ($active)
            <form method="POST" action="{{ route('admin.orders.v2.handover', $order) }}" class="mt-3" data-confirm="Customer sudah mengambil pesanan?">
                @csrf {!! $hidden('pengiriman') !!} <input type="hidden" name="handed_to" value="customer">
                <button class="{{ $primary }}" @disabled($notPacked) data-busy-label="Menyimpan…">Sudah diambil customer</button>
                @if ($notPacked)<p class="mt-1 text-xs text-gray-500">Konfirmasi packing dulu.</p>@endif
            </form>
        @endif
    @elseif ($order->fulfillment === 'local_delivery')
        @if ($active)
            {{-- ORD-14: while a Biteship driver is booked, who books stays the store (cancel the driver first). --}}
            @unless ($biteshipActive)
            <form method="POST" action="{{ route('admin.orders.v2.courier-responsibility', $order) }}" class="mt-3">
                @csrf {!! $hidden('pengiriman') !!}
                <fieldset>
                    <legend class="text-sm text-gray-700">Kurir dipesan oleh</legend>
                    <div class="mt-1 grid grid-cols-2 gap-2">
                        @foreach (['store' => 'Toko', 'customer' => 'Customer'] as $value => $label)
                            @php($selected = $order->courier_booking_responsibility === $value)
                            <button name="responsibility" value="{{ $value }}" aria-pressed="{{ $selected ? 'true' : 'false' }}" @class([
                                'inline-flex min-h-11 items-center justify-center rounded-lg border px-4 text-sm font-semibold',
                                'border-black bg-gray-900 text-white' => $selected,
                                'border-gray-300 bg-white text-gray-800 hover:bg-gray-50' => ! $selected,
                            ])>{{ $label }}</button>
                        @endforeach
                    </div>
                </fieldset>
            </form>
            @endunless
            @if ($order->courier_booking_responsibility === 'store' && ($biteshipActive || ($biteshipReady && $order->courier_status === 'unassigned')))
                @include('admin.orders.v2._biteship')
            @elseif ($biteshipEnabled && $order->courier_booking_responsibility === 'store' && $order->courier_status === 'unassigned' && $order->pinAtStore())
                {{-- Card #209: an older order may still hold a pin on the store; no courier is booked to it. --}}
                <p class="mt-3 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert" data-biteship-store-pin><strong class="font-semibold">Titik antar jatuh di lokasi toko</strong>, jadi kurir belum bisa dipesan lewat Biteship. {{ $order->staffCanMovePin() ? 'Buka Data penerima, lalu tempel Sharelok dari customer atau geser peta ke lokasi customer.' : 'Buka Ubah pesanan, lalu tempel Sharelok dari customer atau geser peta ke lokasi customer.' }}</p>
            @elseif ($biteshipEnabled && $order->fulfillment === 'local_delivery' && $order->courier_booking_responsibility === 'store' && $order->courier_status === 'unassigned' && $order->deliveryPin() === null)
                {{-- ORD-20: the Biteship button needs a pin; the customer places it on the order link. Owner 2026-12-06: said as a
                     warning, because an order switched back from "Customer" may have been saved without one. --}}
                <p class="mt-3 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert" data-biteship-needs-pin><strong class="font-semibold">Belum ada titik antar</strong>, jadi kurir belum bisa dipesan lewat Biteship. {{ $order->staffCanMovePin() ? 'Buka Data penerima, lalu tempel Sharelok dari customer atau pasang titik di peta' : 'Buka Ubah pesanan, lalu tempel Sharelok dari customer atau pasang titik di peta' }}; customer juga bisa memasang titik lewat link pesanan.</p>
            @endif
            @if ($order->courier_booking_responsibility === 'store' && $order->courier_status === 'unassigned')
                {{-- ORD-08: one step — booking the courier records the fee and whose money pays it. --}}
                @if ($biteshipReady)<details class="mt-2" @if (old('_section') === 'pengiriman' && old('provider') !== null) open @endif><summary class="{{ $quiet }} -ml-3 cursor-pointer">Pesan manual di aplikasi kurir</summary>@endif
                <form method="POST" action="{{ route('admin.orders.v2.courier', $order) }}" class="mt-3 rounded-lg border border-gray-200 p-3" data-courier-booking>
                    @csrf {!! $hidden('pengiriman') !!}
                    <label class="block text-sm font-medium text-gray-700">Kurir
                        <select name="provider" required class="{{ $input }}">@foreach (OnlineOrderLabels::PROVIDERS as $value => $label)<option value="{{ $value }}" @selected(old('provider', $order->courier_provider) === $value)>{{ $label }}</option>@endforeach</select>
                    </label>
                    <div class="mt-3">@include('admin.orders.v2._courier-cost-fields')</div>
                    <button name="status" value="requested" class="{{ $secondary }} mt-3 w-full sm:w-auto" data-busy-label="Menyimpan…">Kurir sudah dipesan</button>
                </form>
                @if ($biteshipReady)</details>@endif
            @elseif ($order->courier_booking_responsibility === 'store' && ! $biteshipActive)
                {{-- ORD-08 (Owner 2026-10-17): no "Kurir tiba" step; booked → handed over. --}}
                <p class="mt-3 text-sm text-gray-700" data-courier-booked>Kurir {{ OnlineOrderLabels::PROVIDERS[$order->courier_provider] ?? '' }} sudah dipesan.</p>
            @endif
            {{-- ORD-14 (Owner 2026-11-11): a Biteship driver's pickup is the handover, recorded by itself; the button is only
                 for a courier booked by hand, so it waits until staff choose that path. --}}
            @unless ($biteshipActive || ($biteshipReady && $order->courier_status === 'unassigned'))
                <form method="POST" action="{{ route('admin.orders.v2.handover', $order) }}" class="mt-4" data-confirm="Pesanan sudah diserahkan ke kurir?" data-handover-form>
                    @csrf {!! $hidden('pengiriman') !!}
                    <input type="hidden" name="handed_to" value="{{ $order->courier_booking_responsibility === 'customer' ? 'customer_courier' : 'courier' }}">
                    <button class="{{ $primary }}" @disabled($notPacked) data-busy-label="Menyimpan…">Sudah diserahkan ke kurir</button>
                    @if ($notPacked)<p class="mt-1 text-xs text-gray-500">Konfirmasi packing dulu.</p>@endif
                </form>
            @endunless
        @endif
    @elseif ($order->fulfillment === 'intercity' && $active)
        <form method="POST" action="{{ route('admin.orders.v2.jnt', $order) }}" class="mt-3" @if ($jntWaiting) data-confirm="Paket sudah diambil J&T? Ini sekaligus mencatat penyerahan." @endif>
            @csrf {!! $hidden('pengiriman') !!}
            @if ($jntWaiting)
                <p class="mb-2 text-sm text-gray-700">Pickup sudah diminta. Serahkan paket saat kurir datang.</p>
                <button name="status" value="picked_up" class="{{ $primary }}" @disabled($notPacked) data-busy-label="Menyimpan…">Sudah di-pickup J&T</button>
                @if ($notPacked)<p class="mt-1 text-xs text-gray-500">Konfirmasi packing dulu.</p>@endif
            @else
                <div class="mb-3">@include('admin.orders.v2._courier-cost-fields', ['amountLabel' => 'Ongkir J&T (Rp)'])</div>
                <button name="status" value="pickup_requested" class="{{ $primary }}" data-busy-label="Menyimpan…">Request pickup J&T</button>
                <p class="mt-1 text-xs text-gray-500">Jam layanan J&T 09.00–16.00 WITA.</p>
            @endif
        </form>
        <details class="mt-3 border-t border-gray-100 pt-2" @if (old('_section') === 'pengiriman') open @endif>
            <summary class="{{ $quiet }} cursor-pointer">Opsi lanjutan: QR & resi</summary>
            <form method="POST" action="{{ route('admin.orders.v2.jnt.qr', $order) }}" enctype="multipart/form-data" class="mt-2 flex flex-wrap items-end gap-2">
                @csrf {!! $hidden('pengiriman') !!}
                <label class="min-w-0 flex-1 text-sm font-medium text-gray-700">Foto QR J&T <span class="font-normal text-gray-500">(opsional)</span>
                    <input type="file" name="qr" accept="image/png,image/jpeg" required class="mt-1 block w-full text-sm">
                </label>
                <button class="{{ $secondary }}" data-busy-label="Mengunggah…">Unggah QR</button>
            </form>
            @if ($order->jnt_qr_path)<a href="{{ route('admin.orders.v2.jnt.qr.show', $order) }}" target="_blank" rel="noopener" class="mt-1 inline-flex min-h-11 items-center text-sm underline underline-offset-4">Lihat QR</a>@endif
            <form method="POST" action="{{ route('admin.orders.v2.jnt', $order) }}" class="mt-2 flex flex-wrap items-end gap-2">
                @csrf {!! $hidden('pengiriman') !!}
                <label class="min-w-0 flex-1 text-sm font-medium text-gray-700">Nomor resi <span class="font-normal text-gray-500">(opsional)</span>
                    <input name="tracking_number" maxlength="40" value="{{ old('tracking_number', $order->tracking_number) }}" autocapitalize="characters" class="{{ $input }} font-mono">
                </label>
                <button class="{{ $secondary }}" data-busy-label="Menyimpan…">Simpan resi</button>
            </form>
        </details>
    @endif
    {{-- ORD-14: a Biteship courier's fee is recorded by itself at pickup, so no "Catat ongkir kurir" before that. --}}
    @if (in_array($order->fulfillment, ['local_delivery', 'intercity'], true) && ($courierCost || ($storeBooked && $order->lifecycle !== 'cancelled' && ! $biteshipActive)))
        @include('admin.orders.v2._courier-cost')
    @endif
</details>
