<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->string('url_reference', 20)->nullable();
            $table->unique(['tenant_id', 'url_reference']);
        });
        DB::table('leads')->whereNull('url_reference')->update(['url_reference' => DB::raw("CONCAT('enquiry-', LOWER(RIGHT(public_id, 12)))")]);
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'url_reference']);
            $table->dropColumn('url_reference');
        });
    }
};
