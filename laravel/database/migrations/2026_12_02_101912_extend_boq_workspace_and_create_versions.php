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
        Schema::table('boq_templates', function (Blueprint $table) {
            $table->unsignedBigInteger('budget_minor')->default(0);
            $table->unsignedBigInteger('additional_charge_minor')->default(0);
            $table->unsignedSmallInteger('charge_tax_bps')->default(0);
            $table->string('charge_label', 100)->default('Additional work');
        });
        Schema::table('boq_template_lines', function (Blueprint $table) {
            $table->boolean('included')->default(true);
        });
        Schema::create('boq_workspace_versions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('template_id');
            $table->unsignedInteger('scope_revision');
            $table->char('snapshot_hash', 64);
            $table->json('snapshot');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['tenant_id', 'template_id', 'scope_revision'], 'bwv_scope_revision_unique');
            $table->unique(['tenant_id', 'id'], 'bwv_tenant_id_unique');
            $table->foreign(['tenant_id', 'template_id'], 'bwv_scope_fk')->references(['tenant_id', 'id'])->on('boq_templates')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('boq_workspace_versions');
        Schema::table('boq_template_lines', fn (Blueprint $table) => $table->dropColumn('included'));
        Schema::table('boq_templates', fn (Blueprint $table) => $table->dropColumn(['budget_minor', 'additional_charge_minor', 'charge_tax_bps', 'charge_label']));
    }
};
