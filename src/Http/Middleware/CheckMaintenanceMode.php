<?php

namespace Axvi\Maintenance\Http\Middleware;

use Axvi\Maintenance\Events\MaintenanceBypassGranted;
use Axvi\Maintenance\MaintenanceManager;
use Axvi\Maintenance\Models\MaintenanceSetting;
use Axvi\Maintenance\Models\MaintenanceTenant;
use Axvi\Maintenance\Models\MaintenanceToken;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Answers 503 while the application is in maintenance mode, unless the request may pass.
 *
 * It fails open: when it can't read the maintenance state, such as before the package's
 * migrations ran or while the database is down, it lets requests through and logs a warning,
 * rather than failing every request of the site. Once it knows the application is down, a check
 * that fails, such as the IP whitelist, counts as no bypass, so the request gets the 503 page.
 */
class CheckMaintenanceMode
{
    protected const COOKIE_PURPOSE = 'laravel-maintenance-bypass';

    public function __construct(
        protected MaintenanceManager $manager,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Not in maintenance, or the state can't be read: pass through
        try {
            $down = $this->isDown();
        } catch (Throwable $e) {
            $this->warn("Can't read the maintenance state, so the request passes", $e);

            return $next($request);
        }

        if (! $down) {
            return $next($request);
        }

        // Skip excluded paths
        if ($this->isExcludedPath($request)) {
            return $next($request);
        }

        // Skip the bypass route itself
        if ($this->isBypassRoute($request)) {
            return $next($request);
        }

        // 1. IP whitelist check (cached)
        $ip = $request->ip();
        if ($ip && $this->safely(fn () => $this->manager->isIpAllowed($ip), false)) {
            $this->granted('ip', $ip);

            return $next($request);
        }

        // 2. Bypass cookie check
        $cookieName = config('maintenance.middleware.cookie_name', 'laravel_maintenance');
        $cookieHash = $this->cookieTokenHash($request->cookie($cookieName));
        if ($cookieHash !== null && ($name = $this->allowTokenHash($cookieHash)) !== null) {
            $this->granted('cookie', $name);

            return $next($request);
        }

        // 3. Header check (for APIs / headless apps)
        $headerName = config('maintenance.middleware.header_name', 'X-Maintenance-Token');
        $headerValue = $request->header($headerName);
        if (is_string($headerValue) && $headerValue !== ''
            && ($name = $this->allowTokenHash(MaintenanceToken::hash($headerValue))) !== null) {
            $this->granted('header', $name);

            return $next($request);
        }

        // 4. Return 503 response
        return $this->buildMaintenanceResponse($request);
    }

    /**
     * Handle a request for a bypass secret URL: /maintenance/{token}
     * Called from ServiceProvider route registration. The URL works only while the application
     * is down; the cookie holds the token's hash, encrypted with the application key.
     */
    public function handleBypassRoute(Request $request, string $token): Response
    {
        // The route knows no tenant, so any tenant being down is enough: the cookie opens only what
        // the token opens
        if (! $this->safely(fn () => $this->manager->isDown(), false)
            && ! $this->safely(fn () => $this->manager->downTenants() !== [], false)) {
            abort(404);
        }

        $hash = MaintenanceToken::hash($token);
        try {
            $name = $this->manager->tokenNameForHash($hash);
        } catch (Throwable $e) {
            $this->warn("Can't check a maintenance bypass token", $e);

            return $this->buildMaintenanceResponse($request);
        }
        if ($name === null) {
            abort(404);
        }

        $this->markUsed($hash);
        $this->granted('url', $name);

        $cookieName = config('maintenance.middleware.cookie_name', 'laravel_maintenance');
        $cookieLifetime = config('maintenance.middleware.cookie_lifetime', 720);
        $cookieSameSite = config('maintenance.middleware.cookie_same_site', 'lax');

        return redirect('/')->withCookie(
            cookie($cookieName, Crypt::encrypt(['purpose' => self::COOKIE_PURPOSE, 'token_hash' => $hash]), $cookieLifetime, '/', null, true, true, false, $cookieSameSite)
        );
    }

    /**
     * The name of the token with this hash, if it exists and hasn't expired. A valid token is
     * marked as used.
     */
    protected function allowTokenHash(string $hash): ?string
    {
        $name = $this->safely(fn () => $this->manager->tokenNameForHash($hash), null);

        if ($name !== null) {
            $this->markUsed($hash);
        }

        return $name;
    }

    /**
     * Record that a token was used. Failing to record it doesn't stop the request.
     */
    protected function markUsed(string $hash): void
    {
        $this->safely(fn () => $this->manager->markTokenUsed($hash), null);
    }

    /**
     * Tell listeners a request passed. A failing listener doesn't stop the request.
     */
    protected function granted(string $type, string $value): void
    {
        $this->safely(fn () => event(new MaintenanceBypassGranted($type, $value)), null);
    }

    /**
     * The check's answer, or $fallback with a warning when the check fails.
     *
     * @template T
     *
     * @param  callable(): T  $check
     * @param  T  $fallback
     * @return T
     */
    protected function safely(callable $check, mixed $fallback): mixed
    {
        try {
            return $check();
        } catch (Throwable $e) {
            $this->warn("Can't check a maintenance bypass", $e);

            return $fallback;
        }
    }

    /**
     * Log a warning, at most once a minute, so a database outage doesn't flood the log. When
     * the cache can't tell, it logs anyway.
     */
    protected function warn(string $message, Throwable $e): void
    {
        try {
            $first = Cache::store(config('maintenance.cache.store'))->add('maintenance:warned', true, 60);
        } catch (Throwable) {
            $first = true;
        }

        if ($first) {
            Log::warning("laravel-maintenance: {$message}", ['exception' => $e]);
        }
    }

    /**
     * The token hash in a bypass cookie, or null when the cookie isn't one this package set.
     */
    protected function cookieTokenHash(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $payload = Crypt::decrypt($value);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($payload) || ($payload['purpose'] ?? null) !== self::COOKIE_PURPOSE
            || ! is_string($payload['token_hash'] ?? null)) {
            return null;
        }

        return $payload['token_hash'];
    }

    protected function isDown(): bool
    {
        return $this->manager->isDown();
    }

    /**
     * What the 503 response tells.
     */
    protected function setting(): MaintenanceSetting|MaintenanceTenant|null
    {
        return $this->manager->setting();
    }

    protected function isExcludedPath(Request $request): bool
    {
        $except = config('maintenance.except', []);

        foreach ($except as $pattern) {
            if ($request->is($pattern)) {
                return true;
            }
        }

        return false;
    }

    protected function isBypassRoute(Request $request): bool
    {
        if (! config('maintenance.bypass_route.enabled', true)) {
            return false;
        }

        $prefix = trim(config('maintenance.bypass_route.prefix', 'maintenance'), '/');

        return $request->is("{$prefix}/*");
    }

    protected function buildMaintenanceResponse(Request $request): Response
    {
        $setting = $this->safely(
            fn () => $this->setting(),
            null,
        ) ?? new MaintenanceSetting(['retry_after' => 60]);

        $retryAfter = $setting->retry_after ?? 60;
        $refresh = $setting->refresh;

        $headers = ['Retry-After' => $retryAfter];
        if ($refresh) {
            $headers['Refresh'] = $refresh;
        }

        // Return JSON for API / XMLHttpRequest
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $setting->message ?? 'Service Unavailable',
            ], 503, $headers);
        }

        return response()->view(
            config('maintenance.response.view', 'maintenance::503'),
            ['setting' => $setting],
            503,
            $headers
        );
    }
}
