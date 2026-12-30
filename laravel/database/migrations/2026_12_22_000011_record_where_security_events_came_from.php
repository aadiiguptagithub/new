<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A failed sign-in is only useful to investigate when it says where it came from. */
    public function up(): void
    {
        Schema::table('security_events', function (Blueprint $table): void {
            if (! Schema::hasColumn('security_events', 'ip')) {
                $table->string('ip', 45)->nullable()->after('action');
            }
            if (! Schema::hasColumn('security_events', 'user_agent')) {
                $table->string('user_agent', 255)->nullable()->after('ip');
            }
        });
        if (! collect(Schema::getIndexes('security_events'))->contains(fn (array $index): bool => $index['name'] === 'security_events_action_created_idx')) {
            Schema::table('security_events', fn (Blueprint $table) => $table->index(['action', 'created_at', 'id'], 'security_events_action_created_idx'));
        }
    }

    public function down(): void
    {
        if (collect(Schema::getIndexes('security_events'))->contains(fn (array $index): bool => $index['name'] === 'security_events_action_created_idx')) {
            Schema::table('security_events', fn (Blueprint $table) => $table->dropIndex('security_events_action_created_idx'));
        }
        foreach (['user_agent', 'ip'] as $column) {
            if (Schema::hasColumn('security_events', $column)) {
                Schema::table('security_events', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
