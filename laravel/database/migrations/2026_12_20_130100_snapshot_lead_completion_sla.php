<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->string('completion_assignee_name', 255)->nullable();
            $table->string('completion_rule_name', 255)->nullable();
            $table->unsignedInteger('completion_sla_minutes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropColumn(['completion_assignee_name', 'completion_rule_name', 'completion_sla_minutes']);
        });
    }
};
