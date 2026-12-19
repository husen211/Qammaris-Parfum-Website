<?php

namespace App\Actions\Products;

use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Services\QammarisAppClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class SyncQammarisAppFeed
{
    /** W2: more products than this waiting on the skipped list stops the sync (shown as needing review). */
    private const MAX_SKIPPED_PRODUCTS = 20;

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
                foreach (self::snapshotsInOrder($feed) as $snapshot) {
                    if (array_key_exists('hidden_only', $snapshot)) {
                        $this->applyHidden($snapshot);

                        continue;
                    }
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
                $skippedList = self::skippedAfter($state->skipped_products ?? null, $feed);
                if (($feed['skipped'] ?? []) !== [] && count(json_decode((string) $skippedList, true) ?: []) > self::MAX_SKIPPED_PRODUCTS) {
                    // Small pages (webhook wakes) never reach the per-page limit; this catches a feed shape change
                    // across pages before more changes are passed by. Rolled back: the checkpoint stays.
                    throw new RuntimeException('qammaris_app_too_many_skipped');
                }
                DB::table('qammaris_app_sync_states')->where('id', 'products')->update([
                    'checkpoint' => $feed['next_seq'], 'last_synced_at' => now(), 'last_error' => null,
                    'skipped_products' => $skippedList,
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
     * W2: a skipped row of a linked product still hides or shows it, and nothing else (no price, status, merge or
     * draft work); recorded in qammaris_app_changes under the row's revision like any applied App change.
     */
    private function applyHidden(array $entry): void
    {
        $identity = ProductExternalIdentity::query()->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)
            ->where('external_product_id', $entry['id'])->first();
        $product = $identity ? Product::query()->lockForUpdate()->find($identity->product_id) : null;
        if (! $product || $product->qammaris_app_hidden === $entry['hidden_only']
            || DB::table('qammaris_app_changes')->where('external_id', $identity->external_product_id)
                ->where('product_id', $product->id)->where('revision', '>=', $entry['revision'])->exists()) {
            return;
        }
        $before = ['qammaris_app_hidden' => $product->qammaris_app_hidden];
        $product->forceFill(['qammaris_app_hidden' => $entry['hidden_only']])->save();
        // Admin tabs and the price rule read the cached snapshot's hidden flag; its revision stays, so the next valid
        // row still applies in full.
        $cached = DB::table('qammaris_app_products')->where('id', $identity->external_product_id)->lockForUpdate()->value('snapshot');
        if ($cached !== null) {
            DB::table('qammaris_app_products')->where('id', $identity->external_product_id)->update([
                'snapshot' => json_encode(['hidden' => $entry['hidden_only']] + json_decode($cached, true, flags: JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        }
        DB::table('qammaris_app_changes')->insert([
            'external_id' => $identity->external_product_id, 'revision' => $entry['revision'],
            'product_id' => $product->id, 'actor' => 'qammaris_app',
            'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode(['qammaris_app_hidden' => $entry['hidden_only'], 'from_skipped_row' => true], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    /**
     * Valid rows, plus a hide/show-only entry for each skipped row whose hidden state could be read, in feed order.
     *
     * @return list<array<string, mixed>>
     */
    private static function snapshotsInOrder(array $feed): array
    {
        $rows = $feed['data'];
        foreach ($feed['skipped'] ?? [] as $skipped) {
            if (($skipped['hidden'] ?? null) !== null) {
                $rows[] = ['id' => $skipped['id'], 'revision' => $skipped['change_seq'], 'change_seq' => $skipped['change_seq'],
                    'hidden_only' => $skipped['hidden']];
            }
        }
        usort($rows, fn ($a, $b) => $a['change_seq'] <=> $b['change_seq']);

        return $rows;
    }

    /**
     * W2: skipped products stay listed for staff (Data Qammaris App) until the App sends them again in a valid shape;
     * rows without a readable ID are only logged. Rows are replayed in feed order, so a valid row after a skipped one
     * clears it. The list is bounded by the number of App products.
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
            if ($event['skipped'] !== null && $event['id'] !== null) {
                $list[] = ['id' => $event['id'], 'fields' => $event['skipped']['fields'], 'change_seq' => $event['seq'], 'at' => now()->toIso8601String()];
            }
        }

        return $list === [] ? null : json_encode($list, JSON_THROW_ON_ERROR);
    }
}
