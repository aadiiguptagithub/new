<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Studio-defined site visit statuses (e.g. "Measurement done", "Client not available").
     * Each one counts as scheduled, completed or cancelled, so reports and reminders keep working.
     */
    public function up(): void
    {
        if (! Schema::hasTable('site_visit_statuses')) {
            Schema::create('site_visit_statuses', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->string('name', 64);
                $table->string('counts_as', 12);
                $table->unsignedSmallInteger('position');
                $table->unique(['tenant_id', 'name']);
                $table->unique(['tenant_id', 'id']);
            });
            DB::statement("ALTER TABLE site_visit_statuses ADD CONSTRAINT site_visit_statuses_counts_as_check CHECK (counts_as IN ('open', 'complete', 'cancelled'))");
        }

        if (! Schema::hasColumn('lead_tasks', 'visit_status_id')) {
            Schema::table('lead_tasks', function (Blueprint $table): void {
                $table->unsignedBigInteger('visit_status_id')->nullable()->after('state');
                $table->foreign(['tenant_id', 'visit_status_id'], 'tasks_owned_visit_status_fk')
                    ->references(['tenant_id', 'id'])->on('site_visit_statuses')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('lead_tasks', 'visit_status_id')) {
            Schema::table('lead_tasks', function (Blueprint $table): void {
                $table->dropForeign('tasks_owned_visit_status_fk');
                $table->dropColumn('visit_status_id');
            });
        }
        Schema::dropIfExists('site_visit_statuses');
    }
};
