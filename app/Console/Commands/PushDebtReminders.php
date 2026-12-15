<?php

namespace App\Console\Commands;

use App\Services\BusinessNotificationService;
use Illuminate\Console\Command;

class PushDebtReminders extends Command
{
    protected $signature = 'push:debt-reminders';
    protected $description = 'Notify bosses/managers about debts due tomorrow and overdue debts';

    public function handle(BusinessNotificationService $service): int
    {
        $sent = $service->debtReminders();
        $this->info("Debt reminder pushes dispatched: {$sent}");

        return self::SUCCESS;
    }
}
