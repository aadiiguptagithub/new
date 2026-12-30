<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plan_versions') && Schema::hasColumns('plan_versions', ['meta_integration', 'google_integration'])) {
            DB::table('plan_versions')
                ->where('meta_integration', 1)
                ->where('google_integration', 0)
                ->update(['google_integration' => 1]);
        }
    }

    public function down(): void
    {
        // One-way data backfill; no destructive rollback.
    }
};
