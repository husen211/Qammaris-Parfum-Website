<?php

namespace App\Actions\Orders;

use App\Console\Commands\ExpireUnpaidOrders;
use App\Exceptions\ExpenseAlreadyLinked;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\OrderActionNotAllowed;
use App\Exceptions\OrderRevisionConflict;
use App\Exceptions\OrderValidationFailed;
use App\Exceptions\PaymentRequired;
use App\Exceptions\ProofRequired;
use App\Exceptions\TaskAlreadyClaimed;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderClaim;
use App\Models\OnlineOrderCost;
use App\Models\OnlineOrderEvent;
use App\Models\OnlineOrderIssue;
use App\Models\User;
use App\Support\DeliveryPin;
use App\Support\OnlineOrderLabels;
use App\Support\OnlineOrderMoney;
use App\Support\OnlineOrderV2State;
use App\Support\OrderActor;
use App\Support\OrderApi\AppEmployees;
use App\Support\OwnerApi\OwnerApi;
use App\Support\Rupiah;
use Closure;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * V2 order state operations (ORD-02c slice 3). Shared by the Admin PWA (ORD-02d) and API v1 (ORD-02e).
 *
 * Every operation locks the order, refuses legacy rows, checks the expected revision when given, applies one
 * logical change as one revision with one event, and completes the order when the completion rule holds.
 * Repeating a step that already happened with the same data is a no-op (no revision, no event).
 */
class OnlineOrderFulfillment
{
    public const COURIER_PROVIDERS = ['maxim', 'gosend', 'grab', 'other'];

    private const JNT_RANK = ['not_requested' => 0, 'pickup_requested' => 1, 'qr_available' => 2, 'picked_up' => 3];

    /** Event written by the last applied operation, null for a no-op. */
    public ?OnlineOrderEvent $lastEvent = null;

    private ?array $pendingEvent = null;

    /** Set by an operation that changes only stored detail (ORD-14 driver info): saved without a revision or event. */
    private bool $saveQuietly = false;

    /** ORD-14: Biteship statuses that end a booking before the parcel left the store. */
    /** Card #209: the refusal when someone records by hand what Biteship records itself. */
    public const BITESHIP_AUTOMATIC = 'Kurir pesanan ini dipesan lewat Biteship. Paket diambil dan diterima tercatat otomatis dari status Biteship, tidak ditandai manual.';

    public const BITESHIP_ENDED = ['courier_not_found', 'rejected', 'cancelled', 'disposed'];

    /** ORD-14: Biteship statuses that mean the driver has the parcel. */
    public const BITESHIP_CARRYING = ['picked', 'in_transit', 'dropping_off', 'delivered'];

