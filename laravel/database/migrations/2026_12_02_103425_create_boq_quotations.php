<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('boq_workspace_versions', fn (Blueprint $table) => $table->unique(['tenant_id', 'template_id', 'id'], 'bwv_quotation_owner_unique'));
        Schema::create('boq_quotation_sequences', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number')->default(0);
            $table->primary(['tenant_id', 'year']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
        });
        Schema::create('boq_quotations', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('template_id');
            $table->unsignedBigInteger('workspace_version_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('previous_id')->nullable();
            $table->string('number', 32);
            $table->unsignedInteger('edition')->default(1);
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('source_revision');
            $table->enum('status', ['draft', 'send_queued', 'sent', 'accepted', 'rejected', 'superseded'])->default('draft');
            $table->boolean('is_final')->default(false);
            $table->unsignedBigInteger('final_lead_id')->nullable()->storedAs('case when is_final = 1 then lead_id else null end');
            $table->char('snapshot_hash', 64);
            $table->json('snapshot');
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'bq_tenant_id_unique');
            $table->unique(['tenant_id', 'number'], 'bq_number_unique');
            $table->unique(['tenant_id', 'final_lead_id'], 'bq_one_final_lead_unique');
            $table->foreign(['tenant_id', 'template_id', 'workspace_version_id'], 'bq_version_fk')->references(['tenant_id', 'template_id', 'id'])->on('boq_workspace_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'lead_id'], 'bq_lead_fk')->references(['tenant_id', 'id'])->on('leads')->restrictOnDelete();
            $table->foreign(['tenant_id', 'previous_id'], 'bq_previous_fk')->references(['tenant_id', 'id'])->on('boq_quotations')->restrictOnDelete();
            $table->index(['tenant_id', 'status', 'id'], 'bq_directory_idx');
        });
        Schema::create('boq_quotation_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('quotation_id');
            $table->string('kind', 32);
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('details');
            $table->timestamp('created_at');
            $table->foreign(['tenant_id', 'quotation_id'], 'bqe_quotation_fk')->references(['tenant_id', 'id'])->on('boq_quotations')->restrictOnDelete();
            $table->index(['tenant_id', 'quotation_id', 'id'], 'bqe_history_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('boq_quotation_events');
        Schema::dropIfExists('boq_quotations');
        Schema::dropIfExists('boq_quotation_sequences');
        Schema::table('boq_workspace_versions', fn (Blueprint $table) => $table->dropUnique('bwv_quotation_owner_unique'));
    }
};
