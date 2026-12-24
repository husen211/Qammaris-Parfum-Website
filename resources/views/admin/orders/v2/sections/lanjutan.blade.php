{{-- ORD-03 "Opsi lanjutan": price adjustments (applied directly since ADM-01; older pending ones wait for Super Admin) and cancelling. --}}
@php($surchargeLocked = $order->chargesLocked())
@php($pendingAdjustments = $order->adjustments->where('status', 'pending')->count())
{{-- MEMBER-02 step 4: the member's points and vouchers are shown and changed in their own box, not here. --}}
@php($staffAdjustments = $order->adjustments->reject(fn ($adjustment) => $adjustment->isMemberRedemption()))
{{-- A closed order keeps only the adjustments that were made; without any there is nothing left to do or read here. --}}
@if ($open || $staffAdjustments->isNotEmpty() || $isOpen('harga'))
<details id="lanjutan" class="{{ $card }}" @if ($isOpen('harga') || ($open && $isOpen('batal')) || ($pendingAdjustments > 0 && auth()->user()->can('orders.approve-adjustment'))) open @endif>
    <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2">
        <span><span class="block text-base font-semibold text-gray-900">Opsi lanjutan</span><span class="block text-sm text-gray-600">{{ $pendingAdjustments > 0 ? $pendingAdjustments.' penyesuaian harga menunggu persetujuan' : ($open ? 'Penyesuaian harga, batalkan pesanan' : 'Penyesuaian harga') }}</span></span>
        @include('admin.orders.v2._chevron')
    </summary>

    <section id="harga" class="mt-3 scroll-mt-20" aria-labelledby="harga-title">
        <h3 id="harga-title" class="text-sm font-semibold text-gray-900">Penyesuaian harga</h3>
        @include('admin.orders.v2._notice', ['section' => 'harga'])
        @foreach ($staffAdjustments as $adjustment)
            <div class="mt-2 rounded-lg border border-gray-200 p-3 text-sm">
                <p class="flex justify-between gap-2"><span class="font-medium">{{ $adjustment->reason }}</span><span class="shrink-0 font-semibold tabular-nums">{{ format_rupiah($adjustment->amount) }}</span></p>
                <p class="mt-1 text-xs text-gray-500">{{ ['pending' => 'Menunggu persetujuan Super Admin', 'approved' => 'Diterapkan', 'rejected' => 'Ditolak'][$adjustment->status] }}{{ $adjustment->decision_note ? ' · '.$adjustment->decision_note : '' }}</p>
                @if ($adjustment->status === 'pending')
                    @can('orders.approve-adjustment')
                        {{-- Not while member points can still change: approving would move the base the App checked. --}}
                        @php($approvable = ! ($surchargeLocked && \App\Support\Rupiah::minorUnits($adjustment->amount) > 0) && ! \App\Actions\Orders\MemberRedemptions::locksGoods($order))
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            {{-- A locked Tambahan keeps only Tolak; the reason is the one line under the form below. --}}
                            @if ($approvable)
                                <form method="POST" action="{{ route('admin.orders.v2.adjustments.decide', [$order, $adjustment->id, 'approve']) }}" data-confirm="Setujui perubahan harga ini?">
                                    @csrf {!! $hidden('harga') !!}<button class="{{ $secondary }} w-full" data-busy-label="…">Setujui</button>
                                </form>
                            @endif
                            <form method="POST" action="{{ route('admin.orders.v2.adjustments.decide', [$order, $adjustment->id, 'reject']) }}" class="flex gap-2">
                                @csrf {!! $hidden('harga') !!}<input name="note" required minlength="5" maxlength="300" placeholder="Alasan tolak" aria-label="Alasan menolak" class="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 px-3 text-base"><button class="{{ $secondary }}" data-busy-label="…">Tolak</button>
                            </form>
                        </div>
                    @endcan
                @endif
            </div>
        @endforeach
        @if ($open && \App\Actions\Orders\MemberRedemptions::locksGoods($order))
            <p class="mt-2 text-sm text-gray-600" data-adjustment-member>{{ \App\Actions\Orders\MemberRedemptions::LOCKS_ADJUSTMENTS }}</p>
        @elseif ($open)
            {{-- MEMBER-02 (Owner 2026-12-13): no "Poin member" type any more; points are only used through Qammaris App. --}}
            <form method="POST" action="{{ route('admin.orders.v2.adjustments', $order) }}" class="mt-2 grid gap-3 sm:grid-cols-3" data-confirm="Terapkan penyesuaian harga ini? Total pesanan langsung berubah.">
                @csrf {!! $hidden('harga') !!}
                <label class="text-sm font-medium text-gray-700">Jenis
                    <select name="direction" class="{{ $input }}">
                        {{-- Tambahan only while the order can still ask for payment (OnlineOrder::chargesLocked()). --}}
                        @foreach (array_filter(['discount' => 'Potongan', 'surcharge' => $surchargeLocked ? null : 'Tambahan']) as $value => $label)<option value="{{ $value }}" @selected(old('direction') === $value)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label class="text-sm font-medium text-gray-700">Nominal (Rp)<input name="amount" data-rupiah-input inputmode="numeric" required value="{{ old('amount') }}" class="{{ $input }}"></label>
                <label class="text-sm font-medium text-gray-700">Alasan<input name="reason" required minlength="5" maxlength="300" value="{{ old('reason') }}" class="{{ $input }}"></label>
                <div class="sm:col-span-3"><button class="{{ $primary }}" data-busy-label="Menerapkan…">Terapkan penyesuaian</button>
                    <p class="mt-1 text-xs text-gray-500">Total langsung berubah dan tercatat di Riwayat.</p>
                    @if ($surchargeLocked)<p class="mt-1 text-xs text-gray-500" data-surcharge-locked>{{ \App\Models\OnlineOrder::CHARGES_LOCKED }}</p>@endif</div>
            </form>
        @endif
    </section>

    @if ($open)
        <section id="batal" class="mt-5 scroll-mt-20 border-t border-gray-100 pt-4" aria-labelledby="batal-title">
            <h3 id="batal-title" class="text-sm font-semibold text-gray-900">Batalkan pesanan</h3>
            @include('admin.orders.v2._notice', ['section' => 'batal'])
            @if (! auth()->user()->can('orders.cancel', $order))
                <p class="mt-1 text-sm text-gray-600">Pesanan yang sudah diserahkan hanya dapat dibatalkan Super Admin.</p>
            @else
                @include('admin.orders.v2._cancel-form')
            @endif
        </section>
    @endif
</details>
@endif
