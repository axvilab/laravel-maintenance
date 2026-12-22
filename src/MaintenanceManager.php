<?php

namespace Axvi\Maintenance;

use Axvi\Maintenance\Events\MaintenanceModeDisabled;
use Axvi\Maintenance\Events\MaintenanceModeEnabled;
use Axvi\Maintenance\Models\MaintenanceIp;
use Axvi\Maintenance\Models\MaintenanceSetting;
use Axvi\Maintenance\Models\MaintenanceTenant;
use Axvi\Maintenance\Models\MaintenanceToken;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class MaintenanceManager
{
    protected const CACHE_KEY_SETTING = 'maintenance:setting:attributes';

    protected const CACHE_KEY_IPS = 'maintenance:ips';

    protected const CACHE_KEY_TOKENS = 'maintenance:tokens';

    protected const CACHE_KEY_TENANTS = 'maintenance:tenants';

    /**
     * How often a token's last_used_at is written while the cache is on, in seconds.
     */
    protected const MARK_USED_EVERY = 60;

    /**
     * @var (Closure(): (string|int|null))|null
     */
    protected ?Closure $tenantResolver = null;

    /**
     * Maintenance mode of one tenant, whatever the state of the others and of the application.
     */
    public function forTenant(string|int $tenant): TenantMaintenance
    {
        return new TenantMaintenance($this, (string) $tenant);
    }

    /**
     * How to tell the tenant of the current request: its key, or null outside of any tenant.
     *
     * @param  callable(): (string|int|null)  $resolver
     */
    public function resolveTenantUsing(callable $resolver): void
    {
        $this->tenantResolver = $resolver(...);
    }

    /**
     * Maintenance mode of the current request's tenant, or null outside of any tenant.
     */
    public function currentTenant(): ?TenantMaintenance
    {
        $tenant = $this->tenantResolver === null ? null : ($this->tenantResolver)();

        return $tenant === null ? null : $this->forTenant($tenant);
    }

    /**
     * The rows of the tenants that are down, by tenant (cached).
     *
     * @return array<string, array<string, mixed>>
     */
    public function downTenants(): array
    {
        return $this->remember(self::CACHE_KEY_TENANTS, fn () => MaintenanceTenant::all()
            ->mapWithKeys(fn ($row) => [$row->tenant => $row->getAttributes()])
            ->all());
    }

    /**
     * Check if the application is currently in maintenance mode.
     * Auto-disables if ends_at has passed.
     */
    public function isDown(): bool
    {
        $setting = $this->cachedSetting();

        if (! $setting->is_active) {
            return false;
        }

        // Auto-disable when scheduled end time has passed
        if ($setting->ends_at && Carbon::now()->greaterThanOrEqualTo($setting->ends_at)) {
            $this->disable();

            return false;
        }

        return true;
    }

    /**
     * Enable maintenance mode.
     *
     * @param  array{
     *     message?: string,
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

        MaintenanceSetting::updateOrCreate([], [
            'is_active' => true,
            'message' => $options['message'] ?? null,
            'retry_after' => $options['retry_after'] ?? 60,
            'refresh' => $options['refresh'] ?? null,
            'ends_at' => $endsAt,
        ]);

        $this->flushCache();

        event(new MaintenanceModeEnabled(
            message: $options['message'] ?? '',
            endsAt: $endsAt?->toIso8601String(),
        ));
    }

    /**
     * Disable maintenance mode.
     */
    public function disable(): void
    {
        MaintenanceSetting::updateOrCreate([], [
            'is_active' => false,
            'ends_at' => null,
        ]);

        $this->flushCache();

        event(new MaintenanceModeDisabled);
    }

    /**
     * Add an IP to the whitelist.
     */
    public function addIp(string $ip, ?string $label = null, ?Carbon $expiresAt = null): void
    {
        MaintenanceIp::updateOrCreate(
            ['ip' => $ip],
            ['label' => $label, 'expires_at' => $expiresAt]
        );

        $this->flushCache();
    }

    /**
     * Remove an IP from the whitelist.
     */
    public function removeIp(string $ip): bool
    {
        $deleted = (bool) MaintenanceIp::where('ip', $ip)->delete();

        if ($deleted) {
            $this->flushCache();
        }

        return $deleted;
    }

    /**
     * Add or update a named bypass token. Only the token's SHA-256 hash is stored, so the value
     * can't be read back later.
     */
    public function addToken(string $name, string $token, ?Carbon $expiresAt = null): void
    {
        MaintenanceToken::updateOrCreate(
            ['name' => $name],
            ['token_hash' => MaintenanceToken::hash($token), 'expires_at' => $expiresAt]
        );

        $this->flushCache();
    }

    /**
     * Revoke a named bypass token.
     */
    public function revokeToken(string $name): bool
    {
        $deleted = (bool) MaintenanceToken::where('name', $name)->delete();

        if ($deleted) {
            $this->flushCache();
        }

        return $deleted;
    }

    /**
     * The name of the token with this value, if it exists and hasn't expired (cached).
     */
    public function tokenName(string $token): ?string
    {
        return $this->tokenNameForHash(MaintenanceToken::hash($token));
    }

    /**
     * The name of the token with this SHA-256 hash, if it exists and hasn't expired (cached).
     */
    public function tokenNameForHash(string $hash): ?string
    {
        $tokens = $this->remember(self::CACHE_KEY_TOKENS, fn () => MaintenanceToken::active()
            ->get(['name', 'token_hash', 'expires_at'])
            ->mapWithKeys(fn ($row) => [$row->token_hash => [
                'name' => $row->name,
                'expires_at' => $row->expires_at?->getTimestamp(),
            ]])
            ->all());

        $match = $tokens[$hash] ?? null;

        if ($match === null || ! $this->isUnexpired($match['expires_at'])) {
            return null;
        }

        return $match['name'];
    }

    /**
     * Record that the token with this SHA-256 hash let a request through. With the cache on,
     * this writes at most once a minute per token, so a busy client doesn't write to the
     * database on every request.
     */
    public function markTokenUsed(string $hash): void
    {
        if (config('maintenance.cache.enabled', true)
            && ! $this->cacheStore()->add('maintenance:used:'.$hash, true, self::MARK_USED_EVERY)) {
            return;
        }

        MaintenanceToken::where('token_hash', $hash)->update(['last_used_at' => Carbon::now()]);
    }

    /**
     * Get the current maintenance status as an array (for CLI display).
     */
    public function getStatus(): array
    {
        $setting = MaintenanceSetting::current();
        $ips = MaintenanceIp::active()->get(['ip', 'label', 'expires_at']);
        $tokens = MaintenanceToken::active()->get(['name', 'expires_at', 'last_used_at']);
        // Before the tenants' migration ran, the application's own status is still told
        $row = new MaintenanceTenant;
        $tenants = $row->getConnection()->getSchemaBuilder()->hasTable($row->getTable())
            ? MaintenanceTenant::active()->orderBy('tenant')->get(['tenant', 'message', 'ends_at'])
            : collect();

        return [
            'is_active' => $setting->is_active,
            'message' => $setting->message,
            'retry_after' => $setting->retry_after,
            'refresh' => $setting->refresh,
            'ends_at' => $setting->ends_at?->toDateTimeString(),
            'ips' => $ips->toArray(),
            'tokens' => $tokens->toArray(),
            'tenants' => $tenants->toArray(),
        ];
    }

    /**
     * Flush all maintenance cache keys.
     */
    public function flushCache(): void
    {
        if (! config('maintenance.cache.enabled', true)) {
            return;
        }

        $store = $this->cacheStore();
        $store->forget(self::CACHE_KEY_SETTING);
        $store->forget(self::CACHE_KEY_IPS);
        $store->forget(self::CACHE_KEY_TOKENS);
        $store->forget(self::CACHE_KEY_TENANTS);
    }

    /**
     * The settings row, cached like the state isDown() reads.
     */
    public function setting(): MaintenanceSetting
    {
        return $this->cachedSetting();
    }

    protected function cachedSetting(): MaintenanceSetting
    {
        // Plain values, not the model: Laravel 13 applications don't unserialize objects from the
        // cache unless `cache.serializable_classes` allows them.
        $attributes = $this->remember(self::CACHE_KEY_SETTING, fn () => MaintenanceSetting::current()->getAttributes());

        return (new MaintenanceSetting)->newFromBuilder($attributes);
    }

    /**
     * Get cached list of allowed IPs.
     */
    public function isIpAllowed(string $ip): bool
    {
        /** @var array<string, int|null> $allowedIps ip => expiry as a Unix timestamp */
        $allowedIps = $this->remember(self::CACHE_KEY_IPS, fn () => MaintenanceIp::active()
            ->get(['ip', 'expires_at'])
            ->mapWithKeys(fn ($row) => [$row->ip => $row->expires_at?->getTimestamp()])
            ->all());

        return array_key_exists($ip, $allowedIps) && $this->isUnexpired($allowedIps[$ip]);
    }

    /**
     * The callback's value, kept in the cache unless the cache is turned off.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function remember(string $key, callable $callback): mixed
    {
        if (! config('maintenance.cache.enabled', true)) {
            return $callback();
        }

        return $this->cacheStore()->remember($key, config('maintenance.cache.ttl', 60), $callback);
    }

    protected function isUnexpired(?int $expiresAt): bool
    {
        return $expiresAt === null || $expiresAt > Carbon::now()->getTimestamp();
    }

    protected function cacheStore(): Repository
    {
        $store = config('maintenance.cache.store');

        return Cache::store($store);
    }
}
