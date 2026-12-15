<?php

namespace App\Console\Commands;

use App\Services\BusinessNotificationService;
use Illuminate\Console\Command;

class PushDailyDigest extends Command
{
    protected $signature = 'push:daily-digest';
    protected $description = 'Send yesterday sales/expenses/debts digest pushes to bosses and managers';

    public function handle(BusinessNotificationService $service): int
    {
        $sent = $service->dailyDigest();
        $this->info("Daily digest pushes dispatched: {$sent}");

        return self::SUCCESS;
    }
}
