<?php

namespace Axvi\Maintenance\Tests\Feature;

use Axvi\Maintenance\Facades\Maintenance;
use Axvi\Maintenance\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Against a store that really serializes: the array store of the other tests keeps objects as they are.
 */
class CacheTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/laravel-maintenance-'.uniqid();
        config(['cache.default' => 'file', 'cache.stores.file' => ['driver' => 'file', 'path' => $this->path]]);
        Route::get('/page', fn () => 'ok');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);

        parent::tearDown();
    }

    /**
     * @return array<string, array{?bool}>
     */
    public static function serializableClasses(): array
    {
        return ['any class' => [null], 'none, as in a new Laravel 13 application' => [false]];
    }

    #[DataProvider('serializableClasses')]
    public function test_the_state_survives_the_cache(?bool $classes): void
    {
        config(['cache.serializable_classes' => $classes]);
        Cache::purge('file');

        $this->get('/page')->assertOk();
        $this->get('/page')->assertOk();

        Maintenance::enable(['message' => 'Back soon', 'retry_after' => 120, 'ends_at' => now()->addHour()]);
        Maintenance::addIp('10.0.0.1');
        Maintenance::addToken('team', 'secret');

        foreach (range(1, 3) as $request) {
            $this->get('/page')->assertStatus(503)->assertHeader('Retry-After', 120)->assertSee('Back soon');
        }
        foreach (range(1, 2) as $request) {
            $this->get('/page', ['X-Maintenance-Token' => 'secret'])->assertOk();
            $this->get('/page', ['X-Maintenance-Token' => 'wrong'])->assertStatus(503);
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->get('/page')->assertOk();
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        }

        Carbon::setTestNow(now()->addHours(2));
        $this->get('/page')->assertOk();
        $this->assertFalse(Maintenance::setting()->is_active);
    }
}
