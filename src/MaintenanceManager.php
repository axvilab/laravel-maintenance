<?php

namespace Axvi\Maintenance;

use Axvi\Maintenance\Events\MaintenanceModeDisabled;
use Axvi\Maintenance\Events\MaintenanceModeEnabled;
use Axvi\Maintenance\Models\MaintenanceIp;
use Axvi\Maintenance\Models\MaintenanceSetting;
use Axvi\Maintenance\Models\MaintenanceToken;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class MaintenanceManager
{
    protected const CACHE_KEY_SETTING = 'maintenance:setting';

    protected const CACHE_KEY_IPS = 'maintenance:ips';

    protected const CACHE_KEY_TOKENS = 'maintenance:tokens';

    /**
     * How often a token's last_used_at is written while the cache is on, in seconds.
     */
    protected const MARK_USED_EVERY = 60;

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

        return [
            'is_active' => $setting->is_active,
            'message' => $setting->message,
            'retry_after' => $setting->retry_after,
            'refresh' => $setting->refresh,
            'ends_at' => $setting->ends_at?->toDateTimeString(),
            'ips' => $ips->toArray(),
            'tokens' => $tokens->toArray(),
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
    }

    /**
     * Get cached setting or fetch from DB.
     */
    /**
     * The settings row, cached like the state isDown() reads.
     */
    public function setting(): MaintenanceSetting
    {
        return $this->cachedSetting();
    }

    protected function cachedSetting(): MaintenanceSetting
    {
        if (! config('maintenance.cache.enabled', true)) {
            return MaintenanceSetting::current();
        }

        $ttl = config('maintenance.cache.ttl', 60);

        /** @var MaintenanceSetting */
        return $this->cacheStore()->remember(self::CACHE_KEY_SETTING, $ttl, function () {
            return MaintenanceSetting::current();
        });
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
