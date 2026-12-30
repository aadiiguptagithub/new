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
            $table->string('job_key', 64)->nullable();
        });
        Schema::table('jobs', function (Blueprint $table) {
            $table->string('quotation_delivery_key', 64)->nullable()->storedAs("CASE WHEN JSON_VALID(payload) THEN JSON_UNQUOTE(JSON_EXTRACT(payload, '$.quotation_delivery_key')) ELSE NULL END");
            $table->unique('quotation_delivery_key', 'quotation_job_once');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('jobs', function (Blueprint $table) {
            $table->dropUnique('quotation_job_once');
            $table->dropColumn('quotation_delivery_key');
        });
        Schema::table('boq_quotation_deliveries', function (Blueprint $table) {
            $table->dropColumn('job_key');
        });
    }
};
