<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('business_type', 40)->nullable();
            $table->string('business_address', 500)->nullable();
            $table->char('gstin', 15)->nullable();
            $table->string('registration_reference', 100)->nullable();
            $table->text('onboarding_notes')->nullable();
        });
        Schema::table('company_documents', function (Blueprint $table) {
            $table->string('onboarding_type', 32)->nullable();
            $table->unique(['tenant_id', 'onboarding_type'], 'company_onboarding_document_unique');
        });
    }

    public function down(): void
    {
        Schema::table('company_documents', function (Blueprint $table) {
            $table->dropUnique('company_onboarding_document_unique');
            $table->dropColumn('onboarding_type');
        });
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(['business_type', 'business_address', 'gstin', 'registration_reference', 'onboarding_notes']));
    }
};
