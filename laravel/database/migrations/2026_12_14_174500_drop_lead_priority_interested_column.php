<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['leads_tenant_priority_callback_id_idx', 'leads_priority_index'] as $idx) {
            if ($this->hasIndex('leads', $idx)) {
                Schema::table('leads', function (Blueprint $table) use ($idx): void {
                    $table->dropIndex($idx);
                });
            }
        }

        if (Schema::hasColumn('leads', 'interested')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->dropColumn('interested');
            });
        }

        if (! $this->hasIndex('leads', 'leads_tenant_callback_id_idx')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->index(['tenant_id', 'callback_at', 'id'], 'leads_tenant_callback_id_idx');
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('leads', 'leads_tenant_callback_id_idx')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->dropIndex('leads_tenant_callback_id_idx');
            });
        }

        if (! Schema::hasColumn('leads', 'interested')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->boolean('interested')->default(false)->after('form_id');
            });
        }

        if (! $this->hasIndex('leads', 'leads_priority_index')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->index(['tenant_id', 'interested', 'callback_at', 'id'], 'leads_priority_index');
            });
        }

        if (! $this->hasIndex('leads', 'leads_tenant_priority_callback_id_idx')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->index(['tenant_id', 'interested', 'callback_at', 'id'], 'leads_tenant_priority_callback_id_idx');
            });
        }
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $indexName)
            ->exists();
    }
};
