<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tenants that are down on their own. The application's own state stays in maintenance_settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection($this->getConnection())->create($this->table(), function (Blueprint $table) {
            $table->id();
            $table->string('tenant')->unique();
            $table->text('message')->nullable();
            $table->unsignedSmallInteger('retry_after')->default(60);
            $table->unsignedSmallInteger('refresh')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists($this->table());
    }

    public function getConnection(): ?string
    {
        return config('maintenance.connection');
    }

    private function table(): string
    {
        return config('maintenance.tables.tenants', 'maintenance_tenants');
    }
};
