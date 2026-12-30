<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_work_tasks', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->foreign('tenant_id', 'platform_work_tasks_tenant_fk')->references('id')->on('tenants')->nullOnDelete();
            $table->unsignedBigInteger('created_by');
            $table->foreign('created_by', 'platform_work_tasks_creator_fk')->references('id')->on('platform_users')->restrictOnDelete();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->foreign('assigned_to', 'platform_work_tasks_assignee_fk')->references('id')->on('platform_users')->nullOnDelete();
            $table->string('title', 160);
            $table->string('category', 24)->default('general');
            $table->string('priority', 16)->default('normal');
            $table->date('due_date');
            $table->string('due_time', 5)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('open');
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();
            $table->foreign('completed_by', 'platform_work_tasks_completer_fk')->references('id')->on('platform_users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'due_date', 'id'], 'platform_work_tasks_schedule_idx');
            $table->index(['assigned_to', 'status'], 'platform_work_tasks_assignee_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_work_tasks');
    }
};
