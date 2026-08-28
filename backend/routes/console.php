<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
| Driven by one cron entry on the server — see the provisioning runbook,
| step 9a. Without that entry none of this runs:
|
|   * * * * * cd /var/www/mera-musafir/backend && php artisan schedule:run >> /dev/null 2>&1
*/

// An approved booking holds seats nobody has paid for. The read paths expire
// them lazily, so capacity is honest for any package someone is looking at —
// but a package nobody happens to browse would hold stale seats indefinitely
// and could "sell out" to people who never paid.
Schedule::command('bookings:expire')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();
