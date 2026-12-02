<?php

namespace Axvi\Maintenance\Http\Middleware;

use Axvi\Maintenance\Events\MaintenanceBypassGranted;
use Axvi\Maintenance\MaintenanceManager;
use Axvi\Maintenance\Models\MaintenanceSetting;
use Axvi\Maintenance\Models\MaintenanceToken;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

class CheckMaintenanceMode
{
    protected const COOKIE_PURPOSE = 'laravel-maintenance-bypass';

    public function __construct(
        protected MaintenanceManager $manager,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Not in maintenance — pass through immediately
        if (! $this->manager->isDown()) {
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
        if ($ip && $this->manager->isIpAllowed($ip)) {
            event(new MaintenanceBypassGranted('ip', $ip));

            return $next($request);
        }

        // 2. Bypass cookie check
        $cookieName = config('maintenance.middleware.cookie_name', 'laravel_maintenance');
        $cookieHash = $this->cookieTokenHash($request->cookie($cookieName));
        if ($cookieHash !== null && ($name = $this->allowTokenHash($cookieHash)) !== null) {
            event(new MaintenanceBypassGranted('cookie', $name));

            return $next($request);
        }

        // 3. Header check (for APIs / headless apps)
        $headerName = config('maintenance.middleware.header_name', 'X-Maintenance-Token');
        $headerValue = $request->header($headerName);
        if (is_string($headerValue) && $headerValue !== ''
            && ($name = $this->allowTokenHash(MaintenanceToken::hash($headerValue))) !== null) {
            event(new MaintenanceBypassGranted('header', $name));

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
        if (! $this->manager->isDown()) {
            abort(404);
        }

        $hash = MaintenanceToken::hash($token);
        $name = $this->allowTokenHash($hash);
        if ($name === null) {
            abort(404);
        }

        event(new MaintenanceBypassGranted('url', $name));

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
        $name = $this->manager->tokenNameForHash($hash);

        if ($name !== null) {
            $this->manager->markTokenUsed($hash);
        }

        return $name;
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
        $setting = MaintenanceSetting::current();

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
