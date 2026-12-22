<?php

namespace Axvi\Maintenance\Events;

use Illuminate\Foundation\Events\Dispatchable;

class MaintenanceModeDisabled
{
    use Dispatchable;

    public function __construct(
        /** The tenant, or null for the whole application. */
        public readonly ?string $tenant = null,
    ) {}
}
