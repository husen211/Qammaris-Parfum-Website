{{--
    MEMBER-02 step 4 (Owner 2026-12-13): the member's App points and vouchers on an order. Qammaris App checks and records
    every use; the discount shown is the App's answer. Shown only with the switch on (see memberBox()). MEMBER-03: a number
    the customer typed is matched with the chat first; "Ya" saves the order's own buyer as proven.
--}}
@php
    $row = $memberBox['row'];
    $details = $row?->details ?? [];
    $wallet = $memberBox['wallet'];
    $intent = $memberBox['pending'];
    $tiers = (array) config('orders.member_benefits.tiers');
    $rpWhole = fn (int $rupiah) => \App\Support\Rupiah::format(\App\Support\Rupiah::decimal($rupiah * 100));
    $chosenPoints = old('_section') === 'poin-member' ? old('points') : ($intent['points'] ?? ($details['points'] ?? null));
    $chosenVouchers = old('_section') === 'poin-member' ? (array) old('voucher_ids', []) : ($intent['voucher_ids'] ?? collect($details['vouchers'] ?? [])->pluck('id')->all());
    // The result of the last Pakai/Lepas already says what happened; the standing lines below would only repeat it.
    $noticeHere = session('order_notice.section') === 'poin-member';
    $formShown = $memberBox['editable'] && ($wallet['state'] ?? null) === 'member';
