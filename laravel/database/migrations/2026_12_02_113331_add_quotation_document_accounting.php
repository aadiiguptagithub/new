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
        Schema::table('boq_quotation_deliveries', function (Blueprint $table) {
            $table->unsignedBigInteger('pdf_bytes')->default(0);
            $table->timestamp('pruned_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->index(['pruned_at', 'created_at', 'id'], 'quotation_retention_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('boq_quotation_deliveries', function (Blueprint $table) {
            $table->dropIndex('quotation_retention_lookup');
            $table->dropColumn(['pdf_bytes', 'pruned_at', 'dispatched_at']);
        });
    }
};