    public function startPreparation(OnlineOrder $order, int $revision, OrderActor $actor): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor): void {
            $this->assertActive($order);
            $this->assertPaid($order);
            $this->assertClaim($order, $actor, 'preparation');
            if ($order->preparation_status === 'preparing') {
                return;
            }
            if ($order->preparation_status === 'packed') {
                throw new InvalidOrderTransition('Pesanan ini sudah selesai dipacking.');
            }
            $order->preparation_status = 'preparing';
            $this->record('preparation_started', 'Mulai disiapkan');
        });
    }

    /**
     * Packing is confirmed only with every order line at exactly its ordered quantity (contract §8.2).
     * Missing stock is an issue (`stock_problem`), not a packed order.
     *
     * @param  list<array{line_id: string, quantity: int}>  $packedItems
     */
    public function pack(OnlineOrder $order, int $revision, OrderActor $actor, array $packedItems): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $packedItems): void {
            $this->assertActive($order);
            $this->assertPaid($order);
            // MEMBER-02 step 4: packing makes the App count the goods as sold, after which nothing can be given back.
            if ($order->member_redemption_pending !== null) {
                throw new InvalidOrderTransition(MemberRedemptions::PENDING);
            }
            $this->assertClaim($order, $actor, 'preparation');
            $packed = $this->validatePackedItems($order, $packedItems);
            if ($order->preparation_status === 'packed') {
                if ($order->packed_items === $packed) {
                    return;
                }
                throw new InvalidOrderTransition('Packing sudah dikonfirmasi dengan jumlah lain. Buka kendala bila ada yang salah.');
            }
            if ($order->handover_status === 'handed_over') {
                throw new InvalidOrderTransition('Pesanan sudah diserahkan.');
            }
            $order->packed_items = $packed;
            $order->preparation_status = 'packed';
            $this->record('packed', collect($packed)->sum('quantity').' barang dipacking');
        });
    }

    /**
     * Keep (D9): the customer reserves the items, payment may follow. Default 24 hours. Staff confirm by hand that
     * stock is set aside; past the deadline the order needs action but is never cancelled automatically.
     */
    public function startKeep(OnlineOrder $order, int $revision, OrderActor $actor, int $hours = 24): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($hours): void {
            if (! in_array($order->lifecycle, ['awaiting_customer', 'active'], true) || $order->handover_status === 'handed_over' || $order->payment_status !== 'unpaid') {
                throw new InvalidOrderTransition('Keep hanya untuk pesanan yang belum dibayar dan belum diserahkan.');
            }
            if ($order->keep_status === 'active') {
                throw new InvalidOrderTransition('Pesanan ini sudah di-keep. Perpanjang bila perlu.');
            }
            $this->assertKeepHours($hours);
            $order->keep_status = 'active';
            $order->keep_until = now()->addHours($hours);
            $order->keep_stock_confirmed_at = null;
            $order->keep_stock_confirmed_by = null;
            $this->record('keep_started', "Keep {$hours} jam");
        });
    }

    public function confirmKeepStock(OnlineOrder $order, int $revision, OrderActor $actor): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor): void {
            $this->assertKeepActive($order);
            if ($order->keep_stock_confirmed_at !== null) {
                return;
            }
            $order->keep_stock_confirmed_at = now();
            $order->keep_stock_confirmed_by = $actor->user?->id;
            $this->record('keep_stock_set_aside', 'Stok sudah dipisahkan oleh '.$actor->displayName);
        });
    }

    public function extendKeep(OnlineOrder $order, int $revision, OrderActor $actor, int $hours): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($hours): void {
            $this->assertKeepActive($order);
            $this->assertKeepHours($hours);
            $order->keep_until = now()->addHours($hours);
            $this->record('keep_extended', "Keep diperpanjang {$hours} jam");
        });
    }

    /** Ends the keep; the stock is free again. The order itself stays open until cancelled or paid. */
    public function releaseKeep(OnlineOrder $order, int $revision, OrderActor $actor, string $reason): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($reason): void {
            $this->assertKeepActive($order);
            $reason = trim($reason);
            if (mb_strlen($reason) < 5) {
                throw new OrderValidationFailed('Tuliskan alasan keep dilepas.', ['reason' => 'Minimal 5 karakter']);
            }
            $order->keep_status = 'released';
            $this->record('keep_released', $reason);
        });
    }

    /**
     * Atomic task claim (contract §8.1). The order row is locked and the (order, task) key is unique. A task held by
     * someone else answers `task_already_claimed`, which takes precedence over `revision_conflict`; the same holder
     * claiming again is a no-op. Claims are App work; Website admins never need one (Admin PWA backup path).
     */
    public function claim(OnlineOrder $order, ?int $revision, OrderActor $actor, string $task): OnlineOrder
    {
        if (! $actor->isApp()) {
            throw new OrderActionNotAllowed('Klaim tugas hanya dari Qammaris App.');
        }

        return $this->run($order, null, $actor, function (OnlineOrder $order) use ($actor, $task, $revision): void {
            if (! in_array($task, OnlineOrderClaim::TASKS, true)) {
                throw new OrderValidationFailed('Tugas tidak dikenal.', ['task' => 'preparation, courier_booking, atau handover']);
            }
            // Locking read: always the latest committed claim, whatever the isolation level.
            $existing = $order->claims()->where('task', $task)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->holder_app_user_id === $actor->appUserId) {
                    return;
                }
                throw new TaskAlreadyClaimed($task, $existing->holder_app_user_id, $existing->holder_display_name, $existing->claimed_at->utc()->format('Y-m-d\TH:i:s\Z'));
            }
            if ($revision !== null && $order->revision !== $revision) {
                throw new OrderRevisionConflict($order->revision);
            }
            $this->assertActive($order);
            // A claim on an unpaid order would show it as being handled (queue `preparing`) and block others later.
            $this->assertPaid($order);
            $done = match ($task) {
                'preparation' => $order->preparation_status === 'packed',
                'courier_booking' => ! ($order->fulfillment === 'intercity' || ($order->fulfillment === 'local_delivery' && $order->courier_booking_responsibility === 'store'))
                    || $order->handover_status === 'handed_over',
                'handover' => $order->handover_status === 'handed_over',
            };
            if ($done) {
                throw new InvalidOrderTransition("Tugas {$task} tidak diperlukan atau sudah selesai untuk pesanan ini.");
            }
            try {
                $order->claims()->create(['task' => $task, 'holder_app_user_id' => $actor->appUserId, 'holder_display_name' => Str::limit($actor->displayName, 57), 'claimed_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                // Defence in depth; the row lock already serialises claims on this order.
                $holder = $order->claims()->where('task', $task)->lockForUpdate()->firstOrFail();
                throw new TaskAlreadyClaimed($task, $holder->holder_app_user_id, $holder->holder_display_name, $holder->claimed_at->utc()->format('Y-m-d\TH:i:s\Z'));
            }
            $this->record('claimed', "Klaim {$task}");
        });
    }

    /** The holder releases their claim; releasing someone else's needs owner/Super Admin and a reason. */
    public function releaseClaim(OnlineOrder $order, ?int $revision, OrderActor $actor, string $task, ?string $reason = null): OnlineOrder
    {
        return $this->run($order, null, $actor, function (OnlineOrder $order) use ($actor, $task, $revision, $reason): void {
            $claim = $order->claims()->where('task', $task)->lockForUpdate()->first();
            if (! $claim) {
                return;
            }
            $own = $actor->isApp() && $claim->holder_app_user_id === $actor->appUserId;
            if (! $own) {
                if (! $actor->isOwner()) {
                    throw new OrderActionNotAllowed('Klaim milik orang lain hanya bisa dilepas owner.');
                }
                if (mb_strlen(trim((string) $reason)) < 3) {
                    throw new OrderValidationFailed('Tuliskan alasan melepas klaim orang lain.', ['reason' => 'Wajib']);
                }
            }
            if ($revision !== null && $order->revision !== $revision) {
                throw new OrderRevisionConflict($order->revision);
            }
            $claim->delete();
            $this->record('claim_released', "Lepas {$task} dari {$claim->holder_display_name}".($own ? '' : ': '.trim((string) $reason)));
        });
    }

    /** QR from J&T: stored privately; also marks `qr_available` in the same revision (contract §8.4). */
    public function storeJntQr(OnlineOrder $order, int $revision, OrderActor $actor, string $bytes, string $mime): OnlineOrder
    {
        $path = 'order-qr/'.$order->public_id.'/'.Str::ulid().($mime === 'image/png' ? '.png' : '.jpg');
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new RuntimeException('QR could not be stored.');
        }
        try {
            return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $path, $mime): void {
                $this->assertActive($order);
                if ($order->fulfillment !== 'intercity' || $order->jnt_status === 'picked_up') {
                    throw new InvalidOrderTransition('QR J&T hanya untuk pesanan luar kota yang belum dipickup.');
                }
                $this->assertPaid($order);
                $this->assertClaim($order, $actor, 'courier_booking');
                $order->jnt_qr_path = $path;
                $order->jnt_qr_mime = $mime;
                if (self::JNT_RANK[$order->jnt_status ?? 'not_requested'] < self::JNT_RANK['qr_available']) {
                    $order->jnt_status = 'qr_available';
                    $order->jnt_pickup_requested_at ??= now();
                }
                $this->record('jnt_qr_available', 'QR J&T diunggah');
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
    }

    /**
     * Cost from Qammaris App keyed by the real expense ID (contract §8.5): one expense, one order; an older or equal
     * source_version is a no-op; funding must add up; reimbursement equals the staff-advance part; approval needs
     * attached proof or an Owner waiver.
     *
     * @param  array{kind: string, status: string, amount: int, funding: list<array{source: string, amount: int}>, reimbursement: array, source_version: int}  $data
     */
    public function upsertCost(OnlineOrder $order, ?int $revision, OrderActor $actor, string $expenseRef, array $data): OnlineOrder
    {
        if (! $actor->isApp()) {
            throw new OrderActionNotAllowed('Biaya dan reimburse dicatat dari Qammaris App.');
        }
        $sources = array_column($data['funding'], 'amount', 'source');
        $fields = [];
        if (count($sources) !== count($data['funding'])) {
            $fields['funding'] = 'Satu sumber dana satu baris';
        } elseif (array_sum($sources) !== $data['amount']) {
            $fields['funding'] = 'Jumlah funding harus sama dengan amount';
        }
        $advance = $sources['staff_advance'] ?? 0;
        $reimbursement = $data['reimbursement'];
        if ($reimbursement['amount'] !== $advance) {
            $fields['reimbursement.amount'] = 'Harus sama dengan bagian staff_advance';
        } elseif (($advance === 0) !== ($reimbursement['status'] === 'not_applicable')) {
            $fields['reimbursement.status'] = 'not_applicable hanya bila tidak ada talangan staf';
        }
        if ($fields) {
            throw new OrderValidationFailed('Data biaya tidak valid.', $fields);
        }
        if (in_array($reimbursement['status'], ['approved', 'paid'], true)
            && ! ($reimbursement['proof'] === 'attached' || ($reimbursement['proof'] === 'waived' && ! empty($reimbursement['waiver'])))) {
            throw new ProofRequired('Reimburse disetujui/dibayar wajib bukti terlampir atau pengecualian Owner.');
        }

        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $expenseRef, $data, $reimbursement): void {
            $existing = OnlineOrderCost::query()->where('expense_ref', $expenseRef)->lockForUpdate()->first();
            if ($existing && $existing->online_order_id !== $order->id) {
                throw new ExpenseAlreadyLinked('Expense ini sudah terhubung ke order lain.');
            }
            if ($existing && $data['source_version'] <= $existing->source_version) {
                return;
            }
            if ($existing?->isWebsiteOrigin()) {
                $this->applyAppReimbursement($order, $existing, $actor, $reimbursement, $data['source_version']);

                return;
            }
            if ($reimbursement['proof'] === 'waived') {
                $this->assertWaiverDecision($existing?->waiver, (array) $reimbursement['waiver'], $actor);
            }
            $attributes = [
                'kind' => $data['kind'], 'status' => $data['status'], 'amount' => Rupiah::decimal($data['amount'] * 100),
                'funding' => $data['funding'], 'reimbursement_status' => $reimbursement['status'],
                'reimbursement_amount' => Rupiah::decimal($reimbursement['amount'] * 100), 'proof' => $reimbursement['proof'],
                'waiver' => $reimbursement['waiver'] ?? null, 'reimbursement_updated_at' => Carbon::parse($reimbursement['updated_at']),
                'source_version' => $data['source_version'],
            ];
            try {
                if ($existing) {
                    $existing->update($attributes);
                } else {
                    $order->costs()->create($attributes + ['expense_ref' => $expenseRef, 'reported_by_app_user_id' => $actor->appUserId,
                        'reported_by_name' => Str::limit($actor->displayName, 57), 'reported_at' => now()]);
                }
            } catch (UniqueConstraintViolationException) {
                throw new ExpenseAlreadyLinked('Expense ini sudah terhubung ke order lain.');
            }
            $this->record($existing ? 'cost_updated' : 'cost_recorded', $data['kind'].' Rp'.number_format($data['amount'], 0, ',', '.').' · reimburse '.$reimbursement['status']);
        });
    }

    /**
     * ORD-08 "Uang siapa" (Owner 2026-10-17). Staff Order sees the active Qammaris App employees (`staff:<app user id>`),
     * the cashier and the customer. The Owner, who books from Jakarta with GoPay, sees "Uang saya" instead of the
     * employees. The payer already recorded on the order always stays selectable.
     *
     * @return array<string, string> payer key => label
     */
    public static function courierCostPayers(OrderActor $actor, ?OnlineOrderCost $current = null): array
    {
        $payers = [];
        if ($actor->isOwner()) {
            $payers['owner'] = 'Uang saya (GoPay Owner)';
        } else {
            // Never asks the App here (this runs inside the order's row lock); the order page refreshes the list.
            foreach (AppEmployees::known() as $id => $name) {
                $payers['staff:'.$id] = $name;
            }
        }
        $payers += ['cashier' => 'Kasir', 'customer' => 'Customer bayar driver'];
        if ($current && ($key = self::courierCostPayer($current)) !== null && ! isset($payers[$key])) {
            $payers[$key] = AppEmployees::nameOf($current->advanced_by_app_user_id, $current->advanced_by_name) ?? ($key === 'owner' ? 'Dana Owner' : $key);
        }

        return $payers;
    }

    /** Payer key of a recorded website-origin cost, as used by the "Uang siapa" choice. */
    public static function courierCostPayer(OnlineOrderCost $cost): ?string
    {
        if ($cost->advanced_by_app_user_id) {
            return 'staff:'.$cost->advanced_by_app_user_id;
        }

        return ['owner_fund' => 'owner', 'cashier_cash' => 'cashier', 'customer_direct' => 'customer'][$cost->funding[0]['source'] ?? ''] ?? null;
    }

    /**
     * ORD-08 (Owner 2026-10-17): ongkir actually paid to the courier and whose money paid it, entered on the Website
     * when the courier is booked and editable afterwards. One website-origin cost per order.
     */
    public function recordCourierCost(OnlineOrder $order, int $revision, OrderActor $actor, int $amount, string $payer): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $amount, $payer): void {
            if (! in_array($order->fulfillment, ['local_delivery', 'intercity'], true)) {
                throw new InvalidOrderTransition('Ongkir kurir hanya untuk pesanan yang dikirim.');
            }
            if (($note = $this->applyCourierCost($order, $actor, $amount, $payer)) !== null) {
                $this->record('courier_cost', $note);
            }
        });
    }

    /**
     * Creates or edits the order's website-origin cost; an edit bumps source_version so Qammaris App re-imports it.
     * A staff advance is sent as `submitted`; the App turns it into that employee's approved reimbursement and
     * reports the status back (applyAppReimbursement). Returns the audit note, or null when nothing changed.
     */
    private function applyCourierCost(OnlineOrder $order, OrderActor $actor, int $amount, string $payer): ?string
    {
        if ($actor->user === null) {
            throw new OrderActionNotAllowed('Ongkir kurir dicatat dari halaman pesanan Website.');
        }
        $cost = $order->costs()->where('origin', 'website')->lockForUpdate()->first();
        $payers = self::courierCostPayers($actor, $cost);
        $fields = [];
        if ($amount < 1 || $amount > 100000000) {
            $fields['cost_amount'] = 'Isi ongkir yang dibayar ke kurir';
        }
        if (! array_key_exists($payer, $payers)) {
            $fields['cost_payer'] = 'Pilih uang siapa';
        }
        if ($fields) {
            throw new OrderValidationFailed('Isi ongkir ke kurir dan uang siapa.', $fields);
        }
        // Staff advance: the App employee chosen from the App's own list, linked by account ID.
        $advancerId = str_starts_with($payer, 'staff:') ? substr($payer, 6) : null;
        $advancer = $advancerId !== null ? $payers[$payer] : null;
        $source = $advancerId !== null ? 'staff_advance' : ['owner' => 'owner_fund', 'cashier' => 'cashier_cash', 'customer' => 'customer_direct'][$payer];

        if ($cost && Rupiah::minorUnits($cost->amount) === $amount * 100 && ($cost->funding[0]['source'] ?? null) === $source && $cost->advanced_by_app_user_id === $advancerId) {
            return null;
        }
        if ($cost?->reimbursement_status === 'paid') {
            throw new InvalidOrderTransition('Reimburse ongkir ini sudah dibayar di Qammaris App. Minta Owner mengoreksinya di App.');
        }
        $this->storeCourierCost($order, $cost, $amount, $source, $advancerId, $advancer, $actor->user->id, $actor->displayName);

        return 'ongkir kurir Rp'.number_format($amount, 0, ',', '.').' · '.($advancer !== null ? 'ditalangi '.$advancer : ['owner' => 'dana Owner', 'cashier' => 'uang kasir', 'customer' => 'customer bayar driver'][$payer]);
    }

    private function storeCourierCost(OnlineOrder $order, ?OnlineOrderCost $cost, int $amount, string $source, ?string $advancerId, ?string $advancer, ?int $recordedBy, string $reporter): void
    {
        $attributes = [
            'kind' => 'actual_shipping', 'status' => 'active', 'amount' => Rupiah::decimal($amount * 100),
            'funding' => [['source' => $source, 'amount' => $amount]], 'advanced_by_name' => $advancer, 'advanced_by_app_user_id' => $advancerId,
            'reimbursement_status' => $advancer !== null ? 'submitted' : 'not_applicable',
            'reimbursement_amount' => Rupiah::decimal($advancer !== null ? $amount * 100 : 0), 'proof' => 'pending', 'waiver' => null,
            'reimbursement_updated_at' => now(), 'recorded_by_user_id' => $recordedBy, 'reported_at' => now(),
        ];
        if ($cost) {
            $cost->update($attributes + ['source_version' => $cost->source_version + 1]);
        } else {
            $order->costs()->create($attributes + ['expense_ref' => 'exp_'.bin2hex(random_bytes(16)), 'origin' => 'website', 'source_version' => 1,
                'reported_by_app_user_id' => '', 'reported_by_name' => Str::limit($reporter, 57)]);
        }
    }

    /**
     * App report on a website-origin cost: only the reimbursement status, proof and waiver of the version it saw.
     * A report for an amount the Website has since changed is stale and ignored; the App re-imports the edit.
     * The audit event is written WITHOUT a new order revision: the report changes nothing staff work on, and a
     * bump would turn the next click on an open order page into a false "Pesanan berubah" conflict (ORD-08 UAT).
     */
    private function applyAppReimbursement(OnlineOrder $order, OnlineOrderCost $cost, OrderActor $actor, array $reimbursement, int $sourceVersion): void
    {
        if (Rupiah::minorUnits($cost->reimbursement_amount) !== $reimbursement['amount'] * 100) {
            return;
        }
        if ($reimbursement['proof'] === 'waived') {
            $this->assertWaiverDecision($cost->waiver, (array) $reimbursement['waiver'], $actor);
        }
        $cost->update([
            'reimbursement_status' => $reimbursement['status'], 'proof' => $reimbursement['proof'], 'waiver' => $reimbursement['waiver'] ?? null,
            'reimbursement_updated_at' => Carbon::parse($reimbursement['updated_at']), 'source_version' => $sourceVersion,
        ]);
        $this->lastEvent = $order->events()->create([
            'kind' => 'cost_reimbursement', 'note' => Str::limit('reimburse ongkir '.($cost->advanced_by_name ?? '-').' · '.$reimbursement['status'], 197), 'stage' => $order->stage,
        ] + $actor->eventAttributes());
    }

    /** Store or customer books the local driver. Only while nothing is handed over. */
    public function setCourierResponsibility(OnlineOrder $order, int $revision, OrderActor $actor, string $responsibility): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($responsibility): void {
            if ($order->fulfillment !== 'local_delivery' || $order->handover_status !== 'pending') {
                throw new InvalidOrderTransition('Siapa yang memesan kurir hanya bisa diatur untuk kirim dalam kota sebelum diserahkan.');
            }
            if (! in_array($responsibility, ['store', 'customer'], true)) {
                throw new OrderValidationFailed('Pilihan pemesan kurir tidak valid.', ['booking_responsibility' => 'store atau customer']);
            }
            if ($order->courier_booking_responsibility === $responsibility) {
                return;
            }
            if ($order->courier_status !== 'unassigned' && $order->courier_status !== 'not_needed') {
                throw new InvalidOrderTransition('Kurir sudah dipesan toko. Batalkan pesanan kurir dulu di aplikasinya.');
            }
            $order->courier_booking_responsibility = $responsibility;
            $order->courier_status = $responsibility === 'customer' ? 'not_needed' : 'unassigned';
            $order->courier_provider = null;
            $this->record('courier_responsibility', $responsibility === 'customer' ? 'Customer memesan kurir sendiri' : 'Toko memesan kurir');
        });
    }

    /** @param  array{amount: int, payer: string}|null  $courierCost  ORD-08: what the courier was paid and whose money, from the Website */
    public function requestCourier(OnlineOrder $order, int $revision, OrderActor $actor, string $provider, string $status = 'requested', ?string $reference = null, ?array $courierCost = null): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $provider, $status, $reference, $courierCost): void {
            $this->assertActive($order);
            if ($order->fulfillment !== 'local_delivery' || $order->courier_booking_responsibility !== 'store' || $order->handover_status !== 'pending') {
                throw new InvalidOrderTransition('Kurir lokal hanya dipesan toko untuk kirim dalam kota sebelum diserahkan.');
            }
            $fields = [];
            if (! in_array($provider, self::COURIER_PROVIDERS, true)) {
                $fields['provider'] = 'maxim, gosend, grab, atau other';
            }
            if (! in_array($status, ['requested', 'arrived'], true)) {
                $fields['status'] = 'requested atau arrived';
            }
            if ($reference !== null && mb_strlen($reference) > 80) {
                $fields['reference'] = 'Maksimal 80 karakter';
            }
            if ($fields) {
                throw new OrderValidationFailed('Data kurir tidak valid.', $fields);
            }
            $this->assertPaid($order);
            $this->assertClaim($order, $actor, 'courier_booking');
            // ORD-14: never a second courier next to a Biteship booking in progress or active.
            if ($order->biteshipBusy()) {
                throw new InvalidOrderTransition('Kurir sedang atau sudah dipesan lewat Biteship. Batalkan kurir Biteship dulu bila ingin memesan manual.');
            }
            if ($order->courier_status === 'arrived' && $status === 'requested') {
                throw new InvalidOrderTransition('Kurir sudah tiba.');
            }
            $costNote = $courierCost !== null ? $this->applyCourierCost($order, $actor, $courierCost['amount'], $courierCost['payer']) : null;
            if ($order->courier_status === $status && $order->courier_provider === $provider && ($reference === null || $reference === $order->courier_reference)) {
                if ($costNote !== null) {
                    $this->record('courier_cost', $costNote);
                }

                return;
            }
            $order->courier_provider = $provider;
            $order->courier_reference = $reference ?? $order->courier_reference;
            $order->courier_status = $status;
            $order->courier_requested_at ??= now();
            $this->record($status === 'arrived' ? 'courier_arrived' : 'courier_requested', ucfirst($provider).($reference ? ' · '.$reference : '').($costNote ? ' · '.$costNote : ''));
        });
    }

    /**
     * ORD-14 step 1: reserve the Biteship booking under the order lock, so a double click or a second tab never books
     * two drivers. The call to Biteship happens after this, outside the lock (BiteshipCourier).
     */
    public function startBiteshipBooking(OnlineOrder $order, int $revision, OrderActor $actor, string $courier, bool $checkedDashboard = false): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $courier, $checkedDashboard): void {
            $this->assertActive($order);
            if ($actor->user === null) {
                throw new OrderActionNotAllowed('Kurir Biteship dipesan dari halaman pesanan Website.');
            }
            // Card #209: the last gate before a driver is booked; an older order may still hold a pin on the store.
            if ($order->pinAtStore()) {
                throw new InvalidOrderTransition(DeliveryPin::AT_STORE_STAFF);
            }
            if (! $order->biteshipBookable()) {
                throw new InvalidOrderTransition('Pesan lewat Biteship butuh titik antar di Palu (dari checkout atau link pesanan), sebelum diserahkan.');
            }
            if (! in_array($courier, ['gojek', 'grab'], true)) {
                throw new OrderValidationFailed('Pilih GoSend atau GrabExpress.', ['courier' => 'gojek atau grab']);
            }
            $this->assertPaid($order);
            $this->assertPacked($order);
            $booking = $order->courier_booking ?? [];
            if (($booking['state'] ?? null) === 'booking' && now()->getTimestamp() - (int) ($booking['started_at'] ?? 0) < 120) {
                throw new InvalidOrderTransition('Kurir sedang dipesan. Tunggu sebentar, lalu muat ulang halaman.');
            }
            // Biteship may have created the order although its answer never arrived: book again only after checking.
            if (in_array($booking['state'] ?? null, ['booking', 'unsure'], true) && ! $checkedDashboard) {
                throw new OrderValidationFailed('Cek dulu dashboard Biteship: pastikan belum ada pesanan '.$order->code.', lalu centang konfirmasinya.',
                    ['checked_biteship' => 'Wajib dicentang']);
            }
            if (($booking['state'] ?? null) === 'active' || $order->courier_status !== 'unassigned') {
                throw new InvalidOrderTransition('Kurir sudah dipesan. Batalkan dulu bila perlu memesan ulang.');
            }
            $order->courier_booking = [
                'state' => 'booking', 'attempt' => (int) ($booking['attempt'] ?? 0) + 1, 'courier' => $courier,
                'booked_by' => $actor->user->id, 'started_at' => now()->getTimestamp(),
            ];
            $this->saveQuietly = true;
        });
    }

    /** ORD-14 step 2: what Biteship answered for that reservation; a late answer for an older attempt is ignored. */
    public function finishBiteshipBooking(OnlineOrder $order, OrderActor $actor, int $attempt, ?array $result, ?string $error = null, bool $unsure = false): OnlineOrder
    {
        return $this->run($order, null, $actor, function (OnlineOrder $order) use ($attempt, $result, $error, $unsure): void {
            $booking = $order->courier_booking ?? [];
            if (($booking['state'] ?? null) !== 'booking' || ($booking['attempt'] ?? null) !== $attempt) {
                return;
            }
            $label = self::biteshipLabel($booking['courier'] ?? null);
            if ($result === null) {
                $order->courier_booking = ['state' => $unsure ? 'unsure' : 'failed', 'error' => Str::limit((string) $error, 160), 'ended_at' => now()->getTimestamp()] + $booking;
                $this->record('courier_booking_failed', $label.' · '.($error ?? 'Biteship tidak menjawab'));

                return;
            }
            $order->courier_booking = ['state' => 'active', 'booked_at' => now()->getTimestamp(), 'updated_at' => now()->getTimestamp(), 'error' => null] + $result + $booking;
            $order->courier_provider = ($booking['courier'] ?? null) === 'grab' ? 'grab' : 'gosend';
            $order->courier_reference = $result['id'];
            $order->courier_status = 'requested';
            $order->courier_requested_at ??= now();
            $this->record('courier_requested', $label.' lewat Biteship'.($result['price'] ? ' · ongkir Rp'.number_format($result['price'], 0, ',', '.') : ''));
        });
    }

    /**
     * ORD-14: Biteship's current state of the booked order (always fetched from Biteship, never taken from a webhook
     * body). Driver details are saved quietly; pickup is the handover and records what the store paid (the Owner's
     * Biteship balance, no reimbursement); delivered marks the parcel received; a failed booking frees the courier step.
     */
    public function applyBiteshipStatus(OnlineOrder $order, array $result, ?OrderActor $actor = null): OnlineOrder
    {
        $actor ??= OrderActor::biteship();

        return $this->run($order, null, $actor, function (OnlineOrder $order) use ($result, $actor): void {
            $booking = $order->courier_booking ?? [];
            if (($booking['state'] ?? null) !== 'active' || ($booking['id'] ?? null) !== $result['id']) {
                return;
            }
            $previous = $booking['status'] ?? null;
            $status = $result['status'];
            $order->courier_booking = ['updated_at' => now()->getTimestamp()] + array_filter($result, fn ($value) => $value !== null) + $booking;
            $label = self::biteshipLabel($booking['courier'] ?? null);
            $statusLabel = OnlineOrderLabels::BITESHIP[$status] ?? $status;
            $notes = [];
            $kind = null;

            if (in_array($status, self::BITESHIP_CARRYING, true)) {
                if ($order->handover_status === 'pending') {
                    $this->markHandedOver($order, 'courier', now());
                    $kind = 'handed_over';
                    $notes[] = 'Diambil driver '.$label;
                }
                $price = (int) ($order->courier_booking['price'] ?? 0);
                if ($price > 0 && ! $order->costs()->where('origin', 'website')->lockForUpdate()->exists()) {
                    // The booking admin may have been removed since; the cost then has no recorder rather than failing.
                    $recordedBy = User::query()->whereKey($booking['booked_by'] ?? 0)->value('id');
                    $this->storeCourierCost($order, null, $price, 'owner_fund', null, null, $recordedBy, 'Biteship');
                    $kind ??= 'courier_cost';
                    $notes[] = 'ongkir kurir Rp'.number_format($price, 0, ',', '.').' · saldo Biteship';
                }
                if ($status === 'delivered' && $order->delivery_status !== 'delivered') {
                    $order->delivery_status = 'delivered';
                    $order->delivered_at = now();
                    $order->delivery_confirmed_by = 'website';
                    $kind = 'delivered';
                    $notes[] = 'Diterima customer';
                }
            } elseif (in_array($status, self::BITESHIP_ENDED, true) && $order->handover_status === 'pending') {
                $order->courier_booking = ['state' => 'ended', 'ended_at' => now()->getTimestamp()] + $order->courier_booking;
                $order->courier_status = 'unassigned';
                $order->courier_provider = null;
                $order->courier_reference = null;
                $kind = $actor->isSystem() ? 'courier_failed' : 'courier_cancelled';
                $notes[] = $label.' · '.$statusLabel;
            } elseif ($status !== $previous && $order->handover_status === 'handed_over' && in_array($status, ['on_hold', 'return_in_transit', 'returned', ...self::BITESHIP_ENDED], true)) {
                $kind = 'courier_update';
                $notes[] = $label.' · '.$statusLabel.'. Cek dengan customer; catat kendala bila perlu.';
            }

            if ($kind !== null) {
                $this->record($kind, implode(' · ', $notes).($actor->isSystem() ? ' (otomatis)' : ''));
            } elseif ($order->courier_booking != $booking) {
                $this->saveQuietly = true;
            }
        }, allowSystem: true);
    }

    /**
     * ORD-15: cancel an order that stayed unpaid past its payment deadline. Every condition is checked again under the
     * lock: a payment, a keep or a handover that arrived in the meantime keeps the order.
     */
    public function expireUnpaid(OnlineOrder $order, int $hours): OnlineOrder
    {
        return $this->run($order, null, OrderActor::system(), function (OnlineOrder $order) use ($hours): void {
            $order->loadMissing('items');
            if (! in_array($order->lifecycle, ['draft', 'active'], true) || $order->payment_status !== 'unpaid'
                || $order->payment_due_at === null || $order->payment_due_at->isFuture()
                || ! ExpireUnpaidOrders::expirable($order)) {
                return;
            }
            $order->lifecycle = 'cancelled';
            $order->cancel_reason = 'Belum dibayar dalam '.$hours.' jam';
            $order->closed_at = now();
            $this->record('cancelled', 'Dibatalkan otomatis: belum dibayar dalam '.$hours.' jam');
        }, allowSystem: true);
    }

    /** Owner 2026-12-19: a Website draft left untouched for $days days without money is cancelled by the system. */
    public function cancelAbandonedDraft(OnlineOrder $order, int $days): OnlineOrder
    {
        return $this->run($order, null, OrderActor::system(), function (OnlineOrder $order) use ($days): void {
            $order->loadMissing('items');
            if (ExpireUnpaidOrders::expirable($order) || ! ExpireUnpaidOrders::abandoned($order, $days)) {
                return;
            }
            $order->lifecycle = 'cancelled';
            $order->cancel_reason = 'Tidak ada kelanjutan dalam '.$days.' hari';
            $order->closed_at = now();
            $this->record('cancelled', 'Dibatalkan otomatis: tidak ada kelanjutan dalam '.$days.' hari');
        }, allowSystem: true);
    }

    public static function biteshipLabel(?string $courier): string
    {
        return config('orders.shipping_quotes.instant.couriers')[$courier] ?? 'Kurir instan';
    }

    /**
     * J&T: pickup requested, QR available and picked up are separate steps (contract §8.4). Picked up also
     * records the handover in the same revision and event. A tracking number is optional at any time.
     */
    public function recordJnt(OnlineOrder $order, int $revision, OrderActor $actor, ?string $status, ?string $trackingNumber = null, ?DateTimeInterface $occurredAt = null, ?array $courierCost = null): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $status, $trackingNumber, $occurredAt, $courierCost): void {
            // The resi often arrives after pickup; a paid order is already completed by then (ORD-04 P0).
            $lateTracking = $status === null && $order->lifecycle === 'completed' && $order->handed_to === 'jnt';
            if (! $lateTracking) {
                $this->assertActive($order);
            }
            if ($order->fulfillment !== 'intercity') {
                throw new InvalidOrderTransition('J&T hanya untuk pesanan kirim ke luar kota.');
            }
            if ($order->handover_status !== 'handed_over') {
                $this->assertPaid($order);
            }
            // Picking up is the handover (handover claim); requesting pickup, QR and tracking are courier booking. After the
            // pickup a resi is metadata, not a step: any staff member may add it without a claim (r4.3 draft, App review).
            if (! ($status === null && $order->jnt_status === 'picked_up')) {
                $this->assertClaim($order, $actor, $status === 'picked_up' && $order->jnt_status !== 'picked_up' ? 'handover' : 'courier_booking');
            }
            if ($status === null && $trackingNumber === null) {
                throw new OrderValidationFailed('Isi status J&T atau nomor resi.', ['status' => 'Wajib bila resi kosong']);
            }
            if ($status !== null && (! array_key_exists($status, self::JNT_RANK) || $status === 'not_requested')) {
                throw new OrderValidationFailed('Status J&T tidak valid.', ['status' => 'pickup_requested, qr_available, atau picked_up']);
            }
            if ($trackingNumber !== null && ! preg_match('/^[A-Za-z0-9-]{1,40}$/', $trackingNumber)) {
                throw new OrderValidationFailed('Nomor resi tidak valid.', ['tracking_number' => 'Huruf, angka, dan tanda minus, maksimal 40']);
            }
            $at = $occurredAt ?? now();
            $notes = [];
            $current = $order->jnt_status ?? 'not_requested';
            $costNote = $courierCost !== null ? $this->applyCourierCost($order, $actor, $courierCost['amount'], $courierCost['payer']) : null;
            if ($status !== null && $status !== $current) {
                if (self::JNT_RANK[$status] < self::JNT_RANK[$current]) {
                    throw new InvalidOrderTransition('Status J&T tidak bisa mundur.');
                }
                if ($status === 'picked_up') {
                    $this->assertPacked($order);
                    $order->jnt_picked_up_at = $at;
                    $this->markHandedOver($order, 'jnt', $at);
                }
                $order->jnt_pickup_requested_at ??= $at;
                $order->jnt_status = $status;
                $notes[] = ['pickup_requested' => 'Pickup J&T diminta', 'qr_available' => 'QR J&T tersedia', 'picked_up' => 'Dipickup J&T'][$status];
            }
            if ($trackingNumber !== null && $trackingNumber !== $order->tracking_number) {
                $order->tracking_number = $trackingNumber;
                $notes[] = 'Resi '.$trackingNumber;
            }
            if ($notes) {
                $this->record($status !== null && $status !== $current ? 'jnt_'.$status : 'jnt_tracking', implode(' · ', [...$notes, ...($costNote !== null ? [$costNote] : [])]));
            } elseif ($costNote !== null) {
                $this->record('courier_cost', $costNote);
            }
        });
    }

    public function handover(OnlineOrder $order, int $revision, OrderActor $actor, string $handedTo, ?DateTimeInterface $occurredAt = null): OnlineOrder
    {
        if ($handedTo === 'jnt') {
            // One rule for J&T: picking up is the handover (contract §8.4).
            return $this->recordJnt($order, $revision, $actor, 'picked_up', null, $occurredAt);
        }

        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $handedTo, $occurredAt): void {
            $this->assertActive($order);
            // Card #209: a Biteship driver's pickup is recorded by Biteship's status (applyBiteshipStatus), never by
            // hand. Said before the claim check, so the App learns the real reason instead of "take the claim".
            if ($handedTo === 'courier' && $order->handover_status === 'pending' && $order->biteshipTracksDelivery()) {
                throw new InvalidOrderTransition(self::BITESHIP_AUTOMATIC);
            }
            $this->assertClaim($order, $actor, 'handover');
            $allowed = match ($order->fulfillment) {
                'pickup' => ['customer'],
                'local_delivery' => $order->courier_booking_responsibility === 'customer' ? ['customer_courier'] : ['courier'],
                default => [],
            };
            if ($order->handover_status === 'handed_over') {
                if ($order->handed_to === $handedTo) {
                    return;
                }
                throw new InvalidOrderTransition('Pesanan sudah diserahkan.');
            }
            if (! in_array($handedTo, $allowed, true)) {
                throw new InvalidOrderTransition('Penyerahan ini tidak sesuai cara pengiriman pesanan.');
            }
            $this->assertPaid($order);
            $this->assertPacked($order);
            $this->markHandedOver($order, $handedTo, $occurredAt ?? now());
            $this->record('handed_over', ['customer' => 'Diambil customer', 'courier' => 'Diserahkan ke kurir', 'customer_courier' => 'Diserahkan ke kurir customer'][$handedTo]);
        });
    }

    /** Optional confirmation that the customer received the parcel; separate from handover (D10). */
    public function confirmDelivery(OnlineOrder $order, int $revision, OrderActor $actor, string $confirmedBy = 'website', ?DateTimeInterface $occurredAt = null): OnlineOrder
    {
        $confirmedBy = $actor->isCustomer() ? 'customer' : $confirmedBy;

        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $confirmedBy, $occurredAt): void {
            if ($order->handover_status !== 'handed_over' || $order->fulfillment === 'pickup') {
                throw new InvalidOrderTransition('Konfirmasi diterima hanya untuk paket yang sudah diserahkan ke kurir.');
            }
            if ($order->delivery_status === 'delivered') {
                return;
            }
            // Card #209: with a Biteship driver, staff and the App wait for Biteship's "delivered"; the customer may still
            // confirm on the order link.
            if (! $actor->isCustomer() && $order->biteshipTracksDelivery()) {
                throw new InvalidOrderTransition(self::BITESHIP_AUTOMATIC);
            }
            $order->delivery_status = 'delivered';
            $order->delivered_at = $occurredAt ?? now();
            $order->delivery_confirmed_by = in_array($confirmedBy, ['customer', 'website', 'app'], true) ? $confirmedBy : 'website';
            $this->record('delivered', 'Diterima customer');
        }, allowCustomer: true);
    }

    public function openIssue(OnlineOrder $order, ?int $revision, OrderActor $actor, string $type, string $note, ?string $lineId = null, ?int $reportedQuantity = null): OnlineOrder
    {
        // API v1 (r4.1) requires Issue.opened_by to be an App user, so a Website-opened issue would make the order
        // unreadable for the App. Until r4.2 (nullable opened_by) is approved, issues come from the App while it is on.
        // OWNER-API-01: the Owner's assistant asks through an App that reads r4.2.
        if (! $actor->isApp() && ! OwnerApi::handles(request()) && config('orders_api.enabled') && ! config('orders_api.website_issues')) {
            throw new OrderActionNotAllowed('Selama integrasi Qammaris App aktif, kendala dicatat dari Qammaris App.');
        }

        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $type, $note, $lineId, $reportedQuantity): void {
            if ($order->lifecycle === 'cancelled') {
                throw new InvalidOrderTransition('Pesanan sudah dibatalkan.');
            }
            $fields = [];
            if (! array_key_exists($type, OnlineOrderIssue::TYPES)) {
                $fields['type'] = 'Jenis kendala tidak dikenal';
            }
            $note = trim($note);
            if ($note === '' || mb_strlen($note) > 500) {
                $fields['note'] = 'Wajib diisi, maksimal 500 karakter';
            }
            if ($lineId !== null && ! $order->items()->where('line_id', $lineId)->exists()) {
                $fields['line_id'] = 'Baris tidak ada di pesanan ini';
            }
            if ($reportedQuantity !== null && ($lineId === null || $reportedQuantity < 0 || $reportedQuantity > 99)) {
                $fields['reported_quantity'] = 'Isi 0–99 dan pilih barisnya';
            }
            if ($fields) {
                throw new OrderValidationFailed('Data kendala tidak valid.', $fields);
            }
            $order->issues()->create([
                'type' => $type, 'note' => $note, 'line_id' => $lineId, 'reported_quantity' => $reportedQuantity,
                'opened_by_user_id' => $actor->user?->id, 'opened_by_app_user_id' => $actor->appUserId, 'opened_by_name' => Str::limit($actor->displayName, 57),
            ]);
            $this->record('issue_opened', OnlineOrderIssue::TYPES[$type].': '.$note);
        });
    }

    /** Resolving someone else's issue is owner-level (Super Admin / App owner). */
    public function resolveIssue(OnlineOrder $order, string $issueId, ?int $revision, OrderActor $actor, ?string $note = null): OnlineOrder
    {
        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($issueId, $actor, $note): void {
            $issue = $order->issues()->where('public_id', $issueId)->first();
            if (! $issue) {
                throw new OrderValidationFailed('Kendala tidak ditemukan di pesanan ini.', ['issue_id' => 'Tidak ada']);
            }
            if ($issue->status === 'resolved') {
                return;
            }
            if (! $actor->is($issue->opened_by_user_id, $issue->opened_by_app_user_id) && ! $actor->isOwner()) {
                throw new OrderActionNotAllowed('Kendala yang dibuka orang lain hanya bisa diselesaikan Owner/Super Admin.');
            }
            $issue->update([
                'status' => 'resolved', 'resolved_at' => now(), 'resolution_note' => $note === null ? null : Str::limit(trim($note), 497),
                'resolved_by_user_id' => $actor->user?->id, 'resolved_by_app_user_id' => $actor->appUserId,
            ]);
            $this->record('issue_resolved', OnlineOrderIssue::TYPES[$issue->type].' selesai'.($note ? ': '.$note : ''));
        });
    }

    /**
     * ORD-04: Staff Order confirms a website checkout after the WhatsApp chat (stock, ongkir, payment agreed).
     * Only then does the order become active work for payment, packing and the App queue. A Website admin step:
     * opening WhatsApp, the customer or the App never confirms.
     */
    public function confirmWebsiteOrder(OnlineOrder $order, int $revision, OrderActor $actor): OnlineOrder
    {
        if (! $actor->user) {
            throw new OrderActionNotAllowed('Pesanan website dikonfirmasi oleh admin Website.');
        }

        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor): void {
            if ($order->lifecycle !== 'draft') {
                throw new InvalidOrderTransition('Hanya pesanan website yang menunggu konfirmasi yang bisa dikonfirmasi.');
            }
            $order->lifecycle = 'active';
            // ORD-05: a confirmed website order (not a possible prank draft) becomes a remembered customer.
            app(RememberCustomer::class)->link($order, $actor->user);
            $this->record('website_confirmed', 'Pesanan website dikonfirmasi');
        });
    }

    /**
     * Staff Order cancels orders not handed over (D4, widened by ORD-27). If money was received, whoever cancels
     * states how much is returned in the same step (ADR-051); nothing is assumed.
     */
    public function cancel(OnlineOrder $order, int $revision, OrderActor $actor, string $reason, ?string $refundDue = null): OnlineOrder
    {
        if (! $actor->user) {
            throw new OrderActionNotAllowed('Pembatalan hanya dari admin Website.');
        }

        return $this->run($order, $revision, $actor, function (OnlineOrder $order) use ($actor, $reason, $refundDue): void {
            if ($order->lifecycle === 'cancelled') {
                return;
            }
            if ($order->lifecycle === 'completed') {
                throw new InvalidOrderTransition('Pesanan yang sudah selesai tidak dapat dibatalkan.');
            }
            // ORD-14: a booked Biteship driver would still come (and be paid); cancel the courier first.
            if ($order->handover_status === 'pending' && $order->biteshipBusy()) {
                throw new InvalidOrderTransition('Kurir Biteship masih dipesan. Batalkan kurir dulu di bagian Pengiriman, lalu batalkan pesanan.');
            }
            if (! Gate::forUser($actor->user)->allows('orders.cancel', $order)) {
                throw new OrderActionNotAllowed('Pesanan yang sudah diserahkan hanya dapat dibatalkan Super Admin.');
            }
            $reason = trim($reason);
            if (mb_strlen($reason) < 5) {
                throw new OrderValidationFailed('Tuliskan alasan pembatalan.', ['reason' => 'Minimal 5 karakter']);
            }
            ['received' => $received, 'refunded' => $refunded] = OnlineOrderMoney::totals($order);
            $note = Str::limit($reason, 150);
            if ($received > 0) {
                if ($refundDue === null || ! preg_match('/^\d{1,9}(\.\d{1,2})?$/', $refundDue) || Rupiah::minorUnits($refundDue) > $received) {
                    throw new OrderValidationFailed('Tentukan nominal yang harus dikembalikan (0 sampai '.Rupiah::format(Rupiah::decimal($received)).').', ['refund_due' => 'Wajib']);
                }
                // Same rule as a refund decision: what was already returned (e.g. "Sudah dikembalikan") counts in it.
                if (Rupiah::minorUnits($refundDue) < $refunded) {
                    throw new OrderValidationFailed('Nominal tidak boleh lebih kecil dari yang sudah dikembalikan ('.Rupiah::format(Rupiah::decimal($refunded)).').', ['refund_due' => 'Terlalu kecil']);
                }
                $order->refund_due_amount = Rupiah::decimal(Rupiah::minorUnits($refundDue));
                $order->refund_reason = Str::limit($reason, 297);
                $order->refund_decided_by = $actor->user->id;
                $order->refund_decided_at = now();
                OnlineOrderMoney::apply($order, OnlineOrderMoney::basePaymentFromLedger($order));
                $note .= ' · refund '.Rupiah::format($order->refund_due_amount);
            }
            $order->lifecycle = 'cancelled';
            $order->cancel_reason = Str::limit($reason, 197);
            $order->closed_at = now();
            $this->record('cancelled', $note);
        });
    }

    private function run(OnlineOrder $order, ?int $revision, OrderActor $actor, Closure $change, bool $allowCustomer = false, bool $allowSystem = false): OnlineOrder
    {
        if (! $actor->canManageOrders() && ! ($allowCustomer && $actor->isCustomer()) && ! ($allowSystem && $actor->isSystem())) {
            throw new OrderActionNotAllowed('Akun ini tidak dapat menangani pesanan.');
        }
        $this->lastEvent = null;
        $this->pendingEvent = null;
        $this->saveQuietly = false;

        return DB::transaction(function () use ($order, $revision, $actor, $change): OnlineOrder {
            $locked = OnlineOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->isV2()) {
                throw new InvalidOrderTransition('Pesanan ini memakai alur lama (ORD-01).');
            }
            if ($revision !== null && $locked->revision !== $revision) {
                throw new OrderRevisionConflict($locked->revision);
            }
            $change($locked);
            if ($this->pendingEvent === null) {
                if ($this->saveQuietly) {
                    $locked->save();
                }

                return $locked;
            }
            if ($locked->lifecycle === 'active' && OnlineOrderV2State::settle($locked)) {
                $this->pendingEvent['note'] = Str::limit($this->pendingEvent['note'].' · pesanan selesai', 197);
            }
            $locked->revision++;
            $locked->save();
            $this->lastEvent = $locked->events()->create($this->pendingEvent + ['stage' => $locked->stage] + $actor->eventAttributes());

            return $locked;
        });
    }

    private function record(string $kind, string $note): void
    {
        $this->pendingEvent = ['kind' => $kind, 'note' => Str::limit($note, 197)];
    }

    /** @return list<array{line_id: string, quantity: int}> in order-line order */
    private function validatePackedItems(OnlineOrder $order, array $packedItems): array
    {
        $ordered = $order->items()->pluck('quantity', 'line_id')->all();
        $given = [];
        $fields = [];
        foreach ($packedItems as $index => $item) {
            $lineId = is_array($item) ? ($item['line_id'] ?? null) : null;
            $quantity = is_array($item) ? ($item['quantity'] ?? null) : null;
            if (! is_string($lineId) || ! array_key_exists($lineId, $ordered)) {
                $fields["packed_items.{$index}.line_id"] = 'Baris tidak ada di pesanan ini';
            } elseif (array_key_exists($lineId, $given)) {
                $fields["packed_items.{$index}.line_id"] = 'Baris disebut dua kali';
            } elseif (! is_int($quantity) || $quantity !== $ordered[$lineId]) {
                $fields["packed_items.{$index}.quantity"] = "Harus {$ordered[$lineId]} sesuai pesanan";
            }
            if (is_string($lineId)) {
                $given[$lineId] = $quantity;
            }
        }
        foreach (array_diff_key($ordered, $given) as $lineId => $quantity) {
            $fields["packed_items.{$lineId}"] = "Baris belum dikonfirmasi ({$quantity})";
        }
        if ($fields) {
            throw new OrderValidationFailed('Jumlah packing harus sama persis dengan pesanan untuk setiap barang.', $fields);
        }

        return array_map(fn ($lineId) => ['line_id' => $lineId, 'quantity' => $ordered[$lineId]], array_keys($ordered));
    }

    private function markHandedOver(OnlineOrder $order, string $handedTo, DateTimeInterface $at): void
    {
        $order->handover_status = 'handed_over';
        $order->handed_to = $handedTo;
        $order->handed_over_at = $at;
        // ORD-05: the delivery address has proven correct, so it is kept for the next order.
        app(RememberCustomer::class)->rememberAddress($order);
    }

    private function assertActive(OnlineOrder $order): void
    {
        if ($order->lifecycle !== 'active') {
            throw new InvalidOrderTransition(match ($order->lifecycle) {
                'cancelled' => 'Pesanan sudah dibatalkan.',
                'completed' => 'Pesanan sudah selesai.',
                default => 'Data customer belum lengkap, pesanan belum bisa diproses.',
            });
        }
    }

    /**
     * Contract r4.2 waiver authorization (Owner decision 2026-10-09). The approver is waiver.by; the request actor and
     * the delivery mode are separate identities. An identical resend of the stored decision is accepted from any App
     * actor (backend sync). A new or changed decision needs a decision_id and must come from that same App Owner, whose
     * ID is on the Website's own allowlist: an Owner name or ID inside the payload alone is never enough.
     *
     * @param  array<string, mixed>|null  $stored
     * @param  array<string, mixed>  $incoming
     */
    private function assertWaiverDecision(?array $stored, array $incoming, OrderActor $actor): void
    {
        $decision = fn (?array $waiver) => $waiver === null ? null : [
            'by' => (string) ($waiver['by']['app_user_id'] ?? ''), 'name' => (string) ($waiver['by']['display_name'] ?? ''),
            'reason' => (string) ($waiver['reason'] ?? ''), 'at' => Carbon::parse((string) ($waiver['at'] ?? 'now'))->utc()->format('Y-m-d\TH:i:s\Z'),
            'decision_id' => $waiver['decision_id'] ?? null,
        ];
        if ($stored !== null && $decision($stored) === $decision($incoming)) {
            return;
        }
        if (($incoming['decision_id'] ?? null) === null) {
            throw new OrderValidationFailed('Keputusan pengecualian bukti yang baru wajib membawa decision_id.', ['reimbursement.waiver.decision_id' => 'Wajib']);
        }
        $approver = (string) ($incoming['by']['app_user_id'] ?? '');
        $authorized = $actor->isApp() && $actor->appRole === 'owner' && $actor->appUserId === $approver
            && in_array($approver, (array) config('orders_api.app_owner_ids'), true);
        if (! $authorized) {
            throw new OrderActionNotAllowed('Pengecualian bukti baru hanya dari Owner App yang terdaftar dan memutuskannya sendiri.',
                ['decision_id' => $incoming['decision_id']]);
        }
    }

    /** App actors must hold the task's claim (contract §7); Website admins are the backup path and are not blocked. */
    private function assertClaim(OnlineOrder $order, OrderActor $actor, string $task): void
    {
        if (! $actor->isApp()) {
            return;
        }
        $claim = $order->claims()->where('task', $task)->lockForUpdate()->first();
        if (! $claim || $claim->holder_app_user_id !== $actor->appUserId) {
            // Details agreed with the App (r4.1 clarification): the task needed and, if someone else holds it, who.
            throw new OrderActionNotAllowed(
                $claim ? "Tugas {$task} sedang dipegang {$claim->holder_display_name}." : "Klaim tugas {$task} dulu sebelum aksi ini.",
                ['task' => $task] + ($claim ? ['holder' => ['app_user_id' => $claim->holder_app_user_id, 'display_name' => $claim->holder_display_name]] : []),
            );
        }
    }

    private function assertKeepActive(OnlineOrder $order): void
    {
        if ($order->keep_status !== 'active') {
            throw new InvalidOrderTransition('Pesanan ini tidak sedang di-keep.');
        }
    }

    private function assertKeepHours(int $hours): void
    {
        if ($hours < 1 || $hours > 168) {
            throw new OrderValidationFailed('Lama keep 1 sampai 168 jam.', ['hours' => '1–168']);
        }
    }

    /**
     * ORD-04 P0 (Owner 2026-10-10): fulfillment needs `payment_status=paid`, with no exception. Keep may hold stock
     * unpaid but never packs or ships; a reversal or a price increase makes the next step wait for payment again.
     */
    private function assertPaid(OnlineOrder $order): void
    {
        if ($order->payment_status !== 'paid') {
            throw new PaymentRequired;
        }
    }

    private function assertPacked(OnlineOrder $order): void
    {
        if ($order->preparation_status !== 'packed') {
            throw new InvalidOrderTransition('Konfirmasi packing dulu sebelum menyerahkan pesanan.');
        }
    }
}
