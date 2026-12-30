<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->unique(['tenant_id', 'id'], 'lead_tasks_tenant_id_unique');
        });

        Schema::create('lead_task_attachments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('uploaded_by');
            $table->string('kind', 16);
            $table->string('original_name', 180);
            $table->string('stored_path', 255);
            $table->string('mime_type', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestamps();

            $table->foreign(['tenant_id', 'task_id'], 'task_att_owned_task_fk')
                ->references(['tenant_id', 'id'])->on('lead_tasks')->restrictOnDelete();
            $table->foreign(['tenant_id', 'lead_id'], 'task_att_owned_lead_fk')
                ->references(['tenant_id', 'id'])->on('leads')->restrictOnDelete();
            $table->foreign('uploaded_by', 'task_att_uploader_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'task_id', 'id'], 'task_att_task_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_task_attachments');
        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->dropUnique('lead_tasks_tenant_id_unique');
        });
    }
};
