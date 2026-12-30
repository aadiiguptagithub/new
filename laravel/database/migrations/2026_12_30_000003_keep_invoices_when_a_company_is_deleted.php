<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Invoices and refunds are accounting records and outlive the company they were issued to. The company's row no
     * longer holds them back, and what the invoice prints of the company is copied on it when the company is deleted.
     * No row changes.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('saas_invoices', 'deleted_company')) {
            Schema::table('saas_invoices', function (Blueprint $table): void {
                $table->text('deleted_company')->nullable();
            });
        }
        if ($this->tenantKeyExists()) {
            Schema::table('saas_invoices', fn (Blueprint $table) => $table->dropForeign('saas_invoices_tenant_id_foreign'));
        }
    }

    public function down(): void
    {
        // Invoices of a deleted company cannot satisfy the old key, and their company details exist nowhere else.
        if (DB::table('saas_invoices')->whereNotNull('deleted_company')->exists()) {
            return;
        }
        if (! $this->tenantKeyExists()) {
            Schema::table('saas_invoices', fn (Blueprint $table) => $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete());
        }
        Schema::table('saas_invoices', fn (Blueprint $table) => $table->dropColumn('deleted_company'));
    }

    private function tenantKeyExists(): bool
    {
        return DB::table('information_schema.table_constraints')->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'saas_invoices')->where('constraint_name', 'saas_invoices_tenant_id_foreign')->exists();
    }
};
