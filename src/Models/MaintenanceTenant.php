<?php

namespace Axvi\Maintenance\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A tenant that is down. There is no row for a tenant that is up.
 */
class MaintenanceTenant extends Model
{
    public function getTable(): string
    {
        return config('maintenance.tables.tenants', 'maintenance_tenants');
    }

    public function getConnectionName(): ?string
    {
        return config('maintenance.connection') ?? parent::getConnectionName();
    }

    protected $fillable = [
        'tenant',
        'message',
        'retry_after',
        'refresh',
        'ends_at',
    ];

    protected $casts = [
        'retry_after' => 'integer',
        'refresh' => 'integer',
        'ends_at' => 'datetime',
    ];

    /**
     * Scope: only tenants whose maintenance hasn't ended.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereNull('ends_at')
                ->orWhere('ends_at', '>', Carbon::now());
        });
    }
}
