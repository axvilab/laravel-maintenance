<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Since 2.0 bypass tokens are stored as SHA-256 hashes: rename the column and hash the tokens
 * that 1.x stored as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('maintenance.tables.tokens', 'maintenance_tokens');

        Schema::connection($this->getConnection())->table($table, function (Blueprint $table) {
            $table->renameColumn('token', 'token_hash');
        });

        $db = DB::connection($this->getConnection());
        foreach ($db->table($table)->get(['id', 'token_hash']) as $row) {
            $db->table($table)
                ->where('id', $row->id)
                ->update(['token_hash' => hash('sha256', $row->token_hash)]);
        }
    }

    /**
     * Rename the column back. The hashes can't be turned back into tokens, so the tokens are
     * deleted: add them again after rolling back.
     */
    public function down(): void
    {
        $table = config('maintenance.tables.tokens', 'maintenance_tokens');

        if (! Schema::connection($this->getConnection())->hasTable($table)) {
            return;
        }

        DB::connection($this->getConnection())->table($table)->delete();

        Schema::connection($this->getConnection())->table($table, function (Blueprint $table) {
            $table->renameColumn('token_hash', 'token');
        });
    }

    public function getConnection(): ?string
    {
        return config('maintenance.connection');
    }
};
