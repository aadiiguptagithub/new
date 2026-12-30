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
        Schema::table('boq_quotations', fn (Blueprint $table) => $table->unique(['tenant_id', 'lead_id', 'id'], 'bq_conversion_owner_unique'));
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('email', 254)->nullable();
            $table->string('phone', 24)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'clients_tenant_id_unique');
            $table->index(['tenant_id', 'name', 'id'], 'clients_name_index');
        });
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('quotation_id');
            $table->string('name', 120);
            $table->string('status', 16)->default('confirmed');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'projects_tenant_id_unique');
            $table->unique(['tenant_id', 'lead_id'], 'projects_one_lead_unique');
            $table->unique(['tenant_id', 'quotation_id'], 'projects_one_quote_unique');
            $table->unique(['tenant_id', 'lead_id', 'client_id', 'quotation_id', 'id'], 'projects_conversion_owner_unique');
            $table->foreign(['tenant_id', 'client_id'], 'projects_client_fk')->references(['tenant_id', 'id'])->on('clients')->restrictOnDelete();
            $table->foreign(['tenant_id', 'lead_id', 'quotation_id'], 'projects_quote_fk')->references(['tenant_id', 'lead_id', 'id'])->on('boq_quotations')->restrictOnDelete();
            $table->index(['tenant_id', 'client_id', 'id'], 'projects_client_index');
        });
        Schema::create('lead_conversions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('quotation_id');
            $table->unsignedBigInteger('project_id');
            $table->char('payload_hash', 64);
            $table->char('quotation_hash', 64);
            $table->json('lead_snapshot');
            $table->json('response');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['tenant_id', 'lead_id'], 'conversion_one_lead_unique');
            $table->unique(['tenant_id', 'project_id'], 'conversion_one_project_unique');
            $table->foreign(['tenant_id', 'lead_id', 'client_id', 'quotation_id', 'project_id'], 'conversion_project_fk')
                ->references(['tenant_id', 'lead_id', 'client_id', 'quotation_id', 'id'])->on('projects')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_conversions');
        Schema::dropIfExists('projects');
        Schema::dropIfExists('clients');
        $hasLeadIdx = collect(Schema::getIndexes('boq_quotations'))
            ->contains(fn (array $idx) => ($idx['name'] ?? '') !== 'bq_conversion_owner_unique'
                && array_slice($idx['columns'] ?? [], 0, 2) === ['tenant_id', 'lead_id']);
        if (! $hasLeadIdx) {
            Schema::table('boq_quotations', fn (Blueprint $table) => $table->index(['tenant_id', 'lead_id'], 'boq_quotations_tenant_id_lead_id_foreign'));
        }
        Schema::table('boq_quotations', fn (Blueprint $table) => $table->dropUnique('bq_conversion_owner_unique'));
    }
};
