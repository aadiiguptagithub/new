<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calls of a month (dashboard) and the newest events (the bell on every page) are read by kind and time.
 * Without this index both read the whole activity of the studio.
 */
return new class extends Migration
{
    private const INDEX = 'la_tenant_kind_created_idx';

    public function up(): void
    {
        if (! Schema::hasIndex('lead_activity', self::INDEX)) {
            Schema::table('lead_activity', fn (Blueprint $table) => $table->index(['tenant_id', 'kind', 'created_at', 'user_id'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('lead_activity', self::INDEX)) {
            Schema::table('lead_activity', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
