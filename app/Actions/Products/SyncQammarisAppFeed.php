<?php

namespace App\Actions\Products;

use App\Models\ProductExternalIdentity;
use App\Services\QammarisAppClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
     * W2: skipped products stay listed for staff (Data Qammaris App) until the App sends them again in a valid shape;
     * the newest 50 are kept.
     */
    private static function skippedAfter(?string $stored, array $feed): ?string
    {
        $list = json_decode((string) $stored, true);
        $list = is_array($list) ? $list : [];
        $valid = array_column($feed['data'], 'id');
        $list = array_values(array_filter($list, fn ($entry) => is_array($entry) && ! in_array($entry['id'] ?? null, $valid, true)));
        foreach ($feed['skipped'] ?? [] as $skipped) {
            $list = array_values(array_filter($list, fn ($entry) => $skipped['id'] === null || ($entry['id'] ?? null) !== $skipped['id']));
            $list[] = ['id' => $skipped['id'], 'fields' => $skipped['fields'], 'change_seq' => $skipped['change_seq'], 'at' => now()->toIso8601String()];
        }
        $list = array_slice($list, -50);

        return $list === [] ? null : json_encode($list, JSON_THROW_ON_ERROR);
    }
}