@endphp
<div id="poin-member" class="mt-3 scroll-mt-20 rounded-lg border border-gray-200 p-3 text-sm" data-member-redemption>
    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
        <h3 class="text-sm font-semibold text-gray-900">Poin &amp; voucher member</h3>
        @if (($wallet['state'] ?? null) === 'member')
            <span class="min-w-0 break-words text-gray-600" data-member-name>{{ $wallet['name'] }}@if ($wallet['tier'] && isset($tiers[$wallet['tier']])) · {{ $tiers[$wallet['tier']] }}@endif</span>
        @endif
    </div>
    @include('admin.orders.v2._notice', ['section' => 'poin-member'])
    @if ($memberBox['askNumber'])
        <form method="POST" action="{{ route('admin.orders.v2.buyer', $order) }}" class="mt-2 flex flex-wrap items-center gap-2" data-member-ask>
            @csrf {!! $hidden('poin-member') !!}
            <input type="hidden" name="buyer_name" value="{{ $order->buyer_name }}">
            <input type="hidden" name="buyer_phone" value="{{ $order->buyerPhone() }}">
            <p class="w-full text-gray-700">Customer chat dari <span class="font-medium tabular-nums text-gray-900">{{ \App\Support\PhoneNumber::grouped($order->buyerPhone()) }}</span>?</p>
            <button class="{{ $secondary }} min-w-24" data-busy-label="Menyimpan…">Ya</button>
            <a href="#pemesan" class="{{ $secondary }} min-w-24" data-open-section="pemesan" data-member-ask-no>Bukan</a>
        </form>
    @endif

    {{-- Any request still on the order lacks a clear answer (an in-flight one takes seconds); payment and packing wait for it.
         MEMBER-03: the customer's own request goes out again by itself; staff may still settle it here. --}}
    @php($pendingLine = match (true) {
        ! $intent || $noticeHere => null,
        $memberBox['customerAsked'] => ($intent['action'] === 'apply'
            ? 'Customer minta '.collect([$intent['points'] > 0 ? number_format($intent['points'], 0, ',', '.').' poin' : null, $intent['voucher_ids'] !== [] ? count($intent['voucher_ids']).' voucher' : null])->filter()->join(' · ')
            : 'Poin & voucher tidak jadi dipakai').'. Qammaris App belum menjawab, dicoba lagi otomatis.',
        $formShown => \App\Actions\Orders\MemberRedemptions::PENDING,
        $memberBox['releasable'] => \App\Actions\Orders\MemberRedemptions::PENDING_RELEASE,
        $memberBox['appMissing'] => \App\Actions\Orders\MemberRedemptions::PENDING_APP_MISSING,
        default => null,
    })
    @if ($pendingLine)
        <p class="mt-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-amber-900" role="status" data-member-unsure>{{ $pendingLine }}</p>
    @elseif ($memberBox['appMissing'] && ! $noticeHere)
        <p class="mt-2 text-amber-800" data-member-app-missing>{{ \App\Actions\Orders\MemberRedemptions::APP_MISSING }}</p>
    @endif
    @if ($row && ! $formShown)
        <p class="mt-2 break-words text-gray-700" data-member-applied>Dipakai: {{ collect([($details['points'] ?? 0) > 0 ? $details['points'].' poin' : null])->merge(collect($details['vouchers'] ?? [])->pluck('label'))->filter()->join(' · ') }}</p>
    @endif
    @if ($memberBox['numberChanged'])
        <p class="mt-1 text-xs text-amber-800" data-member-number-changed>Nomor berubah. Lepas dulu.</p>
    @endif

    @if ($memberBox['editable'])
        @if ($wallet['state'] === 'unavailable')
            @unless ($noticeHere || $pendingLine)<p class="mt-2 text-gray-600" data-member-unavailable>Qammaris App tidak menjawab. Muat ulang.</p>@endunless
        @elseif ($wallet['state'] === 'not_member')
            <p class="mt-2 text-gray-600" data-member-none>Belum member.</p>
        @else
            @php($usable = max(0, $wallet['points']['balance'] + $wallet['points']['applied']))
            <form method="POST" action="{{ route('admin.orders.v2.member-redemption', $order) }}" class="mt-2 space-y-3" data-member-form
                data-goods="{{ $memberBox['goods'] }}" data-usable="{{ $usable }}" data-point-value="{{ $wallet['points']['rupiah_per_point'] }}">
                @csrf {!! $hidden('poin-member') !!}
                <p class="text-gray-700" data-member-balance>Saldo <strong class="tabular-nums">{{ number_format($wallet['points']['balance'], 0, ',', '.') }} poin</strong>
                    <span class="text-gray-500">· {{ $rpWhole(max(0, $wallet['points']['balance']) * $wallet['points']['rupiah_per_point']) }}</span></p>
                <div class="flex items-end gap-2">
                    <label class="min-w-0 flex-1 text-xs font-medium text-gray-700">Poin
                        <input name="points" type="number" inputmode="numeric" min="0" step="1" value="{{ $chosenPoints }}" placeholder="0" class="{{ $input }} tabular-nums" data-member-points>
                    </label>
                    <button type="button" class="{{ $secondary }}" data-member-all>Pakai semua</button>
                </div>
                @if ($wallet['vouchers'] !== [])
                    <fieldset>
                        <legend class="text-xs font-medium text-gray-700">Voucher</legend>
                        <div class="mt-1 grid gap-2">
                            @foreach ($wallet['vouchers'] as $voucher)
                                <label class="flex min-h-11 cursor-pointer items-start gap-2.5 rounded-lg border border-gray-300 bg-white p-2.5 has-[:checked]:border-gray-900 has-[:checked]:bg-gray-50" data-member-voucher="{{ $voucher['kind'] }}">
                                    <input type="checkbox" name="voucher_ids[]" value="{{ $voucher['id'] }}" data-value="{{ $voucher['value'] }}" class="mt-0.5 h-5 w-5 shrink-0 accent-gray-900" @checked(in_array($voucher['id'], $chosenVouchers, true))>
                                    <span class="min-w-0">
                                        <span class="block font-medium text-gray-900">{{ $voucher['label'] }} · {{ $rpWhole($voucher['value']) }}</span>
                                        <span class="block text-xs text-gray-500">Min. {{ $rpWhole($voucher['min_spend']) }} · s.d. {{ \Illuminate\Support\Carbon::parse($voucher['expires_on'])->locale('id')->translatedFormat('j M Y') }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
                <div class="flex gap-2">
                    <button class="{{ $primary }} flex-1" data-busy-label="Menyimpan…" data-member-apply>Pakai</button>
                    @if ($memberBox['releasable'])
                        <button class="{{ $secondary }} min-h-12" formaction="{{ route('admin.orders.v2.member-redemption.release', $order) }}" formnovalidate data-busy-label="Melepas…" data-member-release>Lepas</button>
                    @endif
                </div>
            </form>
        @endif
    @endif

    {{-- Lepas outside the form when points cannot be added now (switch off, number changed, App not answering). --}}
    @if ($memberBox['releasable'] && ! $formShown)
        <form method="POST" action="{{ route('admin.orders.v2.member-redemption.release', $order) }}" class="mt-2"
            @unless ($memberBox['editable']) data-confirm="Kembalikan poin & voucher ke member? Total pesanan naik." @endunless>
            @csrf {!! $hidden('poin-member') !!}
            <button class="{{ $secondary }} w-full sm:w-auto" data-busy-label="Melepas…" data-member-release>Lepas</button>
        </form>
    @endif
</div>
<script>
// MEMBER-02: "Pakai semua" = as many points as the balance and what is left after the chosen vouchers allow (App rule §54).
document.querySelectorAll('[data-member-form]').forEach((form) => {
    form.querySelector('[data-member-all]')?.addEventListener('click', () => {
        const goods = Number(form.dataset.goods);
        const vouchers = [...form.querySelectorAll('input[name="voucher_ids[]"]:checked')].reduce((sum, box) => sum + Number(box.dataset.value), 0);
        const left = goods - Math.min(vouchers, goods);
        form.querySelector('[data-member-points]').value = Math.max(0, Math.min(Number(form.dataset.usable), Math.floor(left / Number(form.dataset.pointValue))));
    });
});
</script>
