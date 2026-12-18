<?php

namespace App\Console\Commands;

use App\Services\GoogleMerchantClient;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * CAT-GOOGLE-02 step 2: sends in-store availability changes to Google within minutes instead of waiting for the daily
 * fetch of `/feeds/google-local-inventory.txt`. Runs every minute; reads that file (rewritten every 10 minutes from
 * Qammaris App stock), compares it with what was last sent, and sends only the lines that changed, a capped number per
 * run, in the background. Makes the server's own key on the first run (only its public certificate is uploaded to
 * Google), registers the Cloud project once, and sends nothing until Google accepts the key. The daily file fetch stays as the
 * baseline, so a missed push is corrected by the next day at the latest.
 */
class PushGoogleLocalInventory extends Command
{
    public const STATE_PATH = 'feeds/google-local-inventory.sent.json';

    private const PER_RUN = 100;

    /** Seconds of sending per run, well inside the one-minute schedule and the overlap lock. */
    private const TIME_BUDGET = 40;

    private const MISSING_RETRY = 86400;

    private const SERVER_ERROR_RETRY = 900;

    private const GONE = 'gone';

    private const GONE_AFTER = 1800;

    private const UNREADABLE = 'unreadable';

    private const REGISTER_WAIT = 'google-merchant:register-wait';

    private const REGISTER_RETRY = 600;

    protected $signature = 'qammaris:google-local-push';

    protected $description = 'Send changed in-store availability to Google Merchant Center';

    public function handle(GoogleMerchantClient $google): int
    {
        try {
            if ($google->ensureKey()) {
                $this->info('Google Merchant key created; upload '.GoogleMerchantClient::certificatePath().' to the service account.');
            }
        } catch (Throwable $error) {
            $this->reportHourly($error, 'key');
            $this->error('Google Merchant key could not be created.');

            return self::FAILURE;
        }
        if ($google->keyFileUnusable()) {
            $this->reportHourly(new RuntimeException('Google Merchant key file exists but cannot be read or used.'), 'key-file');
            $this->error('Google Merchant key file cannot be read or used.');

            return self::FAILURE;
        }
        if (! $google->configured()) {
            return self::SUCCESS;
        }
        $disk = Storage::disk(GenerateMetaCatalogFeed::DISK);
        ['sent' => $sent, 'missing' => $missing, 'registered' => $registered, 'absent' => $absent] = $this->state($disk);
        // No file (store code cleared, or before the first build): whatever was sent is withdrawn below.
        $lines = $this->lines($disk) ?? [];
        if ($lines === [] && $sent === []) {
            return self::SUCCESS;
        }
        $now = now()->getTimestamp();
        $pending = array_filter($lines, fn (string $availability, string $key) => $availability !== self::UNREADABLE
            && ($sent[$key] ?? null) !== $availability
            && ($missing[$key] ?? 0) <= $now, ARRAY_FILTER_USE_BOTH);
        // A product that left the file (unpublished, archived, no longer App-linked) is told "out of stock" once, so an
        // "in stock" sent earlier does not stay on Maps until the next daily fetch. Only after it stayed out for half an
        // hour (three builds): a row can drop out for a moment, say while a new photo's catalog copy is made.
        $absent = array_intersect_key($absent, $sent);
        foreach (array_diff_key($sent, $lines) as $key => $availability) {
            $absent[$key] ??= $now;
            if ($now - $absent[$key] >= self::GONE_AFTER && ($missing[$key] ?? 0) <= $now) {
                $pending[$key] = self::GONE;
            }
        }
        $absent = array_diff_key($absent, $lines);
        if (! $registered) {
            if (Cache::has(self::REGISTER_WAIT)) {
                return self::SUCCESS;
            }
            try {
                // Google needs the key's Cloud project linked to the account once before any other call.
                $response = $google->registerProject(null);
                if (! $response->successful() && $response->status() !== 409) {
                    throw new RuntimeException('Merchant API registration answered HTTP '.$response->status().'.');
                }
            } catch (Throwable $error) {
                // Usually the certificate is not uploaded to the service account yet: try again in ten minutes and
                // report at most once a day, so the setup wait does not fail the schedule every minute.
                Cache::put(self::REGISTER_WAIT, true, self::REGISTER_RETRY);
                if (Cache::add('google-merchant:register-error-reported', true, 86400)) {
                    report($error);
                }
                $this->warn('Google Merchant registration not accepted yet: '.$error->getMessage());

                return self::SUCCESS;
            }
            $registered = true;
            $this->saveState($disk, $sent, $missing, true, $absent);
        }
        $started = microtime(true);
        $done = 0;
        $notFound = 0;
        $current = null;
        try {
            foreach (array_slice($pending, 0, self::PER_RUN, true) as $key => $availability) {
                if (microtime(true) - $started > self::TIME_BUDGET) {
                    break;
                }
                $current = $key;
                $status = null;
                [$storeCode, $id] = explode("\t", $key, 2);
                $response = $google->putLocalInventory($id, $storeCode, $availability === 'in_stock');
                $done++;
                $status = $response->status();
                if ($status === 404 && $availability === self::GONE) {
                    // Withdrawing a product Google no longer has: nothing is left to show, so it is done.
                    unset($sent[$key], $absent[$key], $missing[$key]);

                    continue;
                }
                if ($status >= 400 && $status < 500 && ! in_array($status, [401, 403, 429], true)) {
                    // This line only: not in Merchant Center yet (404, a new product before the next daily product
                    // fetch) or refused for this product. Retried in a day, and it does not hold up the other lines.
                    $notFound += $status === 404 ? 1 : 0;
                    if ($status !== 404) {
                        $this->reportHourly(new RuntimeException('Merchant API refused a local inventory update with HTTP '.$status.'.'), 'refused');
                    }
                    // $sent keeps what Google last accepted, so a refused change or withdrawal is tried again.
                    $missing[$key] = $now + self::MISSING_RETRY;

                    continue;
                }
                if (! $response->successful()) {
                    throw new RuntimeException('Merchant API answered HTTP '.$response->status().' for a local inventory update.');
                }
                unset($missing[$key]);
                if ($availability === self::GONE) {
                    unset($sent[$key], $absent[$key]);
                } else {
                    $sent[$key] = $availability;
                }
                $current = null;
            }
        } catch (Throwable $error) {
            if ($current !== null && ($error instanceof ConnectionException || ($status ?? 0) >= 500)) {
                // The run stops (Google may be down), but this line goes to the back for a while in case only this
                // product fails, so it cannot hold up every other line each minute.
                $missing[$current] = $now + self::SERVER_ERROR_RETRY;
            }
            $this->reportHourly($error, 'push');
            $this->error('Google local inventory push stopped: '.$error->getMessage());
            $this->saveState($disk, $sent, $missing, $registered, $absent);

            return self::FAILURE;
        }
        if (! $this->saveState($disk, $sent, $missing, $registered, $absent)) {
            return self::FAILURE;
        }
        if ($notFound >= 5 && $notFound === $done) {
            // Every line unknown to Google points at a setup problem (product name, data source), not new products.
            $this->reportHourly(new RuntimeException(sprintf('Merchant API: all %d local inventory updates answered 404.', $done)), 'all-404');
        }
        if ($done > 0) {
            $this->info(sprintf('Google local inventory: %d sent (%d not in Merchant Center yet), %d left.', $done, $notFound, count($pending) - $done));
        }

        return self::SUCCESS;
    }

