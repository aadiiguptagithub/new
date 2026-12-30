<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_forms', function (Blueprint $table): void {
            $table->boolean('questionnaire_for_leads')->default(true);
            $table->boolean('questionnaire_for_site_visits')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('lead_forms', fn (Blueprint $table) => $table->dropColumn(['questionnaire_for_leads', 'questionnaire_for_site_visits']));
    }
};
