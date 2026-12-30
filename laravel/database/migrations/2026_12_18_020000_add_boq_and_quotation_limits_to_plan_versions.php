<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_versions', function (Blueprint $table): void {
            $table->unsignedInteger('boq_limit')->default(0)->after('project_limit');
            $table->unsignedInteger('quotation_limit')->default(0)->after('boq_limit');
        });
    }

    public function down(): void
    {
        Schema::table('plan_versions', function (Blueprint $table): void {
            $table->dropColumn(['boq_limit', 'quotation_limit']);
        });
    }
};
