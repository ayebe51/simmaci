<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Enforce uniqueness for valid 16-digit NUPTK on active teacher rows without locking writes.
        DB::statement("
            CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS teachers_nuptk_unique
            ON teachers (nuptk)
            WHERE nuptk IS NOT NULL
              AND nuptk ~ '^[0-9]{16}$'
              AND deleted_at IS NULL
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS teachers_nuptk_unique');
    }
};
