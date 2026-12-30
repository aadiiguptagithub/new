<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visit_folders', function (Blueprint $t) {
            $t->id();
            $t->ulid('public_id')->unique();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('task_id');
            $t->string('name', 80);
            $t->timestamps();
            $t->foreign(['tenant_id', 'task_id'])->references(['tenant_id', 'id'])->on('lead_tasks')->cascadeOnDelete();
            $t->unique(['tenant_id', 'task_id', 'id'], 'visit_folder_scope');
            $t->unique(['tenant_id', 'task_id', 'name'], 'visit_folder_name');
        });
        Schema::table('lead_task_attachments', function (Blueprint $t) {
            $t->unsignedBigInteger('folder_id')->nullable();
            $t->foreign(['tenant_id', 'task_id', 'folder_id'], 'visit_attachment_folder')
                ->references(['tenant_id', 'task_id', 'id'])->on('visit_folders')->restrictOnDelete();
        });
        Schema::create('visit_file_cleanup', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->string('path');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('lead_task_attachments', function (Blueprint $t) {
            $t->dropForeign('visit_attachment_folder');
            $t->dropColumn('folder_id');
        });
        Schema::dropIfExists('visit_folders');
        Schema::dropIfExists('visit_file_cleanup');
    }
};
