<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boq_templates', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->string('property_type', 100)->nullable();
            $table->string('publication_status', 16)->default('published');
        });
    }

    public function down(): void
    {
        Schema::table('boq_templates', function (Blueprint $table) {
            $table->dropColumn(['description', 'property_type', 'publication_status']);
        });
    }
};
