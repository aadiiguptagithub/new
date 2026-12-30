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
        Schema::table('boq_template_lines', function (Blueprint $table) {
            $table->unique(['tenant_id', 'template_id', 'id'], 'btl_calculation_owner_unique');
            $table->unsignedBigInteger('current_calculation_id')->nullable();
        });
        Schema::create('boq_line_calculations', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('template_id');
            $table->unsignedBigInteger('line_id');
            $table->unsignedBigInteger('catalogue_version_id');
            $table->unsignedInteger('version');
            $table->unsignedInteger('scope_revision');
            $table->char('request_hash', 64);
            $table->char('payload_hash', 64);
            $table->json('inputs');
            $table->json('result');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['tenant_id', 'line_id', 'version'], 'blc_line_version_unique');
            $table->unique(['tenant_id', 'request_hash'], 'blc_request_unique');
            $table->unique(['tenant_id', 'template_id', 'line_id', 'id'], 'blc_owner_unique');
            $table->foreign(['tenant_id', 'template_id', 'line_id'], 'blc_line_fk')->references(['tenant_id', 'template_id', 'id'])->on('boq_template_lines')->restrictOnDelete();
            $table->foreign(['tenant_id', 'catalogue_version_id'], 'blc_rate_fk')->references(['tenant_id', 'id'])->on('boq_catalogue_item_versions')->restrictOnDelete();
            $table->index(['tenant_id', 'template_id', 'line_id', 'version'], 'blc_history_idx');
        });
        Schema::table('boq_template_lines', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'template_id', 'id', 'current_calculation_id'], 'btl_current_calculation_fk')
                ->references(['tenant_id', 'template_id', 'line_id', 'id'])->on('boq_line_calculations')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('boq_template_lines', fn (Blueprint $table) => $table->dropForeign('btl_current_calculation_fk'));
        Schema::dropIfExists('boq_line_calculations');
        Schema::table('boq_template_lines', function (Blueprint $table) {
            $table->dropColumn('current_calculation_id');
            $table->dropUnique('btl_calculation_owner_unique');
        });
    }
};
