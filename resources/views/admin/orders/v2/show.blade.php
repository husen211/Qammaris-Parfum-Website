@extends('layouts.admin')
@use('App\Actions\Orders\CreateOnlineOrder')
@use('App\Models\OnlineOrder')
@use('App\Models\OnlineOrderIssue')
@use('App\Support\OnlineOrderLabels')
@use('App\Support\PhoneNumber')
@use('App\Support\Rupiah')

{{-- ORD-02d/ORD-03: V2 order page. Every form posts the revision it was rendered with; actions go through V2 operations only. --}}
@php
    $card = 'scroll-mt-20 rounded-xl border border-gray-200 bg-white p-4 sm:p-5';
    // ADM-04: the step to work on now stands out (brand gold), so staff see where they are without reading the stepper.
    $currentCard = 'scroll-mt-20 rounded-xl border-2 border-[#C5A059] bg-[#FFFCF5] p-4 shadow-sm ring-4 ring-[#C5A059]/10 sm:p-5';
    $input = 'mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-base focus:border-black focus:outline-none focus:ring-2 focus:ring-black/10';
    $primary = 'inline-flex min-h-12 w-full items-center justify-center rounded-lg bg-black px-4 text-sm font-semibold text-white hover:bg-gray-800 disabled:bg-gray-400 sm:w-auto';
    $secondary = 'inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-800 hover:bg-gray-50 disabled:text-gray-400';
    $quiet = 'inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-semibold text-gray-700 hover:bg-gray-100';
    $danger = 'inline-flex min-h-12 w-full items-center justify-center rounded-lg bg-red-700 px-4 text-sm font-semibold text-white hover:bg-red-800 disabled:bg-gray-400 sm:w-auto';
    $chip = 'inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold';
    $time = fn ($value) => $value?->timezone('Asia/Makassar')->locale('id')->translatedFormat('j M Y, H.i');
    $rp = fn (int $cents) => Rupiah::format(Rupiah::decimal($cents));
    $open = in_array($order->lifecycle, ['draft', 'awaiting_customer', 'active'], true);
    $active = $order->lifecycle === 'active';
    $pending = $order->handover_status === 'pending';
    $keep = $order->keepState();
    $next = OnlineOrderLabels::nextStep($order, $queue, $openIssues);
    $hidden = fn (string $section) => '<input type="hidden" name="revision" value="'.$order->revision.'"><input type="hidden" name="_section" value="'.$section.'">';
    $linkFirst = $order->lifecycle === 'awaiting_customer';
    // ORD-35: products changed on a keep whose stock was set aside; it is set aside again (the App returns the stock until then).
    $keepAgain = in_array($keep, ['active', 'expired'], true) && ! $order->keep_stock_confirmed_at && $order->events->whereIn('kind', ['keep_started', 'keep_stock_set_aside'])->last()?->kind === 'keep_stock_set_aside';
@endphp

