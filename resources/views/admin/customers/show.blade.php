@extends('layouts.admin')

@php
    $card = 'rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:p-5';
    $input = 'mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-base focus:border-black focus:outline-none focus:ring-2 focus:ring-black/10 sm:text-sm';
    $local = \App\Support\PhoneNumber::local($customer->phone);
    $addressErrors = $errors->getBag('address');
    // ORD-31: one small icon per field (Owner 2026-12-07). Lucide paths (docs/licenses/lucide.txt), inline so the shared
    // icon component is left to the order forms' work.
    $addressIcons = [
        'tag' => '<path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r=".5" fill="currentColor"/>',
        'home' => '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        'hash' => '<path d="M4 9h16M4 15h16M10 3 8 21M16 3l-2 18"/>',
        'bike' => '<circle cx="18.5" cy="17.5" r="3.5"/><circle cx="5.5" cy="17.5" r="3.5"/><circle cx="15" cy="5" r="1"/><path d="M12 17.5V14l-3-3 4-3 2 3h2"/>',
        'package' => '<path d="M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z"/><path d="M12 22V12"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="m7.5 4.27 9 5.15"/>',
    ];
    $addressIcon = fn (string $name, string $class = 'pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-500') => '<svg class="'.$class.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.$addressIcons[$name].'</svg>';
    $iconInput = str_replace('mt-1 ', '', $input).' pl-10';
@endphp

