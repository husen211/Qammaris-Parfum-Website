<?php

namespace Tests\Feature;

use App\Console\Commands\GenerateMetaCatalogFeed;
use App\Console\Commands\PushGoogleLocalInventory;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** CAT-GOOGLE-02 step 2: in-store availability changes reach Google through the Merchant API within minutes. */
class GoogleLocalInventoryPushTest extends TestCase
{
    private const INSERT = 'merchantapi.googleapis.com/inventories/v1/accounts/5937255460/products/*';

    private const REGISTER = 'merchantapi.googleapis.com/accounts/v1/accounts/5937255460/developerRegistration:registerGcp';

    private string $keyPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(GenerateMetaCatalogFeed::DISK);
        Cache::flush();
        $this->keyPath = tempnam(sys_get_temp_dir(), 'gmc');
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($private, $pem);
        file_put_contents($this->keyPath, json_encode(['client_email' => 'robot@example.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['services.google_merchant.account_id' => '5937255460', 'services.google_merchant.credentials' => $this->keyPath]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        @unlink($this->keyPath);
        parent::tearDown();
    }

    public function test_nothing_is_sent_without_a_key(): void
    {
        config(['services.google_merchant.credentials' => '/nonexistent/key.json']);
        $this->file(['S1' => ['1' => 'in_stock']]);

        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_sends_each_line_once_then_only_changes(): void
    {
        $this->fakeGoogle();
        $this->file(['S1' => ['1' => 'in_stock', '2' => 'out_of_stock']]);

        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $inserts = $this->inserts();
        $this->assertCount(2, $inserts);
        $this->assertStringEndsWith('/products/id~ID~1/localInventories:insert', urldecode($inserts[0]->url()));
        $this->assertSame(['storeCode' => 'S1', 'localInventoryAttributes' => ['availability' => 'IN_STOCK']], $inserts[0]->data());
        $this->assertSame('OUT_OF_STOCK', $inserts[1]->data()['localInventoryAttributes']['availability']);
        $this->assertTrue($inserts[0]->hasHeader('Authorization', 'Bearer test-token'));

        // Nothing changed: nothing sent. Product 2 sells again: only that line, with the cached token.
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->file(['S1' => ['1' => 'in_stock', '2' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $inserts = $this->inserts();
        $this->assertCount(3, $inserts);
        $this->assertSame('IN_STOCK', $inserts[2]->data()['localInventoryAttributes']['availability']);
        Http::assertSentCount(5);
        $this->assertCount(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'registerGcp')), 'registered once');

        // The token request is a signed service account assertion.
        $token = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn (Request $request) => str_contains($request->url(), 'oauth2'));
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $token['grant_type']);
        $this->assertCount(3, explode('.', $token['assertion']));
    }

    public function test_a_google_error_stops_the_run_and_retries_the_rest_later(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token', 'expires_in' => 3600]),
            self::REGISTER => Http::response([]),
            self::INSERT => Http::sequence()->push([], 200)->push(['error' => 'x'], 503)->push([], 200)->push([], 200),
        ]);
        $this->file(['S1' => ['1' => 'in_stock', '2' => 'in_stock', '3' => 'in_stock']]);

        $this->artisan('qammaris:google-local-push')->assertFailed();
        $this->assertCount(2, $this->inserts());
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $inserts = $this->inserts();
        $this->assertCount(3, $inserts, 'the rest goes next run');
        $this->assertStringContainsString('id~ID~3', urldecode($inserts[2]->url()));

        $this->travel(16)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $inserts = $this->inserts();
        $this->assertCount(4, $inserts, 'the failed line is tried again a little later');
        $this->assertStringContainsString('id~ID~2', urldecode($inserts[3]->url()));
    }

