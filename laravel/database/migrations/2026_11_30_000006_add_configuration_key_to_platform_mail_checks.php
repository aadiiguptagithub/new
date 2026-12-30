<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_mail_checks', function (Blueprint $table) {
            $table->char('configuration_key', 64)->nullable();
            $table->index(['configuration_key', 'status'], 'platform_mail_check_configuration_status');
        });
    }

    public function down(): void
    {
        Schema::table('platform_mail_checks', function (Blueprint $table) {
            $table->dropIndex('platform_mail_check_configuration_status');
            $table->dropColumn('configuration_key');
        });
    }
};
