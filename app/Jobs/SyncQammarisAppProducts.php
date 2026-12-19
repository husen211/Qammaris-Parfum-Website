<?php

namespace App\Jobs;

use App\Actions\Products\SyncQammarisAppFeed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SyncQammarisAppProducts implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct()
    {
        $this->onConnection('database');
        $this->onQueue(config('qammaris_app.queue'));
    }

    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('qammaris-app-feed'))->shared()->releaseAfter(10)->expireAfter(80)];
    }

    public function handle(SyncQammarisAppFeed $sync): void
    {
        try {
            if ($sync->handle()) {
                self::dispatch();
            }
        } catch (Throwable $failure) {
            // W2: keep the reason. Client failures are fixed codes (qammaris_app_*); anything else is named by class only,
            // because its message can carry data from the feed.
            $reason = $failure instanceof RuntimeException && preg_match('/^qammaris_app_[a-z_]+$/', $failure->getMessage())
                ? $failure->getMessage() : 'feed_sync_failed';
            Log::warning('qammaris_app_sync_failed', ['reason' => $reason, 'exception' => $failure::class,
                'attempt' => $this->attempts(), 'detail' => $reason === 'feed_sync_failed' ? Str::limit($failure->getMessage(), 300) : null]);
            DB::table('qammaris_app_sync_states')->where('id', 'products')->update([
                'last_error' => Str::limit($reason, 60, ''),
            ]);
            throw new RuntimeException('Qammaris app synchronization failed; checkpoint retained.');
        }
    }
}