@section('content')
<div class="space-y-6">
    <div>
        <a href="{{ route('admin.customers.index') }}" class="inline-flex min-h-11 items-center text-sm text-gray-600 hover:text-gray-900">← Pelanggan</a>
        <h1 class="mt-1 break-words text-3xl font-bold tracking-tight text-gray-900">{{ $customer->name }}</h1>
        <p class="mt-1 text-sm text-gray-600"><a href="https://wa.me/{{ $customer->phone }}" target="_blank" rel="noopener noreferrer" class="tabular-nums underline underline-offset-4">{{ $local }}</a> · {{ $orders->count() }} pesanan</p>
    </div>

    @if ($errors->any())
        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">{{ $errors->first() }}</div>
    @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)] lg:items-start">
        <section class="{{ $card }}" aria-labelledby="orders-title">
            <h2 id="orders-title" class="text-lg font-semibold text-gray-900">Riwayat pesanan</h2>
            <ul class="mt-3 divide-y divide-gray-100">
                @forelse ($orders as $order)
                    <li>
                        <a href="{{ route('admin.orders.show', $order) }}" class="flex min-h-11 items-start justify-between gap-4 py-3 hover:bg-gray-50" data-customer-order>
                            <span class="min-w-0 flex-1">
                                <span class="block font-mono text-sm font-semibold text-gray-900">{{ $order->code }}</span>
                                <span class="block truncate text-sm text-gray-600">{{ $order->itemSummary() }}</span>
                            </span>
                            <span class="shrink-0 text-right text-sm">
                                <span class="block font-semibold tabular-nums text-gray-900">{{ format_rupiah($order->customerTotal()) }}</span>
                                <span class="block text-xs text-gray-500">{{ \App\Support\OnlineOrderLabels::LIFECYCLE[$order->lifecycle] ?? $order->lifecycle }} · {{ $order->created_at->timezone('Asia/Makassar')->locale('id')->translatedFormat('j M Y') }}</span>
                            </span>
                        </a>
                    </li>
                @empty
                    <li class="py-3 text-sm text-gray-500">Belum ada pesanan.</li>
                @endforelse
            </ul>
        </section>

        <div class="space-y-6">
            <section class="{{ $card }}" aria-labelledby="data-title">
                <h2 id="data-title" class="text-lg font-semibold text-gray-900">Data pelanggan</h2>
                <form method="POST" action="{{ route('admin.customers.update', $customer) }}" class="mt-3 space-y-3">
                    @csrf @method('PATCH')
                    <label class="block text-sm font-medium text-gray-700">Nama
                        <input name="name" value="{{ old('name', $customer->name) }}" required maxlength="100" class="{{ $input }}">
                    </label>
                    <label class="block text-sm font-medium text-gray-700">Catatan <span class="font-normal text-gray-500">(opsional)</span>
                        <textarea name="note" rows="2" maxlength="300" class="{{ $input }}">{{ old('note', $customer->note) }}</textarea>
                    </label>
                    <p class="text-xs text-gray-500">Nomor WhatsApp mengikuti pesanan. Pesanan keluarga dengan nomor yang sama bisa dipindah ke pelanggan lain di halaman pesanannya.</p>
                    <button class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-900 hover:bg-gray-50" data-busy-label="Menyimpan…">Simpan</button>
                </form>
            </section>

            <section class="{{ $card }}" aria-labelledby="address-title">
                <h2 id="address-title" class="text-lg font-semibold text-gray-900">Alamat tersimpan</h2>
                <p class="mt-1 text-xs text-gray-500">Tersimpan otomatis saat pesanan diserahkan ke kurir.</p>
                <ul class="mt-3 space-y-3">
                    @forelse ($addresses as $address)
                        @php
                            // ORD-31: a refused save reopens only the form it came from, with its own errors and values.
                            $editing = (int) old('editing_address') === $address->id && $addressErrors->any();
                            $type = $editing ? old('fulfillment') : (\App\Models\CustomerAddress::TYPES[$address->type] ?? 'local_delivery');
                            $key = 'alamat-'.$address->id;
                            $fieldError = fn (string $field) => $editing ? $addressErrors->first($field) : '';
                        @endphp
                        <li id="{{ $key }}" class="scroll-mt-24 rounded-lg border border-gray-200 p-3" data-customer-address>
                            <p class="text-sm font-semibold text-gray-900">{{ $address->label }} <span class="font-normal text-gray-500">· {{ $address->type === 'intercity' ? 'Luar kota' : 'Dalam kota' }}</span></p>
                            <p class="mt-0.5 break-words text-sm text-gray-700">{{ $address->address }}{{ $address->postcode ? ' '.$address->postcode : '' }}</p>
                            @if ($address->edited_at)
                                <p class="mt-0.5 text-xs text-gray-500">Diubah {{ $address->edited_at->timezone('Asia/Makassar')->locale('id')->translatedFormat('j M Y, H.i') }}{{ $address->editor ? ' oleh '.$address->editor->name : '' }}</p>
                            @endif
                            <div class="mt-1 flex flex-wrap items-center gap-x-5">
                                <button type="button" class="inline-flex min-h-11 items-center text-sm font-semibold text-gray-900 underline underline-offset-4" aria-expanded="{{ $editing ? 'true' : 'false' }}" aria-controls="{{ $key }}-form" data-address-edit>Ubah<span class="sr-only"> alamat {{ $address->label }}</span></button>
                                <form method="POST" action="{{ route('admin.customers.addresses.archive', [$customer, $address]) }}" data-confirm="Arsipkan alamat ini? Pesanan lama tetap menyimpan salinannya.">
                                    @csrf
                                    <button class="inline-flex min-h-11 items-center text-sm font-semibold text-gray-700 underline underline-offset-4">Arsipkan<span class="sr-only"> alamat {{ $address->label }}</span></button>
                                </form>
                            </div>
                            <form id="{{ $key }}-form" method="POST" action="{{ route('admin.customers.addresses.update', [$customer, $address]) }}" class="mt-2 space-y-3 border-t border-gray-100 pt-3" aria-label="Ubah alamat {{ $address->label }}" @unless ($editing) hidden @endunless data-address-form @if ($editing) data-address-refused @endif>
                                @csrf @method('PATCH')
                                <input type="hidden" name="editing_address" value="{{ $address->id }}">
                                <div>
                                    <label for="{{ $key }}-label" class="block text-sm font-medium text-gray-700">Nama alamat</label>
                                    <div class="relative mt-1">
                                        {!! $addressIcon('tag') !!}
                                        <input id="{{ $key }}-label" name="label" value="{{ $editing ? old('label') : $address->label }}" required maxlength="40" placeholder="Rumah / Kantor" class="{{ $iconInput }} aria-[invalid=true]:border-red-500"
                                            @if ($fieldError('label')) aria-invalid="true" aria-describedby="{{ $key }}-label-error" @endif>
                                    </div>
                                    @if ($fieldError('label'))<p id="{{ $key }}-label-error" class="mt-1 text-sm text-red-700">{{ $fieldError('label') }}</p>@endif
                                </div>
                                <fieldset @if ($fieldError('fulfillment')) aria-describedby="{{ $key }}-type-error" @endif>
                                    <legend class="text-sm font-medium text-gray-700">Jenis</legend>
                                    <div class="mt-1 grid grid-cols-2 gap-2">
                                        @foreach (['local_delivery' => ['Dalam kota', 'bike'], 'intercity' => ['Luar kota', 'package']] as $value => [$text, $icon])
                                            <label class="flex min-h-11 cursor-pointer items-center justify-center gap-2 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-900 has-[:checked]:border-black has-[:checked]:bg-gray-900 has-[:checked]:text-white has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2">
                                                <input type="radio" name="fulfillment" value="{{ $value }}" class="sr-only" @checked($type === $value) required data-address-type>{!! $addressIcon($icon, 'h-5 w-5 shrink-0 opacity-80') !!}{{ $text }}
                                            </label>
                                        @endforeach
                                    </div>
                                    @if ($fieldError('fulfillment'))<p id="{{ $key }}-type-error" class="mt-1 text-sm text-red-700">{{ $fieldError('fulfillment') }}</p>@endif
                                </fieldset>
                                <div>
                                    <label for="{{ $key }}-address" class="block text-sm font-medium text-gray-700">Alamat</label>
                                    <div class="relative mt-1">
                                        {!! $addressIcon('home', 'pointer-events-none absolute left-3 top-3 h-5 w-5 text-gray-500') !!}
                                        <textarea id="{{ $key }}-address" name="address" rows="3" required maxlength="500" placeholder="Nama jalan, no. rumah, patokan" class="{{ $iconInput }} block aria-[invalid=true]:border-red-500"
                                            @if ($fieldError('address')) aria-invalid="true" aria-describedby="{{ $key }}-address-error" @endif>{{ $editing ? old('address') : $address->address }}</textarea>
                                    </div>
                                    @if ($fieldError('address'))<p id="{{ $key }}-address-error" class="mt-1 text-sm text-red-700">{{ $fieldError('address') }}</p>@endif
                                </div>
                                <div data-address-postcode @if ($type !== 'intercity') hidden @endif>
                                    <label for="{{ $key }}-postcode" class="block text-sm font-medium text-gray-700">Kode pos <span class="font-normal text-gray-500">(opsional)</span></label>
                                    <div class="relative mt-1">
                                        {!! $addressIcon('hash') !!}
                                        <input id="{{ $key }}-postcode" name="postcode" value="{{ $editing ? old('postcode') : $address->postcode }}" inputmode="numeric" maxlength="5" pattern="[0-9]{5}" autocomplete="off" placeholder="94111" class="{{ $iconInput }} aria-[invalid=true]:border-red-500"
                                            @if ($fieldError('postcode')) aria-invalid="true" aria-describedby="{{ $key }}-postcode-error" @endif>
                                    </div>
                                    @if ($fieldError('postcode'))<p id="{{ $key }}-postcode-error" class="mt-1 text-sm text-red-700">{{ $fieldError('postcode') }}</p>@endif
                                </div>
                                {{-- The admin pin card as is; it reads `$errors`, so only the refused form gets this form's errors. --}}
                                @include('admin.orders._pin-field', ['urlInputId' => $key.'-location-url', 'pinValue' => $editing ? old('location_url') : $address->location_url,
                                    'strict' => false, 'localNow' => $type === 'local_delivery', 'fulfillmentControl' => '[data-address-type]',
                                    'errors' => $editing ? (new \Illuminate\Support\ViewErrorBag)->put('default', $addressErrors) : new \Illuminate\Support\ViewErrorBag])
                                <p class="text-xs text-gray-500">Pesanan lama tidak ikut berubah.</p>
                                <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                                    <button type="button" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-900 hover:bg-gray-50" data-address-cancel>Batal</button>
                                    <button type="submit" class="min-h-11 rounded-lg bg-black px-4 text-sm font-semibold text-white hover:bg-gray-800" data-busy-label="Menyimpan…">Simpan</button>
                                </div>
                            </form>
                        </li>
                    @empty
                        <li class="text-sm text-gray-500">Belum ada alamat tersimpan.</li>
                    @endforelse
                </ul>
            </section>

            @can('customers.delete')
                <details class="{{ $card }} border-red-200" @if ($errors->has('confirm')) open @endif>
                    <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between text-sm font-semibold text-red-800">Hapus data pelanggan <span aria-hidden="true">▾</span></summary>
                    <p class="mt-2 text-sm text-gray-700">Nama, nomor WhatsApp, alamat, dan catatan dikosongkan di pelanggan ini dan semua pesanannya. Kode pesanan, barang, dan catatan uang tetap ada. Tidak bisa dibatalkan, dan hanya bila tidak ada pesanan yang masih berjalan.</p>
                    <form method="POST" action="{{ route('admin.customers.anonymize', $customer) }}" class="mt-3 space-y-3">
                        @csrf
                        <label class="block text-sm font-medium text-gray-700">Ketik <strong>HAPUS</strong> untuk mengonfirmasi
                            <input name="confirm" autocomplete="off" autocapitalize="characters" required class="{{ $input }}">
                        </label>
                        <button class="min-h-11 w-full rounded-lg bg-red-700 px-4 text-sm font-semibold text-white hover:bg-red-800" data-busy-label="Menghapus…">Hapus data pelanggan</button>
                    </form>
                </details>
            @endcan
        </div>
    </div>
</div>
@endsection
@push('scripts')
<script>
// Confirmation for archiving; a cancelled confirm leaves the form untouched (the PWA guard sees defaultPrevented).
document.querySelectorAll('form[data-confirm]').forEach((form) => form.addEventListener('submit', (event) => {
    if (!window.confirm(form.dataset.confirm)) event.preventDefault();
}));
// ORD-31: "Ubah" opens the address's form under it; "Batal" puts the saved values back and closes it.
document.querySelectorAll('[data-customer-address]').forEach((item) => {
    const toggle = item.querySelector('[data-address-edit]');
    const form = item.querySelector('[data-address-form]');
    if (!toggle || !form) return;
    const postcode = form.querySelector('[data-address-postcode]');
    const types = [...form.querySelectorAll('[data-address-type]')];
    const syncType = () => { postcode.hidden = (types.find((radio) => radio.checked)?.value ?? '') !== 'intercity'; };
    types.forEach((radio) => radio.addEventListener('change', syncType));
    const open = (opened) => {
        form.hidden = !opened;
        toggle.setAttribute('aria-expanded', opened ? 'true' : 'false');
    };
    toggle.addEventListener('click', () => {
        const opened = form.hidden;
        open(opened);
        if (opened) form.querySelector('[name="label"]').focus();
    });
    form.querySelector('[data-address-cancel]').addEventListener('click', () => {
        form.reset();
        // The pin card and Kode pos follow the restored values as they do after typing.
        form.querySelector('[name="location_url"]')?.dispatchEvent(new Event('input', { bubbles: true }));
        types.find((radio) => radio.checked)?.dispatchEvent(new Event('change', { bubbles: true }));
        open(false);
        toggle.focus();
    });
    // A refused save comes back open: the first field with an error takes the focus and is scrolled to.
    if (form.hasAttribute('data-address-refused')) form.querySelector('[aria-invalid="true"]')?.focus();
});
</script>
@endpush
