<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The path of a visitor between Start and Final Submit: one row each time their phone reports
     * where it is. Rows go with their visit, and are removed after 30 days.
     */
    public function up(): void
    {
        if (Schema::hasTable('site_visit_locations')) {
            return;
        }
        Schema::create('site_visit_locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('task_id');
            $table->foreign(['tenant_id', 'task_id'], 'visit_locations_owned_task_fk')->references(['tenant_id', 'id'])->on('lead_tasks')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('memberships')->nullOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->unsignedInteger('accuracy_m')->nullable();
            // start, reach and submit are the three steps of the visit; track is the phone reporting in between.
            $table->string('source', 12);
            $table->timestamp('recorded_at');
            $table->index(['tenant_id', 'task_id', 'id'], 'visit_locations_task_index');
            // "Is this member on a visit right now?" is asked on every page they open.
            $table->index(['tenant_id', 'member_id', 'id'], 'visit_locations_member_index');
            $table->index('recorded_at', 'visit_locations_age_index');
        });
        DB::statement("ALTER TABLE site_visit_locations ADD CONSTRAINT site_visit_locations_point_check CHECK (
            lat BETWEEN -90 AND 90 AND lng BETWEEN -180 AND 180 AND source IN ('start', 'reach', 'submit', 'checkin', 'track')
        )");
    }

    public function down(): void
    {
        Schema::dropIfExists('site_visit_locations');
    }
};
