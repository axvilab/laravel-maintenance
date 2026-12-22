<?php

namespace Axvi\Maintenance\Http\Middleware;

use Axvi\Maintenance\Models\MaintenanceSetting;
use Axvi\Maintenance\Models\MaintenanceTenant;

/**
 * Answers 503 while the request's tenant is down, with the same bypasses as the application's own
 * maintenance mode. Put it after the middleware that finds the tenant.
 */
class CheckTenantMaintenanceMode extends CheckMaintenanceMode
{
    protected function isDown(): bool
    {
        return $this->manager->currentTenant()?->isDown() ?? false;
    }

    protected function setting(): MaintenanceSetting|MaintenanceTenant|null
    {
        return $this->manager->currentTenant()?->setting();
    }
}
