<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('qammaris-app:sync')->everyThirtyMinutes()->withoutOverlapping();
// Order API v1 (ORD-02e): webhook retries every minute; idempotency/outbox housekeeping daily.
Schedule::command('qammaris:orders:deliver-webhooks')->everyMinute()->withoutOverlapping();
Schedule::command('qammaris:orders:prune-api')->dailyAt('03:30');
// W8: scheduler, worker and Laravel logs never stop growing on their own.
Schedule::command('qammaris:logs:trim')->dailyAt('03:40');
// WAIT-01: "Kabari saya saat ready" requests to the App Daftar Tunggu.
Schedule::command('qammaris:restock-requests:deliver')->everyMinute()->withoutOverlapping();
// ORD-15: payment deadlines (48 hours) and automatic cancellation of unpaid orders.
// In the background like the heavy tasks below: the server tick skips a minute while schedule:run is still busy (W9).
Schedule::command('qammaris:orders:expire-unpaid')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground()
    ->appendOutputTo(storage_path('logs/qammaris-scheduler.log'));
// MEMBER-03: points and vouchers of a website checkout Qammaris App gave no answer for. In the background: a slow App must
// not hold up the other every-minute tasks.
Schedule::command('qammaris:orders:settle-member-points')->everyMinute()->withoutOverlapping(10)->runInBackground()
    ->appendOutputTo(storage_path('logs/qammaris-scheduler.log'));
// POS-PHOTO-01: small product photos for the Qammaris POS grid; after the backfill a run only checks files.
// The overlap lock expires after 10 minutes, so a run that died cannot block thumbnails for a day.
Schedule::command('qammaris:product-thumbnails')->everyMinute()->withoutOverlapping(10)->runInBackground()
    ->appendOutputTo(storage_path('logs/qammaris-scheduler.log'));
// CAT-META-01: JPEG catalog photos for the WhatsApp catalog feed; same backfill and lock rules as the thumbnails.
Schedule::command('qammaris:catalog-images')->everyMinute()->withoutOverlapping(10)->runInBackground()
    ->appendOutputTo(storage_path('logs/qammaris-scheduler.log'));
// CAT-META-01: the catalog CSV itself; a failed or mostly photo-less build keeps the previous file.
Schedule::command('qammaris:catalog-feed')->everyTenMinutes()->withoutOverlapping(10)->runInBackground()
    ->appendOutputTo(storage_path('logs/qammaris-scheduler.log'));
// CAT-GOOGLE-02: in-store availability changes to Google within minutes (no key file = nothing sent).
// In the background: a slow Google must not hold up the other every-minute tasks.
Schedule::command('qammaris:google-local-push')->everyMinute()->withoutOverlapping(10)->runInBackground();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
