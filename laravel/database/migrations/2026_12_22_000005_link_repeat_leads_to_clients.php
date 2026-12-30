<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A new enquiry from an existing client is its own lead, linked back to that client. */
    public function up(): void
    {
        if (! Schema::hasColumn('leads', 'client_id')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->unsignedBigInteger('client_id')->nullable()->after('assignee_id');
                $table->index(['tenant_id', 'client_id'], 'leads_tenant_client_index');
                $table->foreign('client_id', 'leads_client_id_foreign')->references('id')->on('clients')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('leads', 'client_id')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->dropForeign('leads_client_id_foreign');
                $table->dropIndex('leads_tenant_client_index');
                $table->dropColumn('client_id');
            });
        }
    }
};
