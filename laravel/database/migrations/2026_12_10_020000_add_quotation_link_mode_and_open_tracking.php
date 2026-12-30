<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE boq_quotation_deliveries MODIFY COLUMN mode ENUM('pdf', 'email', 'link') NOT NULL");
        }

        Schema::table('boq_quotation_deliveries', function (Blueprint $table) {
            $table->unsignedInteger('open_count')->default(0)->after('revoked_at');
            $table->timestamp('last_opened_at')->nullable()->after('open_count');
        });
    }

    public function down(): void
    {
        Schema::table('boq_quotation_deliveries', function (Blueprint $table) {
            $table->dropColumn(['open_count', 'last_opened_at']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE boq_quotation_deliveries MODIFY COLUMN mode ENUM('pdf', 'email') NOT NULL");
        }
    }
};
