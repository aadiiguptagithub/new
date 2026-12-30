<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boq_template_lines', function (Blueprint $table) {
            $table->json('details')->nullable();
            $table->timestamp('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boq_template_lines', fn (Blueprint $table) => $table->dropColumn(['details', 'archived_at']));
    }
};