@section('content')
<div class="mx-auto max-w-6xl space-y-4" data-order-v2>
    <div>
        <div class="flex items-center justify-between gap-3">
            @include('admin.orders.partials.back')
            @include('admin.orders.partials.refresh')
        </div>
        @if (in_array($order->lifecycle, ['draft', 'awaiting_customer'], true))
            <p class="mb-1 text-xs text-gray-500" data-refresh-hint>Customer sudah mengisi link pesanan? Tekan <strong>Muat ulang</strong> untuk melihat data terbaru.</p>
        @endif
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-2xl font-bold tracking-tight text-gray-900 sm:text-3xl">{{ $order->code }}</h1>
            <span @class([$chip,
                'bg-gray-900 text-white' => $order->lifecycle === 'active',
                'bg-amber-100 text-amber-900' => in_array($order->lifecycle, ['draft', 'awaiting_customer'], true),
                'bg-green-100 text-green-800' => $order->lifecycle === 'completed',
                'bg-red-100 text-red-800' => $order->lifecycle === 'cancelled'])>{{ OnlineOrderLabels::LIFECYCLE[$order->lifecycle] }}</span>
            @if ($queue && $order->lifecycle === 'active')<span class="{{ $chip }} bg-gray-100 text-gray-800">{{ OnlineOrderLabels::QUEUE[$queue] }}</span>@endif
        </div>
        <p class="mt-1 text-sm text-gray-600">@if ($buyerLabel = $order->otherBuyerLabel())Pemesan {{ $buyerLabel }} · Penerima {{ $order->customer_name ?? 'belum diisi' }}@else{{ $order->customer_name ?? 'Menunggu data customer' }}@endif · {{ $rp($totalCents) }} · {{ CreateOnlineOrder::SOURCES[$order->source] ?? $order->source }}</p>
        <ul class="mt-2 flex flex-wrap gap-1.5" aria-label="Tanda pesanan">
            <li class="{{ $chip }} {{ $order->payment_status === 'paid' ? 'bg-green-50 text-green-800' : 'bg-amber-50 text-amber-900' }}">{{ OnlineOrderLabels::PAYMENT[$order->payment_status] }}</li>
            @if ($order->refund_status === 'needs_reconciliation')<li class="{{ $chip }} bg-red-100 text-red-800">Perlu rekonsiliasi</li>@endif
            @if ($openIssues > 0)<li class="{{ $chip }} bg-red-100 text-red-800">{{ $openIssues }} kendala</li>@endif
            @if ($keep === 'active')<li class="{{ $chip }} bg-blue-50 text-blue-900">Keep sampai {{ $time($order->keep_until) }}</li>@endif
            @if ($keep === 'expired')<li class="{{ $chip }} bg-red-100 text-red-800">Keep lewat batas</li>@endif
            @if ($overpaidCents > 0)<li class="{{ $chip }} bg-amber-50 text-amber-900">Lebih bayar {{ $rp($overpaidCents) }}</li>@endif
            @if ($flags['open_reimbursement'])<li class="{{ $chip }} bg-amber-50 text-amber-900">Talangan belum diganti</li>@endif
        </ul>
    </div>

    @if (session('order_notice.type') === 'conflict')
        <div role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"><strong>Pesanan berubah.</strong> {{ session('order_notice.message') }}</div>
    @endif

    {{-- ORD-02e: tasks held in Qammaris App. Only shown while someone holds one; Super Admin can free a stuck task. --}}
    @if ($order->claims->isNotEmpty() || session('order_notice.section') === 'klaim')
        <section id="klaim" class="{{ $card }}" aria-labelledby="klaim-title" data-claims>
            <h2 id="klaim-title" class="text-base font-semibold text-gray-900">Dipegang di Qammaris App</h2>
            @include('admin.orders.v2._notice', ['section' => 'klaim'])
            <ul class="mt-2 space-y-2 text-sm">
                @foreach ($order->claims->sortBy(fn ($claim) => array_search($claim->task, ['preparation', 'courier_booking', 'handover'], true)) as $claim)
                    <li class="flex flex-wrap items-center justify-between gap-2">
                        <span class="min-w-0"><span class="font-semibold">{{ ['preparation' => 'Packing', 'courier_booking' => 'Pesan kurir/J&T', 'handover' => 'Serah ke kurir'][$claim->task] }}</span>
                            · {{ $claim->holder_display_name }} <span class="text-gray-500">sejak {{ $time($claim->claimed_at) }}</span></span>
                        @can('orders.owner')
                            <details class="w-full sm:w-auto" @if (old('_section') === 'klaim' && old('task') === $claim->task) open @endif>
                                <summary class="{{ $quiet }} cursor-pointer">Lepas klaim</summary>
                                <form method="POST" action="{{ route('admin.orders.v2.claims.release', [$order, $claim->task]) }}" class="mt-2 flex flex-wrap items-end gap-2">
                                    @csrf {!! $hidden('klaim') !!}<input type="hidden" name="task" value="{{ $claim->task }}">
                                    <label class="min-w-0 flex-1 text-xs font-medium text-gray-700">Alasan<input name="reason" required minlength="3" maxlength="200" value="{{ old('task') === $claim->task ? old('reason') : '' }}" class="{{ $input }}"></label>
                                    <button class="{{ $secondary }}" data-busy-label="Melepas…">Lepas</button>
                                </form>
                                @error('reason')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                            </details>
                        @endcan
                    </li>
                @endforeach
            </ul>
            @if ($order->claims->isEmpty())<p class="mt-2 text-sm text-gray-600">Tidak ada tugas yang dipegang.</p>@endif
        </section>
    @endif

    {{--
        ORD-04 stepper (Owner UAT): Konfirmasi → Pembayaran → Siapkan → Pengiriman → Selesai, derived from backend state
        (OnlineOrderStepper). Only the current step shows its form and one primary action; finished steps are one line;
        later steps are inert. Exceptions (Ada masalah, Keep, Link, Opsi lanjutan, Riwayat) sit in disclosures below.
    --}}
    @php
        $isOpen = fn (string $section, bool $default = false) => $default || old('_section') === $section || session('order_notice.section') === $section;
        $finished = $order->lifecycle === 'completed';
        $doneText = [
            'konfirmasi' => $order->source === 'website' && $order->created_by === null ? 'Pesanan website dikonfirmasi' : 'Data customer lengkap',
            'pembayaran' => $order->paidWithPoints() ? 'Lunas dengan poin & voucher' : 'Lunas '.$rp($received).($order->payment_method ? ' · '.(OnlineOrder::PAYMENT_METHODS[$order->payment_method] ?? '') : '').(config('orders.majoo_cashier') && $order->recorded_in_majoo ? ' · Majoo' : ''),
            'persiapan' => collect($order->packed_items ?? [])->sum('quantity').' barang dipacking',
            'pengiriman' => 'Diserahkan ke '.(OnlineOrderLabels::HANDED_TO[$order->handed_to] ?? '-').($order->handed_over_at ? ' · '.$time($order->handed_over_at) : ''),
            'selesai' => 'Pesanan selesai',
        ];
        $stepView = [
            'konfirmasi' => $order->lifecycle === 'draft' ? 'admin.orders.v2.sections.konfirmasi' : 'admin.orders.v2._links',
            'pembayaran' => 'admin.orders.v2.sections.pembayaran',
            'persiapan' => 'admin.orders.v2.sections.packing',
            'pengiriman' => 'admin.orders.v2.sections.pengiriman',
            'selesai' => 'admin.orders.v2.sections.pengiriman',
        ];
        $currentPosition = collect($steps)->search(fn ($step) => $step['state'] === 'current');
    @endphp

    {{-- UI-FIT-01: labels follow the stepper's own width (@container), not the screen: from 24rem (about 75px a step, iPads included)
         they show on up to two lines; narrower, the line below names the current step. --}}
    <nav aria-label="Tahap pesanan" class="@container rounded-xl border border-gray-200 bg-white px-3 py-3 sm:px-5" data-stepper>
        <ol class="grid grid-cols-5 gap-1">
            @foreach ($steps as $i => $step)
                <li class="flex min-w-0 flex-col items-center gap-1 text-center" data-step="{{ $step['key'] }}" data-state="{{ $step['state'] }}" @if ($step['state'] === 'current') aria-current="step" @endif>
                    <span aria-hidden="true" @class(['flex h-8 w-8 items-center justify-center rounded-full text-sm font-semibold',
                        'bg-gray-900 text-white' => $step['state'] === 'done',
                        'border-2 border-gray-900 bg-white text-gray-900' => $step['state'] === 'current',
                        'border border-gray-300 text-gray-400' => $step['state'] === 'todo'])>{{ $step['state'] === 'done' ? '✓' : $i + 1 }}</span>
                    <span @class(['hidden w-full text-xs leading-4 text-balance break-words @sm:block',
                        'font-semibold text-gray-900' => $step['state'] === 'current',
                        'text-gray-700' => $step['state'] === 'done',
                        'text-gray-400' => $step['state'] === 'todo'])><span class="line-clamp-2">{{ $step['label'] }}</span></span>
                    <span class="sr-only">{{ $step['label'] }}: {{ ['done' => 'selesai', 'current' => 'sekarang', 'todo' => 'belum'][$step['state']] }}</span>
                </li>
            @endforeach
        </ol>
        <p class="mt-2 text-center text-sm text-gray-700 @sm:hidden" aria-hidden="true">
            @if ($order->lifecycle === 'cancelled') Dibatalkan
            @elseif ($currentPosition !== false) Langkah {{ $currentPosition + 1 }} dari 5 · <strong>{{ $steps[$currentPosition]['label'] }}</strong>
            @else Pesanan selesai
            @endif
        </p>
    </nav>

    {{-- ADM-05: what was ordered comes first. Below xl the items sit right under the stepper; from xl they head the
         right column while the step column spans both rows (the 1fr row absorbs its extra height). --}}
    <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_24rem] xl:grid-rows-[auto_1fr] xl:items-start">
        <section id="ringkasan" class="scroll-mt-20 rounded-xl border border-gray-300 bg-white p-4 sm:p-5 xl:col-start-2 xl:row-start-1" aria-labelledby="items-title" data-order-items>
            <div class="flex items-baseline justify-between gap-3">
                <h2 id="items-title" class="text-base font-semibold text-gray-900">Produk dipesan</h2>
                <span class="text-sm text-gray-600" data-order-item-count>{{ $order->items->sum('quantity') }} barang</span>
            </div>
            @include('admin.orders.v2._notice', ['section' => 'ringkasan'])
            {{-- ORD-27: the result of "Ubah pesanan", with the message for the customer's chat. --}}
            @if (session('order_change'))
                <div class="mt-3 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-900" role="status" data-order-changed>
                    <p class="font-semibold">Pesanan diubah.</p>
                    <textarea id="change-message" hidden aria-hidden="true">{{ session('order_change.message') }}</textarea>
                    <p class="mt-1 whitespace-pre-line text-green-900/90 [overflow-wrap:anywhere]">{{ session('order_change.message') }}</p>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        @if (session('order_change.chat_url'))<a href="{{ session('order_change.chat_url') }}" target="_blank" rel="noopener noreferrer" class="{{ $primary }}">Kirim WhatsApp</a>@endif
                        <button type="button" class="{{ $secondary }}" data-copy="#change-message">Salin pesan</button>
                    </div>
                </div>
            @endif
            @if ($keepAgain)
                <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="status" data-keep-again>
                    <p class="font-semibold">Produk berubah: stok keep perlu dipisahkan ulang.</p>
                    <form method="POST" action="{{ route('admin.orders.v2.keep', [$order, 'stock']) }}" class="mt-2">
                        @csrf {!! $hidden('ringkasan') !!}
                        <button class="{{ $primary }} w-full" data-busy-label="Menyimpan…">Stok sudah saya pisahkan</button>
                    </form>
                </div>
            @endif
            @if (\App\Actions\Orders\ChangeOnlineOrder::changeable($order))
                <a href="{{ route('admin.orders.v2.edit', $order) }}" class="{{ $secondary }} mt-3 w-full" data-change-order>Ubah pesanan</a>
            @endif
            <ul class="mt-3 divide-y divide-gray-200 rounded-lg bg-gray-50 px-3">
                @foreach ($order->items as $item)
                    <li class="flex items-center gap-3 py-3" data-order-item>
                        <img src="{{ $item->product?->primaryImage?->image_url ?? asset('images/product-placeholder.svg') }}" alt="" loading="lazy" decoding="async" class="h-14 w-14 shrink-0 rounded-lg border border-gray-200 bg-white object-cover">
                        <span class="min-w-0 flex-1">
                            <span class="block break-words text-base font-semibold leading-snug text-gray-900"><span class="tabular-nums text-gray-500">{{ $item->quantity }}×</span> {{ $item->product_name }}</span>
                            <span class="mt-0.5 flex flex-wrap items-baseline justify-between gap-x-3 text-sm">
                                <span class="text-gray-600">{{ collect([$item->volume ? $item->volume.' ml' : null, $item->quantity > 1 ? '@ '.format_rupiah($item->unit_price) : null])->filter()->join(' · ') }}</span>
                                <span class="ml-auto font-semibold tabular-nums text-gray-900">{{ format_rupiah($item->lineTotal()) }}</span>
                            </span>
                        </span>
                    </li>
                @endforeach
            </ul>
            <dl class="mt-3 space-y-1 text-sm">
                @php($paperbagBenefit = $order->packagingBenefitLabel())
                @if ($paperbagBenefit || Rupiah::minorUnits($order->packagingFee()) > 0)<div class="flex justify-between"><dt class="text-gray-600">Paperbag</dt><dd class="tabular-nums">{{ $paperbagBenefit ? 'Gratis ('.$paperbagBenefit.')' : format_rupiah($order->packagingFee()) }}</dd></div>@endif
                @if ($order->shipping_payer === 'added_to_transfer' && $order->shipping_fee !== null)<div class="flex justify-between"><dt class="text-gray-600">Ongkir</dt><dd class="tabular-nums">{{ ($benefit = $order->shippingBenefitLabel()) ? 'Gratis ('.$benefit.')' : format_rupiah($order->shipping_fee) }}</dd></div>@endif
                {{-- MEMBER-02 step 4: the App's points and vouchers are their own line; Penyesuaian is what staff typed. --}}
                @php($memberDiscount = $order->memberRedemption())
                @php($otherAdjustments = $order->approvedAdjustmentCents() - ($memberDiscount ? Rupiah::minorUnits($memberDiscount->amount) : 0))
                @if ($memberDiscount)<div class="flex justify-between gap-3"><dt class="text-gray-600">{{ \App\Models\OnlineOrderAdjustment::MEMBER_REDEMPTION_LABEL }}</dt><dd class="tabular-nums" data-member-discount>{{ $rp(Rupiah::minorUnits($memberDiscount->amount)) }}</dd></div>@endif
                @if ($otherAdjustments !== 0)<div class="flex justify-between"><dt class="text-gray-600">Penyesuaian</dt><dd class="tabular-nums">{{ $rp($otherAdjustments) }}</dd></div>@endif
                <div class="flex justify-between text-base font-semibold"><dt>Total</dt><dd class="tabular-nums">{{ $rp($totalCents) }}</dd></div>
                @if ($received > 0)<div class="flex justify-between"><dt class="text-gray-600">Sudah diterima</dt><dd class="tabular-nums">{{ $rp($received) }}</dd></div>@endif
                @if ($refunded > 0)<div class="flex justify-between"><dt class="text-gray-600">Sudah dikembalikan</dt><dd class="tabular-nums">{{ $rp($refunded) }}</dd></div>@endif
                @if ($received > 0 && $remainingCents > 0 && $order->lifecycle !== 'cancelled')<div class="flex justify-between font-semibold text-red-800"><dt>Kurang bayar</dt><dd class="tabular-nums">{{ $rp($remainingCents) }}</dd></div>@endif
            </dl>
            @if ($memberBox)
                @include('admin.orders.v2._member-redemption')
            @endif
            {{-- ORD-27: an order made cheaper after payment: the store returns the difference, recorded here by staff. --}}
            @if ($overpaidCents > 0 && $order->refund_due_amount === null && $order->lifecycle !== 'cancelled')
                <div id="kelebihan" class="mt-3 scroll-mt-20 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" data-overpaid>
                    <p class="font-semibold">Customer lebih bayar {{ $rp($overpaidCents) }}. Kembalikan ke customer.</p>
                    @include('admin.orders.v2._notice', ['section' => 'kelebihan'])
                    <form method="POST" action="{{ route('admin.orders.v2.overpayment', $order) }}" class="mt-2 grid gap-2 sm:grid-cols-2" data-confirm="Catat {{ $rp($overpaidCents) }} sudah dikembalikan ke customer?">
                        @csrf {!! $hidden('kelebihan') !!}
                        <label class="text-xs font-medium text-gray-700">Lewat
                            <select name="refund_method" class="{{ $input }}">@foreach (OnlineOrder::PAYMENT_METHODS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
                        </label>
                        <label class="text-xs font-medium text-gray-700">Catatan <span class="font-normal">(opsional)</span><input name="reference" maxlength="80" placeholder="Contoh: BCA ke rek. customer" class="{{ $input }}"></label>
                        <button class="{{ $primary }} sm:col-span-2" data-busy-label="Menyimpan…">Sudah dikembalikan</button>
                    </form>
                </div>
            @endif
            <p class="mt-1 text-sm text-gray-600">{{ OnlineOrder::PACKAGING[$order->packaging] ?? 'Paperbag belum dipilih' }}</p>
        </section>

        <div class="min-w-0 space-y-3 xl:col-start-1 xl:row-span-2 xl:row-start-1">
            @if ($order->lifecycle === 'cancelled')
                <p class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" data-next-step>Pesanan dibatalkan {{ $time($order->closed_at) }}: {{ $order->cancel_reason }}</p>
            @endif
            {{-- The result of an action for a step that is no longer shown still appears here: a refusal (e.g. packing before
                 payment), or the success of the step that just finished (e.g. "Tandai Lunas" moves on to packing). --}}
            @php($shownStepSection = ['konfirmasi' => $order->lifecycle === 'draft' ? 'konfirmasi' : 'link', 'pembayaran' => 'pembayaran', 'persiapan' => 'packing', 'pengiriman' => 'pengiriman', 'selesai' => 'pengiriman'][$currentStep ?? 'selesai'])
            @if (in_array(session('order_notice.type'), ['error', 'success'], true) && in_array(session('order_notice.section'), ['konfirmasi', 'pembayaran', 'packing', 'pengiriman'], true) && session('order_notice.section') !== $shownStepSection)
                @php($noticeOk = session('order_notice.type') === 'success')
                <div role="{{ $noticeOk ? 'status' : 'alert' }}" data-order-notice="{{ session('order_notice.type') }}" @class(['rounded-lg border p-3 text-sm',
                    'border-green-200 bg-green-50 text-green-800' => $noticeOk, 'border-red-200 bg-red-50 text-red-800' => ! $noticeOk])>{{ session('order_notice.message') }}</div>
            @endif
            {{-- An open issue comes first; the step stays where it is. --}}
            @if ($openIssues > 0)
                @include('admin.orders.v2.sections.kendala')
            @endif

            <ol class="space-y-2" aria-label="Langkah pesanan">
                @foreach ($steps as $i => $step)
                    <li data-step-row="{{ $step['key'] }}" @if ($step['state'] === 'current' && ! $finished) data-step-current @endif>
                        @if ($step['state'] === 'current' && ! $finished)
                            <p class="mb-1.5 flex items-center gap-1.5 px-1 text-xs font-semibold uppercase tracking-wide text-[#8A6A2E]">
                                <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14"/><path d="m19 12-7 7-7-7"/></svg>
                                Langkah sekarang
                            </p>
                            @include($stepView[$step['key']], ['openSection' => true, 'card' => $currentCard])
                        @elseif ($step['key'] === 'selesai' && $finished)
                            @include($stepView[$step['key']], ['openSection' => true])
                        @elseif ($step['state'] === 'done')
                            <div class="flex min-h-12 items-center gap-3 rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm">
                                <span aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900 text-xs text-white">✓</span>
                                <span class="min-w-0"><span class="font-semibold text-gray-900">{{ $step['label'] }}</span> <span class="text-gray-600">· {{ $doneText[$step['key']] }}</span></span>
                            </div>
                        @else
                            <div class="flex min-h-11 items-center gap-3 rounded-xl border border-dashed border-gray-200 px-4 py-2 text-sm text-gray-400">
                                <span aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full border border-gray-300 text-xs">{{ $i + 1 }}</span>
                                <span>{{ $step['label'] }}
                                    {{-- ORD-26 (Owner 2026-11-16, B): the Biteship driver is not hidden until packing; staff see what it still needs. --}}
                                    @if ($step['key'] === 'pengiriman' && $biteshipEnabled && $order->fulfillment === 'local_delivery' && $order->courier_booking_responsibility === 'store' && $order->lifecycle !== 'cancelled')
                                        <span class="mt-0.5 flex flex-wrap gap-x-3 text-xs text-gray-600" data-biteship-checklist>
                                            <span>Pesan driver Biteship setelah:</span>
                                            @foreach (['Titik antar' => $order->deliveryPin() !== null, 'Lunas' => $order->payment_status === 'paid', 'Packing' => $order->preparation_status === 'packed'] as $need => $met)
                                                <span class="whitespace-nowrap {{ $met ? 'font-medium text-gray-900' : 'text-amber-800' }}" data-biteship-need="{{ $met ? 'done' : 'missing' }}">@if ($met)<span aria-hidden="true">✓ </span>{{ $need }}<span class="sr-only"> sudah</span>@else{{ $need }} belum @endif</span>
                                            @endforeach
                                        </span>
                                    @endif
                                </span>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>

            {{-- Customer change requests stay visible: they wait for a decision. --}}
            @if ($order->changeRequests->where('status', 'pending')->isNotEmpty() || $isOpen('perubahan'))
                <section id="perubahan" class="{{ $card }}" aria-labelledby="perubahan-title">
                    <h2 id="perubahan-title" class="text-base font-semibold text-gray-900">Permintaan perubahan dari customer</h2>
                    {{-- #250: a paperbag added once charges are locked would raise the bill; its Terapkan is gone, said once here. --}}
                    @php($raisesBill = fn ($change) => $order->chargesLocked() && ($change->changes['packaging'] ?? null) === 'paperbag' && $order->packaging !== 'paperbag')
                    @if ($order->changeRequests->where('status', 'pending')->contains($raisesBill))<p class="mt-1 text-xs text-gray-600" data-change-locked>{{ OnlineOrder::CHARGES_LOCKED }}</p>@endif
                    @include('admin.orders.v2._notice', ['section' => 'perubahan'])
                    @foreach ($order->changeRequests->sortByDesc('id') as $change)
                        <div class="mt-3 rounded-lg border p-3 text-sm {{ $change->status === 'pending' ? 'border-amber-300 bg-amber-50' : 'border-gray-200' }}">
                            <p class="text-xs text-gray-600">{{ $time($change->created_at) }} · {{ ['pending' => 'Menunggu ditinjau', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'][$change->status] }}</p>
                            <dl class="mt-2 space-y-1">
                                @foreach ($change->changes as $field => $value)
                                    <div><dt class="inline font-medium">{{ ['customer_name' => 'Nama', 'customer_phone' => 'HP', 'fulfillment' => 'Cara menerima', 'address' => 'Alamat', 'postcode' => 'Kode pos', 'location_url' => 'Lokasi', 'packaging' => 'Paperbag', 'customer_note' => 'Catatan'][$field] ?? $field }}:</dt>
                                        <dd class="inline break-words">{{ $field === 'fulfillment' ? (OnlineOrder::FULFILLMENTS[$value] ?? $value) : ($field === 'packaging' ? (OnlineOrder::PACKAGING[$value] ?? $value) : ($value ?? '—')) }}</dd></div>
                                @endforeach
                            </dl>
                            @if ($change->status === 'pending')
                                <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                    @unless ($raisesBill($change))
                                        <form method="POST" action="{{ route('admin.orders.v2.change-requests.decide', [$order, $change->id, 'approve']) }}" data-confirm="Terapkan perubahan ini ke pesanan?">
                                            @csrf {!! $hidden('perubahan') !!}<button class="{{ $secondary }} w-full" data-busy-label="…">Terapkan</button>
                                        </form>
                                    @endunless
                                    <form method="POST" action="{{ route('admin.orders.v2.change-requests.decide', [$order, $change->id, 'reject']) }}" class="flex gap-2">
                                        @csrf {!! $hidden('perubahan') !!}<input name="note" required minlength="5" maxlength="300" placeholder="Alasan untuk customer" aria-label="Alasan menolak" class="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 px-3 text-base"><button class="{{ $secondary }}" data-busy-label="…">Tolak</button>
                                    </form>
                                </div>
                                @if (array_key_exists('fulfillment', $change->changes))<p class="mt-1 text-xs text-gray-600">Ganti cara pengiriman dapat mengubah biaya: perlu Super Admin.</p>@endif
                            @elseif ($change->review_note)
                                <p class="mt-1 text-xs text-gray-600">{{ $change->review_note }}</p>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif

            {{-- Exceptions and less frequent tools, collapsed, after a divider so they read as outside the routine flow. --}}
            <div class="flex items-center gap-3 pt-3" role="separator" aria-label="Lainnya" data-flow-divider>
                <span class="h-px flex-1 bg-gray-200"></span>
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-400">Lainnya</span>
                <span class="h-px flex-1 bg-gray-200"></span>
            </div>
            @if ($open && $pending && ($order->payment_status !== 'paid' || $order->keep_status === 'active'))
                @include('admin.orders.v2.sections.keep')
            @endif
            @if ($openIssues === 0 && $order->lifecycle !== 'cancelled')
                @include('admin.orders.v2.sections.kendala')
            @endif
            @if ($order->lifecycle !== 'awaiting_customer')
                @include('admin.orders.v2._links', ['openSection' => $isOpen('link')])
            @endif
            @include('admin.orders.v2.sections.lanjutan')

            @can('orders.refund')
                @if ($received > 0 || $order->refund_status)
                    <details id="keuangan" class="{{ $card }}" @if ($isOpen('keuangan', in_array($order->refund_status, ['pending', 'partial', 'needs_reconciliation'], true))) open @endif>
                        <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2">
                            <span><span class="block text-base font-semibold text-gray-900">Keuangan</span><span class="block text-sm text-gray-600">Refund dan rekonsiliasi</span></span>
                            @include('admin.orders.v2._chevron')
                        </summary>
                        @include('admin.orders.v2._money-panel')
                    </details>
                @endif
            @endcan
        </div>

        <div class="min-w-0 space-y-3 xl:col-start-2 xl:row-start-2">
            {{-- MEMBER-03 (Owner 2026-12-24): who ordered. Chats, points and order notices are theirs; the parcel goes to the recipient below. --}}
            <details id="pemesan" class="{{ $card }}" @if ($isOpen('pemesan')) open @endif data-buyer>
                <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2">
                    <span class="min-w-0"><span class="block text-base font-semibold text-gray-900">Pemesan @if ($memberTier ?? null)<span class="ml-1 text-sm font-medium text-amber-800" data-member-tier>{{ $memberTier }}</span>@endif</span><span class="block break-words text-sm text-gray-600" data-buyer-summary>{{ match (true) {
                        $order->hasOtherBuyer() => ($order->buyer_name ?? 'Nama belum diisi').' · '.PhoneNumber::local($order->buyer_phone),
                        $order->customer_phone !== null => 'Sama dengan penerima',
                        default => 'Belum diisi',
                    } }}</span></span>
                    @include('admin.orders.v2._chevron')
                </summary>
                @include('admin.orders.v2._notice', ['section' => 'pemesan'])
                @if ($customerChatUrl)<a href="{{ $customerChatUrl }}" target="_blank" rel="noopener noreferrer" class="{{ $secondary }} mt-3 gap-2" data-whatsapp-button><x-icon name="whatsapp" class="text-[1.2rem] text-[#128C7E]" /> Chat pemesan di WhatsApp</a>@endif
                @if ($buyerEditable)
                    <form method="POST" action="{{ route('admin.orders.v2.buyer', $order) }}" class="mt-3 space-y-3" data-buyer-form>
                        @csrf {!! $hidden('pemesan') !!}
                        <label class="block text-sm font-medium text-gray-700">Nama pemesan<input name="buyer_name" value="{{ old('buyer_name', $order->buyer_name ?? ($order->hasOtherBuyer() ? ($memberBox['wallet']['name'] ?? null) : null)) }}" required minlength="2" maxlength="100" autocomplete="off" class="{{ $input }}"></label>
                        <label class="block text-sm font-medium text-gray-700">Nomor WhatsApp<input name="buyer_phone" type="tel" inputmode="tel" value="{{ old('buyer_phone', $order->hasOtherBuyer() ? PhoneNumber::local($order->buyer_phone) : null) }}" required maxlength="25" autocomplete="off" placeholder="08xx xxxx xxxx" class="{{ $input }}"></label>
                        <button class="{{ $primary }} sm:w-full" data-busy-label="Menyimpan…">Simpan pemesan</button>
                        @if ($order->hasOtherBuyer() && $order->customer_phone !== null)
                            <button name="same" value="1" formnovalidate class="{{ $secondary }} w-full" data-busy-label="Menyimpan…" data-confirm="Hapus pemesan {{ $order->buyer_name ?? PhoneNumber::local($order->buyer_phone) }}?" data-buyer-same>Sama dengan penerima</button>
                        @endif
                    </form>
                @endif
            </details>

            {{-- Editable recipient details. --}}
            <details id="detail" class="{{ $card }}" @if ($isOpen('detail')) open @endif>
                <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2">
                    <span class="min-w-0"><span class="block text-base font-semibold text-gray-900">Data penerima</span><span class="block truncate text-sm text-gray-600">{{ $order->customer_name ? $order->customer_name.' · '.PhoneNumber::local($order->customer_phone) : 'Belum diisi' }}</span></span>
                    @include('admin.orders.v2._chevron')
                </summary>
                <form method="POST" action="{{ route('admin.orders.v2.details', $order) }}" class="mt-3 space-y-4">
                    @csrf @method('PATCH') {!! $hidden('detail') !!}
                    @include('admin.orders.v2._notice', ['section' => 'detail'])
                    @include('admin.orders._customer-fields', ['order' => $order])
                    {{-- ORD-23/ORD-24, card #209: Sharelok, link, coordinates or the map; required for Dalam Kota while a courier can still be sent. --}}
                    <div data-show-for="local_delivery intercity" @unless (in_array(old('fulfillment', $order->fulfillment), ['local_delivery', 'intercity'], true)) hidden @endunless>
                        @include('admin.orders._pin-field', ['urlInputId' => 'location_url', 'pinValue' => old('location_url', $order->location_url), 'strict' => $order->staffFormNeedsPin(), 'customerCourier' => $order->customerBooksCourier(),
                            'localNow' => old('fulfillment', $order->fulfillment) === 'local_delivery', 'fulfillmentNow' => old('fulfillment', $order->fulfillment), 'fulfillmentControl' => '[name="fulfillment"]', 'withMap' => $order->staffCanMovePin()])
                    </div>
                    <label class="block text-sm font-medium text-gray-700">Catatan untuk staf<input name="staff_note" value="{{ old('staff_note', $order->staff_note) }}" maxlength="300" class="{{ $input }}"></label>
                    @if (config('orders.majoo_cashier'))<input type="hidden" name="recorded_in_majoo" value="{{ $order->recorded_in_majoo ? 1 : 0 }}">@endif
                    <button class="{{ $primary }} sm:w-full" data-busy-label="Menyimpan…">Simpan data penerima</button>
                </form>
            </details>

            {{-- Repeat customer. --}}
            <details id="pelanggan" class="{{ $card }}" @if ($isOpen('pelanggan')) open @endif>
                <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2">
                    <span><span class="block text-base font-semibold text-gray-900">Pelanggan langganan</span><span class="block text-sm text-gray-600">{{ $order->customer ? $order->customer->name : 'Belum dihubungkan' }}</span></span>
                    @include('admin.orders.v2._chevron')
                </summary>
                @include('admin.orders.v2._notice', ['section' => 'pelanggan'])
                @if ($order->customer)
                    {{-- MEMBER-03: a parcel for someone else has no place among the customer's own addresses. --}}
                    @if ($order->customer->addresses->isNotEmpty() && $open && $pending && ! $order->hasOtherBuyer())
                        <form method="POST" action="{{ route('admin.orders.v2.customer.address.use', $order) }}" class="mt-3 space-y-2">
                            @csrf {!! $hidden('pelanggan') !!}
                            <p class="text-sm font-medium text-gray-700">Alamat tersimpan</p>
                            @foreach ($order->customer->addresses as $address)
                                <button name="customer_address_id" value="{{ $address->id }}" class="flex min-h-11 w-full items-start gap-2 rounded-lg border px-3 py-2 text-left text-sm {{ $order->customer_address_id === $address->id ? 'border-black' : 'border-gray-200 hover:bg-gray-50' }}" data-busy-label="Memakai…">
                                    <span class="min-w-0"><span class="block font-medium">{{ $address->label }} · {{ $address->type === 'intercity' ? 'Luar kota' : 'Dalam kota' }}</span><span class="block text-gray-600">{{ $address->address }} {{ $address->postcode }}</span></span>
                                </button>
                            @endforeach
                        </form>
                    @endif
                    @if ($order->address && in_array($order->fulfillment, ['local_delivery', 'intercity'], true) && ! $order->customer_address_id && ! $order->hasOtherBuyer())
                        <form method="POST" action="{{ route('admin.orders.v2.customer.address', $order) }}" class="mt-3 flex flex-wrap items-end gap-2">
                            @csrf {!! $hidden('pelanggan') !!}
                            <label class="min-w-0 flex-1 text-sm font-medium text-gray-700">Simpan alamat ini sebagai<input name="label" required maxlength="40" placeholder="Rumah / Kantor" class="{{ $input }}"></label>
                            <button class="{{ $secondary }}" data-busy-label="…">Simpan alamat</button>
                        </form>
                    @endif
                @else
                    @foreach ($customerMatches as $match)
                        <form method="POST" action="{{ route('admin.orders.v2.customer', $order) }}" class="mt-2">
                            @csrf {!! $hidden('pelanggan') !!} <input type="hidden" name="customer_id" value="{{ $match->id }}">
                            <button class="{{ $secondary }} w-full justify-start" data-busy-label="…">Hubungkan ke {{ $match->name }} (nomor sama)</button>
                        </form>
                    @endforeach
                    @if ($order->buyerName() && $order->buyerPhone())
                        <form method="POST" action="{{ route('admin.orders.v2.customer', $order) }}" class="mt-2">
                            @csrf {!! $hidden('pelanggan') !!}
                            <button class="{{ $quiet }}" data-busy-label="…">Simpan sebagai pelanggan baru</button>
                        </form>
                    @elseif ($order->buyerPhone())
                        <p class="mt-2 text-sm text-gray-600" data-customer-needs-name>Isi nama pemesan dulu.</p>
                    @endif
                @endif
            </details>

            <details id="riwayat" class="{{ $card }}">
                <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2">
                    <span class="text-base font-semibold text-gray-900">Riwayat</span>@include('admin.orders.v2._chevron')
                </summary>
                <ol class="mt-3 space-y-2 text-sm">
                    @foreach ($order->events->reverse() as $event)
                        <li class="border-l-2 border-gray-200 pl-3">
                            <p class="text-gray-900"><span class="font-medium">{{ $event->actorLabel() }}</span> {{ OnlineOrderLabels::event($event) }}</p>
                            @if ($event->note)<p class="break-words text-gray-600">{{ $event->note }}</p>@endif
                            <p class="text-xs tabular-nums text-gray-500">{{ $time($event->created_at) }}</p>
                        </li>
                    @endforeach
                </ol>
            </details>
        </div>
    </div>
</div>
<p data-copy-feedback role="status" aria-live="polite" class="sr-only"></p>
@endsection

@push('scripts')
<script>
(() => {
    // Confirmation step for risky actions; a cancelled confirm leaves the form untouched (the PWA guard sees defaultPrevented).
    document.querySelectorAll('[data-order-v2] form').forEach((form) => form.addEventListener('submit', (event) => {
        const text = event.submitter?.dataset.confirm || form.dataset.confirm;
        if (text && !window.confirm(text)) event.preventDefault();
    }));
    const feedback = document.querySelector('[data-copy-feedback]');
    // Copy from a field (data-copy="#id") or a literal (data-copy-text). Fallback: a temporary selected text area.
    const copy = async (text) => {
        try { await navigator.clipboard.writeText(text); return true; } catch (error) {
            const area = Object.assign(document.createElement('textarea'), { value: text, readOnly: true });
            area.style.cssText = 'position:fixed;top:0;left:0;opacity:0;font-size:16px';
            document.body.append(area); area.select();
            let copied = false;
            try { copied = document.execCommand('copy'); } catch (fallbackError) { copied = false; }
            area.remove();
            return copied;
        }
    };
    document.querySelectorAll('[data-copy], [data-copy-text]').forEach((button) => button.addEventListener('click', async () => {
        const text = button.dataset.copyText ?? document.querySelector(button.dataset.copy).value;
        const label = button.textContent;
        const copied = await copy(text);
        button.textContent = copied ? 'Tersalin ✓' : 'Gagal menyalin';
        feedback.textContent = copied ? 'Tersalin.' : 'Salin otomatis tidak tersedia di browser ini.';
        setTimeout(() => { button.textContent = label; }, 2500);
    }));
    // Packing: the single action is enabled once every line is ticked (the server still checks exact quantities).
    document.querySelectorAll('[data-pack-form]').forEach((form) => {
        const lines = [...form.querySelectorAll('[data-pack-line]')];
        const submit = form.querySelector('[data-pack-submit]');
        const sync = () => { submit.disabled = !lines.every((line) => line.checked); };
        lines.forEach((line) => line.addEventListener('change', sync));
        sync();
    });
    // A link or a returned form result (#section) opens its collapsed section.
    const openTarget = (id) => document.getElementById(id)?.closest('details')?.setAttribute('open', '');
    document.querySelectorAll('[data-open-section]').forEach((link) => link.addEventListener('click', () => openTarget(link.dataset.openSection)));
    if (location.hash.length > 1) openTarget(decodeURIComponent(location.hash.slice(1)));
    // A refused form comes back without a #section: show what is wrong instead of the top of the page.
    document.querySelector('details [data-order-notice="error"]')?.scrollIntoView({ block: 'center' });
    // MEMBER-03: "Bukan" means the number is wrong, so the right one is typed next.
    document.querySelector('[data-member-ask-no]')?.addEventListener('click', (event) => {
        const phone = document.querySelector('[data-buyer-form] [name="buyer_phone"]');
        if (!phone) return;
        event.preventDefault();
        phone.value = '';
        phone.focus();
    });
    // Native share sheet (WhatsApp, Telegram, SMS, …) only where the browser supports it; never required.
    document.querySelectorAll('[data-share]').forEach((button) => {
        if (typeof navigator.share !== 'function') return;
        button.hidden = false;
        button.addEventListener('click', async () => {
            try { await navigator.share({ title: button.dataset.shareTitle, text: document.querySelector(button.dataset.share).value }); } catch (error) { /* closed by the user */ }
        });
    });
})();
</script>
@endpush
