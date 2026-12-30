<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saas_email_outbox', function (Blueprint $table) {
            $table->string('template', 64)->change();
            $table->unsignedSmallInteger('attempts')->default(0)->after('state');
            $table->string('last_error', 255)->nullable()->after('attempts');
        });
    }

    public function down(): void
    {
        DB::table('saas_email_outbox')
            ->whereRaw('CHAR_LENGTH(template) > 40')
            ->update(['template' => DB::raw('LEFT(template, 40)')]);

        Schema::table('saas_email_outbox', function (Blueprint $table) {
            $table->dropColumn(['attempts', 'last_error']);
            $table->string('template', 40)->change();
        });
    }
};
