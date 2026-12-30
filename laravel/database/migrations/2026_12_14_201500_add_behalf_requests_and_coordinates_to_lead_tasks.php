<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table): void {
            $table->unsignedBigInteger('on_behalf_of_id')->nullable()->after('assignee_id');
            $table->unsignedBigInteger('reassign_requested_by_id')->nullable()->after('on_behalf_of_id');
            $table->unsignedBigInteger('reassign_requested_to_id')->nullable()->after('reassign_requested_by_id');
            $table->string('reassign_request_reason', 255)->nullable()->after('reschedule_reason');
            $table->string('reassign_request_state', 24)->nullable()->after('reassign_request_reason');
            $table->dateTime('reassign_requested_at')->nullable()->after('reassign_request_state');
            $table->decimal('location_lat', 10, 7)->nullable()->after('location');
            $table->decimal('location_lng', 10, 7)->nullable()->after('location_lat');

            $table->foreign(['tenant_id', 'on_behalf_of_id'], 'tasks_owned_behalf_fk')
                ->references(['tenant_id', 'id'])->on('memberships')->restrictOnDelete();
            $table->foreign(['tenant_id', 'reassign_requested_by_id'], 'tasks_owned_req_by_fk')
                ->references(['tenant_id', 'id'])->on('memberships')->restrictOnDelete();
            $table->foreign(['tenant_id', 'reassign_requested_to_id'], 'tasks_owned_req_to_fk')
                ->references(['tenant_id', 'id'])->on('memberships')->restrictOnDelete();

            $table->index(['tenant_id', 'kind', 'reassign_request_state'], 'lead_tasks_reassign_req_index');
        });
    }

    public function down(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table): void {
            $table->dropForeign('tasks_owned_behalf_fk');
            $table->dropForeign('tasks_owned_req_by_fk');
            $table->dropForeign('tasks_owned_req_to_fk');
            $table->dropIndex('lead_tasks_reassign_req_index');
            $table->dropColumn([
                'on_behalf_of_id',
                'reassign_requested_by_id',
                'reassign_requested_to_id',
                'reassign_request_reason',
                'reassign_request_state',
                'reassign_requested_at',
                'location_lat',
                'location_lng',
            ]);
        });
    }
};
