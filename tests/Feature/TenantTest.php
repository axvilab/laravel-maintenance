<?php

namespace Axvi\Maintenance\Tests\Feature;

use Axvi\Maintenance\Events\MaintenanceModeDisabled;
use Axvi\Maintenance\Events\MaintenanceModeEnabled;
use Axvi\Maintenance\Facades\Maintenance;
use Axvi\Maintenance\Models\MaintenanceTenant;
use Axvi\Maintenance\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class TenantTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        // A store that really serializes, as strict as in a new Laravel 13 application
        $this->path = sys_get_temp_dir().'/laravel-maintenance-'.uniqid();
        config([
            'cache.default' => 'file',
            'cache.stores.file' => ['driver' => 'file', 'path' => $this->path],
            'cache.serializable_classes' => false,
        ]);
        Cache::purge('file');

        Maintenance::resolveTenantUsing(fn () => request()->route('tenant'));
        Route::get('/central', fn () => 'ok');
        Route::get('/t/{tenant}/page', fn () => 'ok')->middleware('maintenance.tenant');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);

        parent::tearDown();
    }

    public function test_only_the_tenant_that_is_down_gets_the_503(): void
    {
        $this->get('/t/acme/page')->assertOk();

        Maintenance::forTenant('acme')->enable(['message' => 'Moving your data', 'retry_after' => 120, 'refresh' => 30]);

        foreach (range(1, 2) as $request) {
            $this->get('/t/acme/page')->assertStatus(503)
                ->assertHeader('Retry-After', 120)->assertHeader('Refresh', 30)->assertSee('Moving your data');
            $this->get('/t/globex/page')->assertOk();
            $this->get('/central')->assertOk();
        }
        $this->getJson('/t/acme/page')->assertStatus(503)->assertJson(['message' => 'Moving your data']);
        $this->assertTrue(Maintenance::forTenant('acme')->isDown());
        $this->assertFalse(Maintenance::forTenant('globex')->isDown());
        $this->assertFalse(Maintenance::isDown());

        Maintenance::forTenant('acme')->disable();
        $this->get('/t/acme/page')->assertOk();
    }

    public function test_numbers_are_tenants_too(): void
    {
        Maintenance::forTenant(7)->enable();

        $this->get('/t/7/page')->assertStatus(503);
        $this->get('/t/70/page')->assertOk();
    }

    public function test_the_whole_application_takes_every_tenant_down(): void
    {
        Maintenance::forTenant('acme')->enable(['message' => 'Only acme']);
        Maintenance::enable(['message' => 'Everything']);

        $this->get('/t/globex/page')->assertStatus(503)->assertSee('Everything');
        $this->get('/t/acme/page')->assertStatus(503)->assertSee('Everything');

        Maintenance::disable();
        $this->get('/t/globex/page')->assertOk();
        $this->get('/t/acme/page')->assertStatus(503)->assertSee('Only acme');
    }

    public function test_a_tenant_comes_back_when_its_time_ends(): void
    {
        Event::fake([MaintenanceModeDisabled::class]);
        Maintenance::forTenant('acme')->enable(['ends_at' => now()->addHour()]);
        $this->get('/t/acme/page')->assertStatus(503);

        // Longer than the cache lives, and within it
        config(['maintenance.cache.ttl' => 86400]);
        Maintenance::flushCache();
        $this->get('/t/acme/page')->assertStatus(503);
        Carbon::setTestNow(now()->addHours(2));

        $this->get('/t/acme/page')->assertOk();
        $this->get('/t/acme/page')->assertOk();
        $this->assertSame(0, MaintenanceTenant::count());
        Event::assertDispatchedTimes(MaintenanceModeDisabled::class, 1);
    }

    public function test_an_old_cached_end_does_not_stop_a_new_maintenance(): void
    {
        config(['maintenance.cache.ttl' => 86400]);
        Maintenance::forTenant('acme')->enable(['ends_at' => now()->addHour()]);
        $this->get('/t/acme/page')->assertStatus(503);

        // Started again by another server, whose cache is not this one
        MaintenanceTenant::where('tenant', 'acme')->update(['ends_at' => now()->addHours(5)]);
        Carbon::setTestNow(now()->addHours(2));
        $this->get('/t/acme/page');

        $this->get('/t/acme/page')->assertStatus(503);
    }

    public function test_the_applications_bypasses_open_a_tenant(): void
    {
        Maintenance::addToken('team', 'secret');
        $this->get('/maintenance/secret')->assertNotFound();

        Maintenance::forTenant('acme')->enable();

        $this->get('/t/acme/page', ['X-Maintenance-Token' => 'secret'])->assertOk();
        $this->get('/t/acme/page', ['X-Maintenance-Token' => 'wrong'])->assertStatus(503);
        $this->get('/maintenance/wrong')->assertNotFound();
        $cookie = $this->get('/maintenance/secret')->assertRedirect('/')->getCookie('laravel_maintenance', false);
        $this->withUnencryptedCookie('laravel_maintenance', $cookie->getValue())->get('/t/acme/page')->assertOk();

        Maintenance::addIp('10.0.0.1');
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->get('/t/acme/page')->assertOk();
    }

    public function test_excluded_paths_stay_open(): void
    {
        config(['maintenance.except' => ['t/*/page']]);
        Maintenance::forTenant('acme')->enable();

        $this->get('/t/acme/page')->assertOk();
    }

    public function test_requests_pass_when_the_tenant_is_unknown_or_cannot_be_told(): void
    {
        Maintenance::forTenant('acme')->enable();

        Maintenance::resolveTenantUsing(fn () => null);
        $this->get('/t/acme/page')->assertOk();

        Maintenance::resolveTenantUsing(fn () => throw new RuntimeException('no tenancy'));
        $this->get('/t/acme/page')->assertOk();
    }

    public function test_an_application_without_the_new_table_works_as_before(): void
    {
        Schema::drop('maintenance_tenants');

        $this->get('/t/acme/page')->assertOk();
        Maintenance::addToken('team', 'secret');
        $this->get('/maintenance/secret')->assertNotFound();
        $this->artisan('maintenance:down', ['--message' => 'Deploying'])->assertSuccessful();
        $this->get('/central')->assertStatus(503)->assertSee('Deploying');
        $this->artisan('maintenance:status')->assertSuccessful();
        $this->artisan('maintenance:up')->assertSuccessful();
        $this->get('/central')->assertOk();
    }

    public function test_the_events_tell_the_tenant(): void
    {
        Event::fake([MaintenanceModeEnabled::class, MaintenanceModeDisabled::class]);

        Maintenance::forTenant('acme')->enable(['message' => 'Moving']);
        Maintenance::forTenant('acme')->disable();
        Maintenance::forTenant('acme')->disable();
        Maintenance::enable();
        Maintenance::disable();

        Event::assertDispatched(MaintenanceModeEnabled::class, fn ($event) => $event->tenant === 'acme' && $event->message === 'Moving');
        Event::assertDispatched(MaintenanceModeEnabled::class, fn ($event) => $event->tenant === null);
        Event::assertDispatchedTimes(MaintenanceModeDisabled::class, 2);
    }

    public function test_the_commands_take_a_tenant(): void
    {
        $this->artisan('maintenance:down', ['--tenant' => 'acme', '--message' => 'Moving', '--retry' => 90])->assertSuccessful();
        $this->get('/t/acme/page')->assertStatus(503)->assertHeader('Retry-After', 90);
        $this->get('/central')->assertOk();
        $this->artisan('maintenance:status')->expectsOutputToContain('acme')->assertSuccessful();

        $this->artisan('maintenance:up', ['--tenant' => 'acme'])->assertSuccessful();
        $this->get('/t/acme/page')->assertOk();
    }

    public function test_a_tenant_takes_no_ips_or_tokens_and_needs_a_name(): void
    {
        $this->artisan('maintenance:down', ['--tenant' => 'acme', '--secret' => 'x'])->assertFailed();
        $this->artisan('maintenance:down', ['--tenant' => 'acme', '--allow' => ['10.0.0.1']])->assertFailed();
        $this->artisan('maintenance:down', ['--tenant' => ''])->assertFailed();
        $this->artisan('maintenance:up', ['--tenant' => ''])->assertFailed();

        $this->assertSame(0, MaintenanceTenant::count());
        $this->assertFalse(Maintenance::isDown());
    }
}