    public function test_a_line_that_times_out_goes_to_the_back(): void
    {
        $calls = 0;
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            self::REGISTER => Http::response([]),
            self::INSERT => function () use (&$calls) {
                if (++$calls === 1) {
                    throw new ConnectionException('timed out');
                }

                return Http::response([]);
            },
        ]);
        $this->file(['S1' => ['1' => 'in_stock', '2' => 'in_stock']]);

        $this->artisan('qammaris:google-local-push')->assertFailed();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertSame(2, $calls, 'line 2 went next run, line 1 waits');
        $this->travel(16)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertSame(3, $calls);
    }

    public function test_an_unreadable_line_is_neither_sent_nor_withdrawn(): void
    {
        $this->fakeGoogle();
        $this->file(['S1' => ['1' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();

        $this->file(['S1' => ['1' => 'preorder']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->travel(31)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(1, $this->inserts());

        // Windows line endings still read right.
        Storage::disk(GenerateMetaCatalogFeed::DISK)->put(GenerateMetaCatalogFeed::GOOGLE_LOCAL_PATH, "store_code\tid\tavailability\r\nS1\t1\tout_of_stock\r\n");
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(2, $this->inserts());
    }

    public function test_withdrawing_a_product_google_no_longer_has_is_done(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            self::REGISTER => Http::response([]),
            self::INSERT => Http::sequence()->push([], 200)->push(['error' => 'gone'], 404),
        ]);
        $this->file(['S1' => ['1' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();

        Storage::disk(GenerateMetaCatalogFeed::DISK)->delete(GenerateMetaCatalogFeed::GOOGLE_LOCAL_PATH);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->travel(31)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->travel(25)->hours();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();

        $this->assertCount(2, $this->inserts(), 'not retried');
        $this->assertSame([], json_decode((string) Storage::disk(GenerateMetaCatalogFeed::DISK)->get(PushGoogleLocalInventory::STATE_PATH), true)['sent'] ?? null);
    }

    public function test_a_product_google_does_not_know_yet_is_retried_a_day_later(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            self::REGISTER => Http::response([]),
            self::INSERT => Http::sequence()->push(['error' => 'not found'], 404)->push([], 200),
        ]);
        $this->file(['S1' => ['9' => 'in_stock']]);

        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(1, $this->inserts());
        $this->travel(25)->hours();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(2, $this->inserts());
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(2, $this->inserts(), 'sent once it is known');
    }

    public function test_a_product_that_leaves_the_file_is_sent_out_of_stock_once(): void
    {
        $this->fakeGoogle();
        $this->file(['S1' => ['1' => 'in_stock', '2' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();

        $this->file(['S1' => ['1' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(2, $this->inserts(), 'a short drop is not withdrawn');

        $this->travel(31)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $inserts = $this->inserts();
        $this->assertCount(3, $inserts);
        $this->assertStringContainsString('id~ID~2', urldecode($inserts[2]->url()));
        $this->assertSame('OUT_OF_STOCK', $inserts[2]->data()['localInventoryAttributes']['availability']);
    }

    public function test_a_line_that_comes_back_within_half_an_hour_is_not_withdrawn(): void
    {
        $this->fakeGoogle();
        $this->file(['S1' => ['1' => 'in_stock', '2' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();

        $this->file(['S1' => ['1' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->travel(20)->minutes();
        $this->file(['S1' => ['1' => 'in_stock', '2' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->file(['S1' => ['1' => 'in_stock']]);
        $this->travel(20)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();

        $this->assertCount(2, $this->inserts(), 'the half hour starts again after it came back');
    }

    public function test_a_line_google_refuses_does_not_hold_up_the_others(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            self::REGISTER => Http::response([]),
            self::INSERT => Http::sequence()->push(['error' => 'bad'], 400)->push([], 200),
        ]);
        $this->file(['S1' => ['1' => 'in_stock', '2' => 'in_stock']]);

        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(2, $this->inserts(), 'line 2 went through, line 1 waits a day');
    }

    public function test_a_refused_change_still_withdraws_what_google_last_accepted(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            self::REGISTER => Http::response([]),
            self::INSERT => Http::sequence()->push([], 200)->push(['error' => 'bad'], 400)->push([], 200),
        ]);
        $this->file(['S1' => ['1' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->file(['S1' => ['1' => 'out_of_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();

        $this->file(['S1' => []]);
        $this->travel(31)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(2, $this->inserts(), 'the refused line waits its day');

        $this->travel(25)->hours();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $inserts = $this->inserts();
        $this->assertCount(3, $inserts, 'withdrawn once, then forgotten');
        $this->assertSame('OUT_OF_STOCK', $inserts[2]->data()['localInventoryAttributes']['availability']);
    }

    public function test_an_expired_token_is_renewed_once(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::sequence()->push(['access_token' => 'old'])->push(['access_token' => 'new']),
            self::REGISTER => Http::response([]),
            self::INSERT => Http::sequence()->push(['error' => 'unauthenticated'], 401)->push([], 200),
        ]);
        $this->file(['S1' => ['1' => 'in_stock']]);

        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $inserts = $this->inserts();
        $this->assertCount(2, $inserts);
        $this->assertTrue($inserts[1]->hasHeader('Authorization', 'Bearer new'));
    }

    public function test_a_removed_file_withdraws_what_was_sent(): void
    {
        $this->fakeGoogle();
        $this->file(['S1' => ['1' => 'in_stock']]);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();

        Storage::disk(GenerateMetaCatalogFeed::DISK)->delete(GenerateMetaCatalogFeed::GOOGLE_LOCAL_PATH);
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->travel(31)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $inserts = $this->inserts();
        $this->assertCount(2, $inserts);
        $this->assertSame('OUT_OF_STOCK', $inserts[1]->data()['localInventoryAttributes']['availability']);
    }

    public function test_a_broken_key_file_sends_nothing_and_is_reported(): void
    {
        file_put_contents($this->keyPath, json_encode(['client_email' => 'robot@example.iam.gserviceaccount.com', 'private_key' => '-----BEGIN PRIVATE KEY-----\nbroken']));
        $this->file(['S1' => ['1' => 'in_stock']]);

        $this->artisan('qammaris:google-local-push')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_at_most_one_hundred_lines_per_run(): void
    {
        $this->fakeGoogle();
        $this->file(['S1' => array_fill_keys(array_map('strval', range(1, 130)), 'in_stock')]);

        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(100, $this->inserts());
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(130, $this->inserts());
    }

    public function test_the_server_makes_its_own_key_and_shows_only_the_public_certificate(): void
    {
        $directory = sys_get_temp_dir().'/gmc-'.bin2hex(random_bytes(4));
        config([
            'services.google_merchant.credentials' => $directory.'/service-account.json',
            'services.google_merchant.client_email' => 'robot@example.iam.gserviceaccount.com',
        ]);
        $this->get('/feeds/google-merchant-certificate.pem')->assertNotFound();

        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $key = json_decode((string) file_get_contents($directory.'/service-account.json'), true);
        $this->assertSame('robot@example.iam.gserviceaccount.com', $key['client_email']);
        $this->assertNotFalse(openssl_pkey_get_private($key['private_key']));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($directory.'/service-account.json')), -4));
        $certificate = $this->get('/feeds/google-merchant-certificate.pem')->assertOk()->getContent();
        $this->assertStringStartsWith('-----BEGIN CERTIFICATE-----', $certificate);
        $this->assertStringNotContainsString('PRIVATE KEY', $certificate);
        $this->assertSame(openssl_pkey_get_details(openssl_pkey_get_private($key['private_key']))['key'], openssl_pkey_get_details(openssl_pkey_get_public($certificate))['key']);
        Http::assertNothingSent();

        // An existing key is never replaced.
        $before = file_get_contents($directory.'/service-account.json');
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertSame($before, file_get_contents($directory.'/service-account.json'));

        // A lost certificate is made again from the same key.
        unlink($directory.'/public-certificate.pem');
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertSame(openssl_pkey_get_details(openssl_pkey_get_public($certificate))['key'], openssl_pkey_get_details(openssl_pkey_get_public((string) file_get_contents($directory.'/public-certificate.pem')))['key']);
        $this->assertSame('0644', substr(sprintf('%o', fileperms($directory.'/public-certificate.pem')), -4));
        $this->assertSame('0711', substr(sprintf('%o', fileperms($directory)), -4));

        // A lost key file is reported, not silently replaced by one Google does not know.
        unlink($directory.'/service-account.json');
        $this->artisan('qammaris:google-local-push')->assertFailed();
        $this->assertFileDoesNotExist($directory.'/service-account.json');
        array_map('unlink', glob($directory.'/*'));
        rmdir($directory);
    }

    public function test_a_failed_registration_sends_nothing_and_retries(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            self::REGISTER => Http::sequence()->push(['error' => 'x'], 500)->push(['error' => 'already'], 409),
            self::INSERT => Http::response([]),
        ]);
        $this->file(['S1' => ['1' => 'in_stock']]);

        // Before the certificate is uploaded the schedule stays quiet and asks again in ten minutes.
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(0, $this->inserts());
        Http::assertSentCount(2);

        $this->travel(11)->minutes();
        $this->artisan('qammaris:google-local-push')->assertSuccessful();
        $this->assertCount(1, $this->inserts(), 'already registered counts as registered');
    }

    public function test_register_command_links_the_cloud_project(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token']),
            'merchantapi.googleapis.com/accounts/v1/accounts/5937255460/developerRegistration:registerGcp' => Http::response([]),
        ]);

        $this->artisan('qammaris:google-merchant-register', ['--email' => 'store@example.com'])->assertSuccessful();
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'registerGcp') && $request['developerEmail'] === 'store@example.com');
    }

    public function test_runs_every_minute_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'qammaris:google-local-push'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }

    private function fakeGoogle(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'test-token', 'expires_in' => 3600]),
            self::REGISTER => Http::response([]),
            self::INSERT => Http::response([]),
        ]);
    }

    /** @param  array<string, array<string, string>>  $stores */
    private function file(array $stores): void
    {
        $lines = ["store_code\tid\tavailability"];
        foreach ($stores as $store => $products) {
            foreach ($products as $id => $availability) {
                $lines[] = "{$store}\t{$id}\t{$availability}";
            }
        }
        Storage::disk(GenerateMetaCatalogFeed::DISK)->put(GenerateMetaCatalogFeed::GOOGLE_LOCAL_PATH, implode("\n", $lines)."\n");
    }

    /** @return list<Request> */
    private function inserts(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $request) => str_contains($request->url(), 'localInventories:insert'))->values()->all();
    }
}
