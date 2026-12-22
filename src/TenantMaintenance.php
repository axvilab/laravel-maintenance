<?php

namespace Axvi\Maintenance;

use Axvi\Maintenance\Events\MaintenanceModeDisabled;
use Axvi\Maintenance\Events\MaintenanceModeEnabled;
use Axvi\Maintenance\Models\MaintenanceTenant;
use Illuminate\Support\Carbon;

/**
 * Maintenance mode of one tenant: Maintenance::forTenant('acme'). The others stay up.
 */
class TenantMaintenance
{
    public function __construct(
        protected MaintenanceManager $manager,
        protected string $tenant,
    ) {}

    /**
     * Whether this tenant is down on its own. The whole application being down is
     * Maintenance::isDown().
     */
    public function isDown(): bool
    {
        $row = $this->row();

        if ($row === null) {
            return false;
        }

        if ($row->ends_at && Carbon::now()->greaterThanOrEqualTo($row->ends_at)) {
            $this->end();

            return false;
        }

        return true;
    }

    /**
     * Take this tenant down.
     *
     * @param  array{
     *     message?: string|null,
     *     retry_after?: int,
     *     refresh?: int|null,
     *     ends_at?: string|Carbon|null,
     * }  $options
     */
    public function enable(array $options = []): void
    {
        $endsAt = isset($options['ends_at'])
            ? Carbon::parse($options['ends_at'])
            : null;

        MaintenanceTenant::updateOrCreate(['tenant' => $this->tenant], [
            'message' => $options['message'] ?? null,
            'retry_after' => $options['retry_after'] ?? 60,
            'refresh' => $options['refresh'] ?? null,
            'ends_at' => $endsAt,
        ]);

        $this->manager->flushCache();

        event(new MaintenanceModeEnabled(
            message: $options['message'] ?? '',
            endsAt: $endsAt?->toIso8601String(),
            tenant: $this->tenant,
        ));
    }

    /**
     * Bring this tenant back. Nothing happens when it's up already.
     */
    public function disable(): void
    {
        $this->bringBack(MaintenanceTenant::where('tenant', $this->tenant)->delete());
    }

    /**
     * The tenant's message and times, or null while it's up (cached).
     */
    public function setting(): ?MaintenanceTenant
    {
        return $this->isDown() ? $this->row() : null;
    }

    /**
     * Bring the tenant back when its time has come. The state read may be a cached one, so
     * maintenance started again meanwhile is left alone.
     */
    protected function end(): void
    {
        $this->bringBack(MaintenanceTenant::where('tenant', $this->tenant)
            ->where('ends_at', '<=', Carbon::now())
            ->delete());
    }

    protected function bringBack(int $deleted): void
    {
        $this->manager->flushCache();

        if ($deleted > 0) {
            event(new MaintenanceModeDisabled($this->tenant));
        }
    }

    protected function row(): ?MaintenanceTenant
    {
        $attributes = $this->manager->downTenants()[$this->tenant] ?? null;

        return $attributes === null ? null : (new MaintenanceTenant)->newFromBuilder($attributes);
    }
}
