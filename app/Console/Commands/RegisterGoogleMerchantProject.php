<?php

namespace App\Console\Commands;

use App\Services\GoogleMerchantClient;
use Illuminate\Console\Command;

/** CAT-GOOGLE-02: one-time link of the Cloud project behind the Merchant API key to the Merchant Center account. */
class RegisterGoogleMerchantProject extends Command
{
    protected $signature = 'qammaris:google-merchant-register {--email= : Google account that gets the API developer role (the store account)}';

    protected $description = 'Register the Merchant API key\'s Cloud project with the Merchant Center account (once)';

    public function handle(GoogleMerchantClient $google): int
    {
        if (! $google->configured()) {
            $this->error('No Merchant API key configured (services.google_merchant).');

            return self::FAILURE;
        }
        $response = $google->registerProject($this->option('email'));
        if (! $response->successful()) {
            $this->error('Registration failed with HTTP '.$response->status().'.');

            return self::FAILURE;
        }
        $this->info('Cloud project registered with Merchant Center.');

        return self::SUCCESS;
    }
}
