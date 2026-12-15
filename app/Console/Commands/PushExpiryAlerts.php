<?php

namespace App\Console\Commands;

use App\Services\BusinessNotificationService;
use Illuminate\Console\Command;

class PushExpiryAlerts extends Command
{
    protected $signature = 'push:expiry-alerts';
    protected $description = 'Notify bosses/managers about expired and soon-expiring products';

    public function handle(BusinessNotificationService $service): int
    {
        $sent = $service->expiryAlerts();
        $this->info("Expiry alert pushes dispatched: {$sent}");

        return self::SUCCESS;
    }
}
