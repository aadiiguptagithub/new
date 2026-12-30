<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->dropForeign('tasks_owned_assignee_fk');
        });

        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->unsignedBigInteger('assignee_id')->nullable()->change();
        });

        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'assignee_id'], 'tasks_owned_assignee_fk')
                ->references(['tenant_id', 'id'])
                ->on('memberships')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->dropForeign('tasks_owned_assignee_fk');
        });

        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->unsignedBigInteger('assignee_id')->nullable(false)->change();
        });

        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'assignee_id'], 'tasks_owned_assignee_fk')
                ->references(['tenant_id', 'id'])
                ->on('memberships')
                ->restrictOnDelete();
        });
    }
};
