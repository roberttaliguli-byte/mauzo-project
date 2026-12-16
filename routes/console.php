<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Clean old login histories daily (keep last 90 days)
Schedule::command('clean:login-histories --days=90')->daily();

// Send package expiry email notifications
Schedule::command('emails:package-expiry')  // This matches your command signature
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/package-expiry-emails.log'));

// Also check every 6 hours for urgent expiries (<=5 days)
Schedule::command('emails:package-expiry')
    ->everySixHours()
    ->between('6:00', '22:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/package-expiry-emails.log'));

// ── Push notifications (FCM) ────────────────────────────────────
// Requires the production cron to run `schedule:run` every minute
// and a queue worker for SendPushNotification jobs.
// All times are Africa/Dar_es_Salaam (config/app.php timezone).
//
// Per-branch sales reports: yesterday's report at 08:00 (plus today's
// progress), then today's running report at 09:00 and every 3 hours,
// with the final report at 23:59. Each slot is deduped per
// company/branch/date inside BusinessNotificationService, so a
// scheduler re-run never duplicates a notification. The older
// `push:daily-digest` command is kept for manual use but no longer
// scheduled, to avoid a second, overlapping morning report.
$reportLog = storage_path('logs/push-digests.log');

Schedule::command('push:sales-reports morning')
    ->dailyAt('08:00')
    ->timezone('Africa/Dar_es_Salaam')
    ->withoutOverlapping()
    ->appendOutputTo($reportLog);

foreach (['0900' => '09:00', '1200' => '12:00', '1500' => '15:00', '1800' => '18:00', '2100' => '21:00'] as $slot => $time) {
    Schedule::command("push:sales-reports {$slot}")
        ->dailyAt($time)
        ->timezone('Africa/Dar_es_Salaam')
        ->withoutOverlapping()
        ->appendOutputTo($reportLog);
}

Schedule::command('push:sales-reports 2359')
    ->dailyAt('23:59')
    ->timezone('Africa/Dar_es_Salaam')
    ->withoutOverlapping()
    ->appendOutputTo($reportLog);

Schedule::command('push:debt-reminders')
    ->dailyAt('08:05')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/push-digests.log'));

Schedule::command('push:expiry-alerts')
    ->dailyAt('08:10')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/push-digests.log'));

Schedule::command('push:long-open-shifts')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/push-digests.log'));