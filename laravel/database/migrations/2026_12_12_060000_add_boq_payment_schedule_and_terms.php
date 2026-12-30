<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boq_templates', function (Blueprint $table): void {
            $table->json('payment_schedule')->nullable();
            $table->text('terms_conditions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boq_templates', function (Blueprint $table): void {
            $table->dropColumn(['payment_schedule', 'terms_conditions']);
        });
    }
};
