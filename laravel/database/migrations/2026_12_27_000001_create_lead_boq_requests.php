<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A BOQ request is the lead's handler asking the BOQ team to start work, with how the client
     * confirmed. One lead keeps its whole history here: a cancelled request stays, with its reason.
     */
    public function up(): void
    {
        if (Schema::hasTable('lead_boq_requests')) {
            return;
        }
        Schema::create('lead_boq_requests', function (Blueprint $table): void {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('lead_id');
            $table->foreign(['tenant_id', 'lead_id'], 'boq_requests_owned_lead_fk')->references(['tenant_id', 'id'])->on('leads')->cascadeOnDelete();
            // The approved site visit the request rests on; empty when the client confirmed without one.
            $table->foreignId('task_id')->nullable()->constrained('lead_tasks')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('confirmed_via', 16);
            $table->string('source', 16);
            $table->text('remark')->nullable();
            $table->string('state', 12)->default('open');
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'lead_id', 'id'], 'boq_requests_lead_index');
            $table->index(['tenant_id', 'state', 'id'], 'boq_requests_state_index');
        });
        DB::statement("ALTER TABLE lead_boq_requests ADD CONSTRAINT lead_boq_requests_state_check CHECK (
            confirmed_via IN ('site_visit', 'call', 'whatsapp') AND source IN ('lead_page', 'call')
            AND ((state = 'open' AND cancelled_at IS NULL) OR (state = 'cancelled' AND cancelled_at IS NOT NULL AND cancel_reason IS NOT NULL))
        )");
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_boq_requests');
    }
};
