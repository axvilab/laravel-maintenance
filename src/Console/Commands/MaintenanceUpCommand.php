<?php

namespace Axvi\Maintenance\Console\Commands;

use Axvi\Maintenance\MaintenanceManager;
use Illuminate\Console\Command;

class MaintenanceUpCommand extends Command
{
    protected $signature = 'maintenance:up
        {--tenant= : Bring back only this tenant}
    ';

    protected $description = 'Disable maintenance mode and bring the application back online';

    public function handle(MaintenanceManager $manager): int
    {
        $tenant = $this->option('tenant');

        if ($tenant === '') {
            $this->components->error('Please provide a tenant.');

            return self::FAILURE;
        }
        if ($tenant !== null) {
            $manager->forTenant($tenant)->disable();
            $this->components->info("Tenant <fg=green>{$tenant}</> is now live.");

            return self::SUCCESS;
        }

        $manager->disable();

        $this->components->info('Application is now live.');

        return self::SUCCESS;
    }
}
