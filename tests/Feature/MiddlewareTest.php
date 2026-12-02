<?php

namespace Axvi\Maintenance\Tests\Feature;

use Axvi\Maintenance\Events\MaintenanceBypassGranted;
use Axvi\Maintenance\Http\Middleware\CheckMaintenanceMode;
use Axvi\Maintenance\MaintenanceManager;
use Axvi\Maintenance\Models\MaintenanceToken;
use Axvi\Maintenance\Tests\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Cookie;

class MiddlewareTest extends TestCase
{
    private MaintenanceManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = app(MaintenanceManager::class);

        // Register a simple test route
        $this->app['router']->get('/test', fn () => 'OK')
            ->middleware(CheckMaintenanceMode::class);
    }

    public function test_passes_through_when_not_in_maintenance(): void
    {
        $this->get('/test')->assertOk()->assertSee('OK');
    }

    public function test_returns_503_when_in_maintenance(): void
    {
        $this->manager->enable(['message' => 'Down for updates']);

        $this->get('/test')->assertStatus(503);
    }

    public function test_returns_json_503_for_api_requests(): void
    {
        $this->manager->enable(['message' => 'API down']);

        $this->getJson('/test')
            ->assertStatus(503)
            ->assertJson(['message' => 'API down']);
    }

    public function test_whitelisted_ip_bypasses_maintenance(): void
    {
        $this->manager->enable();
        $this->manager->addIp('127.0.0.1');

        $this->get('/test')->assertOk();
    }

    public function test_header_token_bypasses_maintenance(): void
    {
        $this->manager->enable();
        $this->manager->addToken('api', 'my-secret');

        $this->get('/test', ['X-Maintenance-Token' => 'my-secret'])
            ->assertOk();

        // Verify token was marked as used
        $token = MaintenanceToken::where('name', 'api')->first();
        $this->assertNotNull($token->last_used_at);
    }

    public function test_revoked_token_stops_working_at_once(): void
    {
        $this->manager->enable();
        $this->manager->addToken('api', 'my-secret');

        $this->get('/test', ['X-Maintenance-Token' => 'my-secret'])->assertOk();

        $this->manager->revokeToken('api');

        $this->get('/test', ['X-Maintenance-Token' => 'my-secret'])->assertStatus(503);
    }

    public function test_cached_token_expires_on_time(): void
    {
        // Longer than the travel below, so the second request reads the cache.
        config(['maintenance.cache.ttl' => 3600]);
        $this->manager->enable();
        $this->manager->addToken('temp', 'short-lived', now()->addMinutes(30));

        $this->get('/test', ['X-Maintenance-Token' => 'short-lived'])->assertOk();

        $this->travel(31)->minutes();

        $this->get('/test', ['X-Maintenance-Token' => 'short-lived'])->assertStatus(503);
    }

    public function test_cached_ip_expires_on_time(): void
    {
        // Longer than the travel below, so the second request reads the cache.
        config(['maintenance.cache.ttl' => 3600]);
        $this->manager->enable(['ends_at' => now()->addDay()]);
        $this->manager->addIp('127.0.0.1', null, now()->addMinutes(30));

        $this->get('/test')->assertOk();

        $this->travel(31)->minutes();

        $this->get('/test')->assertStatus(503);
    }

    public function test_token_is_marked_used_once_a_minute(): void
    {
        $this->freezeSecond();
        $this->manager->enable();
        $this->manager->addToken('api', 'my-secret');
        $lastUsed = fn () => MaintenanceToken::where('name', 'api')->value('last_used_at');

        $this->get('/test', ['X-Maintenance-Token' => 'my-secret'])->assertOk();
        $first = $lastUsed();
        $this->assertNotNull($first);

        $this->travel(30)->seconds();
        $this->get('/test', ['X-Maintenance-Token' => 'my-secret'])->assertOk();
        $this->assertEquals($first, $lastUsed());

        $this->travel(31)->seconds();
        $this->get('/test', ['X-Maintenance-Token' => 'my-secret'])->assertOk();
        $this->assertNotEquals($first, $lastUsed());
    }

    public function test_invalid_header_token_gets_503(): void
    {
        $this->manager->enable();

        $this->get('/test', ['X-Maintenance-Token' => 'wrong-token'])
            ->assertStatus(503);
    }

    public function test_cookie_from_the_bypass_url_bypasses_maintenance(): void
    {
        $this->manager->enable();
        $this->manager->addToken('web', 'cookie-secret');

        $cookieName = config('maintenance.middleware.cookie_name', 'laravel_maintenance');
        $cookie = $this->bypassCookie('cookie-secret');

        $this->assertStringNotContainsString('cookie-secret', $cookie->getValue());
        $this->assertStringNotContainsString(hash('sha256', 'cookie-secret'), $cookie->getValue());

        $this->call('GET', '/test', [], [$cookieName => $cookie->getValue()])
            ->assertOk();

        // The token itself in the cookie doesn't work, nor does a forged value.
        $this->call('GET', '/test', [], [$cookieName => 'cookie-secret'])
            ->assertStatus(503);
        $this->call('GET', '/test', [], [$cookieName => Crypt::encrypt('cookie-secret')])
            ->assertStatus(503);

        $this->manager->revokeToken('web');

        $this->call('GET', '/test', [], [$cookieName => $cookie->getValue()])
            ->assertStatus(503);
    }

    public function test_bypass_url_is_not_served_while_up(): void
    {
        $this->manager->addToken('bypass', 'my-bypass-token');

        $prefix = config('maintenance.bypass_route.prefix', 'maintenance');

        $this->get("/{$prefix}/my-bypass-token")
            ->assertNotFound()
            ->assertCookieMissing(config('maintenance.middleware.cookie_name', 'laravel_maintenance'));
    }

    public function test_bypass_event_names_the_token_not_its_value(): void
    {
        Event::fake([MaintenanceBypassGranted::class]);
        $this->manager->enable();
        $this->manager->addToken('api', 'my-secret');

        $this->get('/test', ['X-Maintenance-Token' => 'my-secret'])->assertOk();

        Event::assertDispatched(
            MaintenanceBypassGranted::class,
            fn ($event) => $event->type === 'header' && $event->value === 'api'
        );
    }

    private function bypassCookie(string $token): Cookie
    {
        $prefix = config('maintenance.bypass_route.prefix', 'maintenance');
        $cookieName = config('maintenance.middleware.cookie_name', 'laravel_maintenance');

        $cookie = collect($this->get("/{$prefix}/{$token}")->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === $cookieName);
        $this->assertNotNull($cookie);

        return $cookie;
    }

    public function test_bypass_route_sets_cookie_and_redirects(): void
    {
        $this->manager->enable();
        $this->manager->addToken('bypass', 'my-bypass-token');

        $prefix = config('maintenance.bypass_route.prefix', 'maintenance');

        $response = $this->get("/{$prefix}/my-bypass-token");

        $response->assertRedirect('/');
        $response->assertCookie(config('maintenance.middleware.cookie_name', 'laravel_maintenance'));
    }

    public function test_bypass_cookie_is_lax_so_it_survives_an_external_sso_redirect(): void
    {
        $this->manager->enable();
        $this->manager->addToken('bypass', 'my-bypass-token');

        $prefix = config('maintenance.bypass_route.prefix', 'maintenance');
        $cookieName = config('maintenance.middleware.cookie_name', 'laravel_maintenance');

        $response = $this->get("/{$prefix}/my-bypass-token");

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === $cookieName);

        $this->assertNotNull($cookie);
        $this->assertSame('lax', $cookie->getSameSite());
    }

    public function test_bypass_cookie_lives_twelve_hours(): void
    {
        $this->manager->enable();
        $this->manager->addToken('bypass', 'my-bypass-token');

        $prefix = config('maintenance.bypass_route.prefix', 'maintenance');
        $cookieName = config('maintenance.middleware.cookie_name', 'laravel_maintenance');

        $response = $this->get("/{$prefix}/my-bypass-token");

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === $cookieName);

        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(12 * 60 * 60, $cookie->getMaxAge(), 5);
    }

    public function test_bypass_cookie_same_site_is_configurable(): void
    {
        config(['maintenance.middleware.cookie_same_site' => 'strict']);

        $this->manager->enable();
        $this->manager->addToken('bypass', 'my-bypass-token');

        $prefix = config('maintenance.bypass_route.prefix', 'maintenance');
        $cookieName = config('maintenance.middleware.cookie_name', 'laravel_maintenance');

        $response = $this->get("/{$prefix}/my-bypass-token");

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === $cookieName);

        $this->assertNotNull($cookie);
        $this->assertSame('strict', $cookie->getSameSite());
    }

    public function test_bypass_route_returns_404_for_invalid_token(): void
    {
        $this->manager->enable();

        $prefix = config('maintenance.bypass_route.prefix', 'maintenance');

        $this->get("/{$prefix}/invalid-token")->assertNotFound();
    }

    public function test_retry_after_header_is_present(): void
    {
        $this->manager->enable(['retry_after' => 120]);

        $response = $this->get('/test');

        $response->assertStatus(503);
        $response->assertHeader('Retry-After', 120);
    }

    public function test_excluded_path_bypasses_maintenance(): void
    {
        config(['maintenance.except' => ['api/health', 'webhook/*']]);

        $this->app['router']->get('/api/health', fn () => 'healthy')
            ->middleware(CheckMaintenanceMode::class);
        $this->app['router']->get('/webhook/stripe', fn () => 'ok')
            ->middleware(CheckMaintenanceMode::class);

        $this->manager->enable();

        $this->get('/api/health')->assertOk()->assertSee('healthy');
        $this->get('/webhook/stripe')->assertOk()->assertSee('ok');
        $this->get('/test')->assertStatus(503);
    }

    public function test_cached_ip_check_works(): void
    {
        config(['maintenance.cache.enabled' => true, 'maintenance.cache.ttl' => 60]);

        $this->manager->enable();
        $this->manager->addIp('127.0.0.1');

        // First request — caches the IP list
        $this->get('/test')->assertOk();

        // Second request — should use cache
        $this->get('/test')->assertOk();
    }
}
