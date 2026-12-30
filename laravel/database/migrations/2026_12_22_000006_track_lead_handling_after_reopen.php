<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When a closed lead is reopened, the handling clock restarts here and earlier time is kept. */
    public function up(): void
    {
        if (! Schema::hasColumn('leads', 'handling_resumed_at')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->dateTime('handling_resumed_at')->nullable()->after('handling_seconds');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('leads', 'handling_resumed_at')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->dropColumn('handling_resumed_at');
            });
        }
    }
};
