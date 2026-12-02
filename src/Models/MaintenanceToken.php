<?php

namespace Axvi\Maintenance\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class MaintenanceToken extends Model
{
    public function getTable(): string
    {
        return config('maintenance.tables.tokens', 'maintenance_tokens');
    }

    public function getConnectionName(): ?string
    {
        return config('maintenance.connection') ?? parent::getConnectionName();
    }

    protected $fillable = [
        'name',
        'token_hash',
        'expires_at',
        'last_used_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    /**
     * Scope: only non-expired tokens.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereNull('expires_at')
                ->orWhere('expires_at', '>', Carbon::now());
        });
    }

    /**
     * Find an active token by its value.
     */
    public static function findByToken(string $token): ?static
    {
        return static::active()->where('token_hash', static::hash($token))->first();
    }

    /**
     * The SHA-256 hash of a token, in hex, as the token_hash column stores it.
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Mark this token as used right now.
     */
    public function markUsed(): void
    {
        $this->update(['last_used_at' => Carbon::now()]);
    }
}
