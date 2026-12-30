<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boq_quotations', function (Blueprint $table) {
            $table->string('template', 24)->default('editorial')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('boq_quotations', function (Blueprint $table) {
            $table->dropColumn('template');
        });
    }
};
