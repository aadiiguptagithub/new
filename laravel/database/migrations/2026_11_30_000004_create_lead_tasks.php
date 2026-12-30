<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_activity', function (Blueprint $table) {
            $table->char('request_key', 64)->nullable();
            $table->char('request_fingerprint', 64)->nullable();
            $table->unique(['tenant_id', 'request_key'], 'lead_activity_request_key');
        });
        Schema::create('lead_tasks', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('assignee_id');
            $table->foreign(['tenant_id', 'lead_id'], 'tasks_owned_lead_fk')->references(['tenant_id', 'id'])->on('leads')->restrictOnDelete();
            $table->foreign(['tenant_id', 'assignee_id'], 'tasks_owned_assignee_fk')->references(['tenant_id', 'id'])->on('memberships')->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('state', 12)->default('open');
            $table->dateTime('starts_at');
            $table->string('location', 255)->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->char('request_key', 64);
            $table->char('request_fingerprint', 64);
            $table->timestamps();
            $table->unique(['tenant_id', 'request_key']);
            $table->index(['tenant_id', 'kind', 'state', 'starts_at', 'id'], 'lead_tasks_schedule_index');
            $table->index(['tenant_id', 'lead_id', 'starts_at', 'id'], 'lead_tasks_lead_index');
            $table->index(['tenant_id', 'assignee_id', 'state', 'starts_at'], 'lead_tasks_assignee_index');
        });
        DB::statement("ALTER TABLE lead_tasks ADD CONSTRAINT lead_tasks_state_check CHECK (kind IN ('follow_up','site_visit') AND ((state = 'open' AND finished_at IS NULL) OR (state IN ('complete','cancelled') AND finished_at IS NOT NULL)) AND ((kind = 'follow_up' AND location IS NULL) OR (kind = 'site_visit' AND location IS NOT NULL)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_tasks');
        Schema::table('lead_activity', function (Blueprint $table) {
            $table->dropUnique('lead_activity_request_key');
            $table->dropColumn(['request_key', 'request_fingerprint']);
        });
    }
};
