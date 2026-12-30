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
        foreach (['clients', 'projects'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('address', 320)->nullable();
                $table->string('city', 80)->nullable();
                $table->unsignedInteger('revision')->default(1);
            });
        }
        Schema::table('projects', fn (Blueprint $table) => $table->string('project_type', 80)->nullable());
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('project_type'));
        foreach (['clients', 'projects'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['address', 'city', 'revision']));
        }
    }
};
