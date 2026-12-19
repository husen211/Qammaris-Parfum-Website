<?php

namespace App\Actions\Products;

use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Services\QammarisAppClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SyncQammarisAppFeed
{
    public function __construct(
        private QammarisAppClient $client,
        private ApplyQammarisAppAvailability $apply,
        private PrepareQammarisAppDrafts $drafts,
    ) {}

    public function handle(): bool
    {
        for ($page = 0; $page < 5; $page++) {
            $checkpoint = (int) DB::table('qammaris_app_sync_states')->where('id', 'products')->value('checkpoint');
            $feed = $this->client->changes($checkpoint);
            foreach ($feed['skipped'] ?? [] as $skipped) {
                // W2: the product stays as it was until the App changes it again; staff find it by ID in the log.
                Log::warning('qammaris_app_product_skipped', $skipped + ['checkpoint' => $checkpoint]);
            }
            $committed = DB::transaction(function () use ($checkpoint, $feed): bool {
                $state = DB::table('qammaris_app_sync_states')->where('id', 'products')->lockForUpdate()->first();
                if ((int) $state->checkpoint !== $checkpoint) {
                    return false;
                }
                foreach ($feed['data'] as $snapshot) {
                    $current = DB::table('qammaris_app_products')->where('id', $snapshot['id'])->lockForUpdate()->first();
                    if ($current && (int) $current->revision >= $snapshot['revision']) {
                        continue;
                    }
                    DB::table('qammaris_app_products')->updateOrInsert(['id' => $snapshot['id']], [
                        'revision' => $snapshot['revision'],
                        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                        'created_at' => $current?->created_at ?? now(), 'updated_at' => now(),
                    ]);
                    $identity = ProductExternalIdentity::query()
                        ->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)
                        ->where('external_product_id', $snapshot['id'])->first();
                    if ($identity) {
                        $this->apply->handle($identity->product, $snapshot);
                    } else {
                        $this->drafts->createFromSnapshot($snapshot);
                    }
                }
                foreach ($feed['skipped'] ?? [] as $skipped) {
                    $later = array_filter($feed['data'], fn ($row) => Str::lower($row['id']) === $skipped['id'] && $row['change_seq'] > $skipped['change_seq']);
                    if ($later === []) {
                        $this->markUnknown($skipped);
                    }
                }
                DB::table('qammaris_app_sync_states')->where('id', 'products')->update([
                    'checkpoint' => $feed['next_seq'], 'last_synced_at' => now(), 'last_error' => null,
                    'skipped_products' => self::skippedAfter($state->skipped_products ?? null, $feed),
                ]);

                return true;
            }, 3);
            if ($committed && ! $feed['has_more']) {
                return false;
            }
        }

        return true;
    }

    /**
     * W2: a linked product whose newest App row could not be read no longer claims its last known availability; it
     * shows "unknown" until the App sends a valid row (that row's higher revision then applies as usual).
     */
    private function markUnknown(array $skipped): void
    {
        if ($skipped['id'] === null) {
            return;
        }
        $identity = ProductExternalIdentity::query()->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)
            ->whereRaw('LOWER(external_product_id) = ?', [$skipped['id']])->first();
        $product = $identity ? Product::query()->lockForUpdate()->find($identity->product_id) : null;
        if (! $product || $product->availability_source !== 'qammaris_app' || $product->availability_status === 'unknown') {
            return;
        }
        $before = $product->availability_status;
        $product->forceFill(['availability_status' => 'unknown', 'availability_checked_at' => now()])->save();
        // Not in qammaris_app_changes: that history is one row per applied App revision, and none was applied here.
        Log::warning('qammaris_app_product_marked_unknown', ['id' => $skipped['id'], 'product_id' => $product->id,
            'before' => $before, 'fields' => $skipped['fields']]);
    }

    /**
     * W2: skipped products stay listed for staff (Data Qammaris App) until the App sends them again in a valid shape;
     * the newest 50 are kept. Rows are replayed in feed order, so a valid row after a skipped one clears it.
     */
    private static function skippedAfter(?string $stored, array $feed): ?string
    {
        $list = json_decode((string) $stored, true);
        $list = is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
        $events = [];
        foreach ($feed['data'] as $row) {
            $events[] = ['seq' => $row['change_seq'], 'id' => Str::lower($row['id']), 'skipped' => null];
        }
        foreach ($feed['skipped'] ?? [] as $skipped) {
            $events[] = ['seq' => $skipped['change_seq'], 'id' => $skipped['id'], 'skipped' => $skipped];
        }
        usort($events, fn ($a, $b) => $a['seq'] <=> $b['seq']);
        foreach ($events as $event) {
            if ($event['id'] !== null) {
                $list = array_values(array_filter($list, fn ($entry) => Str::lower((string) ($entry['id'] ?? '')) !== $event['id']));
            }
            if ($event['skipped'] !== null) {
                $list[] = ['id' => $event['id'], 'fields' => $event['skipped']['fields'], 'change_seq' => $event['seq'], 'at' => now()->toIso8601String()];
            }
        }
        $list = array_slice($list, -50);

        return $list === [] ? null : json_encode($list, JSON_THROW_ON_ERROR);
    }
}
