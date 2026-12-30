<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_task_attachments', function (Blueprint $table) {
            $table->string('mime_type', 128)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('lead_task_attachments')->whereRaw('CHAR_LENGTH(mime_type) > 64')->exists()) {
            throw new RuntimeException('Office media require the longer MIME column.');
        }
        Schema::table('lead_task_attachments', function (Blueprint $table) {
            $table->string('mime_type', 64)->change();
        });
    }
};
