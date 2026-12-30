<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedBigInteger('assignee_id')->nullable()->after('status_id');
            $table->foreign(['tenant_id', 'assignee_id'], 'leads_owned_assignee_fk')
                ->references(['tenant_id', 'id'])->on('memberships')->restrictOnDelete();
            $table->index(['tenant_id', 'assignee_id', 'id'], 'leads_assignee_index');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropForeign('leads_owned_assignee_fk');
            $table->dropIndex('leads_assignee_index');
            $table->dropColumn('assignee_id');
        });
    }
};
