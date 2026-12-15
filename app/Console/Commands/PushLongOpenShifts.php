<?php

namespace App\Console\Commands;

use App\Services\BusinessNotificationService;
use Illuminate\Console\Command;

class PushLongOpenShifts extends Command
{
    protected $signature = 'push:long-open-shifts';
    protected $description = 'Warn about shifts left open beyond the long-open threshold (once per day per shift)';

    public function handle(BusinessNotificationService $service): int
    {
        $sent = $service->longOpenShifts();
        $this->info("Long-open shift pushes dispatched: {$sent}");

        return self::SUCCESS;
    }
}
