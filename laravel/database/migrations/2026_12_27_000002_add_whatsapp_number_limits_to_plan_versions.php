<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How many WhatsApp numbers a plan allows. 0 means that the standard maximum of config('whatsapp.max_numbers') applies. */
    public function up(): void
    {
        Schema::table('plan_versions', function (Blueprint $table): void {
            $table->unsignedInteger('whatsapp_qr_limit')->default(0)->after('widget_limit');
            $table->unsignedInteger('whatsapp_api_limit')->default(0)->after('whatsapp_qr_limit');
        });
    }

    public function down(): void
    {
        Schema::table('plan_versions', function (Blueprint $table): void {
            $table->dropColumn(['whatsapp_qr_limit', 'whatsapp_api_limit']);
        });
    }
};
