<?php

namespace App\Console\Commands;

use App\Services\BusinessNotificationService;
use Illuminate\Console\Command;

/**
 * Scheduled per-branch sales reports, driven by routes/console.php:
 *  - morning : 08:00 yesterday's report + today's progress so far
 *  - 0900/1200/1500/1800/2100 : today's running report every 3 hours
 *  - 2359    : final report for today
 *
 * Each slot is claimed atomically per company/branch/date in
 * BusinessNotificationService, so re-running the command cannot
 * duplicate a notification. Use --force to re-send a slot manually.
 */
class PushSalesReports extends Command
{
    protected $signature = 'push:sales-reports {slot=morning : morning|0900|1200|1500|1800|2100|2359} {--force : Ignore the duplicate-send guard}';

    protected $description = 'Send per-branch sales report pushes (morning digest and intraday updates)';

    private const SLOTS = ['morning', '0900', '1200', '1500', '1800', '2100', '2359'];

    public function handle(BusinessNotificationService $service): int
    {
        $slot = strtolower(trim((string) $this->argument('slot')));
        if (!in_array($slot, self::SLOTS, true)) {
            $this->error('Unknown slot "' . $slot . '". Expected one of: ' . implode(', ', self::SLOTS));

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $sent = $slot === 'morning'
            ? $service->morningSalesReport($force)
            : $service->todaySalesReport($slot, $force);

        $this->info("Sales report pushes dispatched [{$slot}]: {$sent}");

        return self::SUCCESS;
    }
}
