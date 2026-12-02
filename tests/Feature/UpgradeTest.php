<?php

namespace Axvi\Maintenance\Tests\Feature;

use Axvi\Maintenance\MaintenanceManager;
use Axvi\Maintenance\Models\MaintenanceToken;
use Axvi\Maintenance\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UpgradeTest extends TestCase
{
    public function test_upgrading_from_1_x_hashes_stored_tokens(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_02_000004_hash_maintenance_tokens.php';

        // Back to the 1.x table, with a token stored as it was.
        $migration->down();
        $this->assertTrue(Schema::hasColumn('maintenance_tokens', 'token'));
        DB::table('maintenance_tokens')->insert(['name' => 'deploy', 'token' => 'old-secret']);

        $migration->up();

        $this->assertFalse(Schema::hasColumn('maintenance_tokens', 'token'));
        $token = MaintenanceToken::findByToken('old-secret');
        $this->assertNotNull($token);
        $this->assertSame('deploy', $token->name);
        $this->assertSame('deploy', app(MaintenanceManager::class)->tokenName('old-secret'));
    }
}
