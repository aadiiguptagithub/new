<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table): void {
            // When new leads were last looked for, and what that check remembers (see MetaSyncState).
            $table->dateTime('synced_at')->nullable()->after('last_received_at');
            $table->json('sync_state')->nullable()->after('synced_at');
            $table->index(['provider', 'status', 'synced_at'], 'integration_conn_sync_idx');
        });
    }

    public function down(): void
    {
        Schema::table('integration_connections', function (Blueprint $table): void {
            $table->dropIndex('integration_conn_sync_idx');
            $table->dropColumn(['synced_at', 'sync_state']);
        });
    }
};
