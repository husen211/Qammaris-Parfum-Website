@use('App\Models\OnlineOrder')
{{-- The payment ledger with "Batalkan entri" (orders.refund): in the Pembayaran step, and in Keuangan whenever that step is not open (WEB-03 QC). --}}
@if ($order->payments->isNotEmpty())
    <ul class="mt-3 divide-y divide-gray-100 text-sm" aria-label="Catatan pembayaran">
        @foreach ($order->payments as $entry)
            @php($reversed = $order->payments->contains('reverses_id', $entry->id))
            <li class="flex flex-wrap items-start justify-between gap-2 py-2 {{ $reversed ? 'text-gray-400 line-through' : '' }}">
                <span class="min-w-0">
                    <span class="block font-medium {{ $entry->basis === 'reversal' ? 'text-red-700' : 'text-gray-900' }}">{{ $entry->basis === 'reversal' ? 'Pembatalan entri' : ($entry->type === 'refund' ? 'Refund' : 'Pembayaran') }}</span>
                    <span class="block text-xs text-gray-500">{{ OnlineOrder::PAYMENT_METHODS[$entry->method] ?? '' }} · {{ $entry->recorder?->name }} · {{ $time($entry->created_at) }}</span>
                </span>
                <span class="shrink-0 font-semibold tabular-nums">{{ $entry->basis === 'reversal' ? '−' : '' }}{{ format_rupiah($entry->amount) }}</span>
                @can('orders.refund')
                    {{-- Once Selesai, handed over or a driver is booked, only a refund can be undone (OnlineOrder::paymentEntriesLocked()). --}}
                    @if ($entry->basis !== 'reversal' && ! $reversed && ! ($entry->type === 'payment' && $order->paymentEntriesLocked()))
                        <details class="w-full">
                            <summary class="inline-flex min-h-9 cursor-pointer items-center text-xs font-semibold text-red-700">Batalkan entri ini…</summary>
                            <form method="POST" action="{{ route('admin.orders.money.reverse', [$order, $entry->id]) }}" class="mt-2 flex flex-wrap items-end gap-2" data-confirm="Batalkan entri ini? Entri asli tetap terlihat.">
                                @csrf {!! $hidden($section) !!}
                                <label class="min-w-0 flex-1 text-xs font-medium text-gray-700">Alasan<input name="reason" required maxlength="300" class="{{ $input }}"></label>
                                <button class="{{ $secondary }}" data-busy-label="Membatalkan…">Batalkan entri</button>
                            </form>
                        </details>
                    @endif
                @endcan
            </li>
        @endforeach
    </ul>
@endif
