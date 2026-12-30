<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->timestamp('boq_transferred_at')->nullable();
            $table->index(['tenant_id', 'archived_at', 'boq_transferred_at', 'id'], 'leads_boq_queue_index');
        });

        DB::table('leads')->whereExists(function ($scopes): void {
            $scopes->selectRaw('1')->from('boq_templates')
                ->whereColumn('boq_templates.tenant_id', 'leads.tenant_id')
                ->whereColumn('boq_templates.lead_id', 'leads.id')
                ->where('boq_templates.kind', 'scope');
        })->update(['boq_transferred_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropIndex('leads_boq_queue_index');
            $table->dropColumn('boq_transferred_at');
        });
    }
};
