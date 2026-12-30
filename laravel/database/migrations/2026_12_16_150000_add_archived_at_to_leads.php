<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            if (! Schema::hasColumn('leads', 'archived_at')) {
                $table->timestamp('archived_at')->nullable();
            }
            $table->index(['tenant_id', 'archived_at', 'id'], 'leads_tenant_archived_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropIndex('leads_tenant_archived_id_idx');
            if (Schema::hasColumn('leads', 'archived_at')) {
                $table->dropColumn('archived_at');
            }
        });
    }
};