    /** At most one report an hour: the next minute retries, and Google still fetches the file daily. */
    private function reportHourly(Throwable $error, string $kind): void
    {
        if (Cache::add('google-merchant:push-error-reported:'.$kind, true, 3600)) {
            report($error);
        }
    }

    /** @return array<string, string>|null "store\tid" => availability; null when there is no file yet */
    private function lines(Filesystem $disk): ?array
    {
        if (! $disk->exists(GenerateMetaCatalogFeed::GOOGLE_LOCAL_PATH)) {
            return null;
        }
        $lines = [];
        $unreadable = 0;
        foreach (array_slice(explode("\n", trim((string) $disk->get(GenerateMetaCatalogFeed::GOOGLE_LOCAL_PATH))), 1) as $line) {
            $cells = explode("\t", rtrim($line, "\r"));
            if (count($cells) < 2 || $cells[0] === '' || $cells[1] === '') {
                continue;
            }
            $availability = $cells[2] ?? '';
            if (count($cells) !== 3 || ! in_array($availability, ['in_stock', 'out_of_stock'], true)) {
                // Still in the file, so not withdrawn; just not sent until it reads right again.
                $availability = self::UNREADABLE;
                $unreadable++;
            }
            $lines[$cells[0]."\t".$cells[1]] = $availability;
        }
        if ($unreadable > 0) {
            $this->reportHourly(new RuntimeException(sprintf('Google local inventory file has %d unreadable lines.', $unreadable)), 'file');
        }

        return $lines;
    }

    /** @return array{sent: array<string, string>, missing: array<string, int>, registered: bool, absent: array<string, int>} */
    private function state(Filesystem $disk): array
    {
        try {
            $state = $disk->exists(self::STATE_PATH) ? json_decode((string) $disk->get(self::STATE_PATH), true) : [];
        } catch (Throwable) {
            $state = [];
        }
        $state = is_array($state) ? $state : [];

        return [
            'sent' => array_filter(is_array($state['sent'] ?? null) ? $state['sent'] : [], 'is_string'),
            'missing' => array_filter(is_array($state['missing'] ?? null) ? $state['missing'] : [], 'is_int'),
            'registered' => ($state['registered'] ?? false) === true,
            'absent' => array_filter(is_array($state['absent'] ?? null) ? $state['absent'] : [], 'is_int'),
        ];
    }

    /**
     * @param  array<string, string>  $sent
     * @param  array<string, int>  $missing  retry times; past ones are dropped
     * @param  array<string, int>  $absent  when a sent line was first missing from the file
     * @return bool false (reported) when the file could not be written
     */
    private function saveState(Filesystem $disk, array $sent, array $missing, bool $registered, array $absent): bool
    {
        $missing = array_filter($missing, fn (int $until) => $until > now()->getTimestamp());
        try {
            $saved = $disk->put(self::STATE_PATH, json_encode(['sent' => $sent, 'missing' => $missing, 'registered' => $registered, 'absent' => $absent], JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            $saved = false;
        }
        if (! $saved) {
            // Without the state every run would send the same lines again.
            $this->reportHourly(new RuntimeException('Google local inventory: what was sent could not be saved.'), 'state');
            $this->error('Google local inventory: the sent state could not be saved.');
        }

        return $saved;
    }
}
