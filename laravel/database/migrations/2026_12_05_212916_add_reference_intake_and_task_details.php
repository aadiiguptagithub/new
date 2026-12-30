<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->json('intake')->nullable();
        });

        Schema::table('lead_tasks', function (Blueprint $table): void {
            $table->string('title', 150)->nullable();
            $table->string('task_type', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lead_tasks', fn (Blueprint $table) => $table->dropColumn(['title', 'task_type']));
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('intake'));
    }
};
