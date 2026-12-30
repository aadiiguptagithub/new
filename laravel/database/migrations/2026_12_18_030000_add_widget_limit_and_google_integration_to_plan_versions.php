<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_versions', function (Blueprint $table): void {
            $table->unsignedInteger('widget_limit')->default(0)->after('quotation_limit');
            $table->boolean('google_integration')->default(false)->after('meta_integration');
        });
    }

    public function down(): void
    {
        Schema::table('plan_versions', function (Blueprint $table): void {
            $table->dropColumn(['widget_limit', 'google_integration']);
        });
    }
};
