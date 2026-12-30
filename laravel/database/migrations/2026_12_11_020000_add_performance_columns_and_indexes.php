<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('boq_quotations', 'grand_total_minor')) {
            DB::statement("ALTER TABLE `boq_quotations` ADD COLUMN `grand_total_minor` BIGINT GENERATED ALWAYS AS (CAST(JSON_UNQUOTE(JSON_EXTRACT(`snapshot`, '$.totals.grand_total_minor')) AS SIGNED)) STORED AFTER `source_revision`");
        }

        if (! $this->hasIndex('boq_quotations', 'boq_quotations_tenant_status_final_total_idx')) {
            Schema::table('boq_quotations', function (Blueprint $table): void {
                $table->index(['tenant_id', 'status', 'is_final', 'grand_total_minor'], 'boq_quotations_tenant_status_final_total_idx');
            });
        }

        if (! $this->hasIndex('boq_quotation_deliveries', 'boq_qdeliv_tenant_quote_opens_idx')) {
            Schema::table('boq_quotation_deliveries', function (Blueprint $table): void {
                $table->index(['tenant_id', 'quotation_id', 'open_count', 'last_opened_at'], 'boq_qdeliv_tenant_quote_opens_idx');
            });
        }

        if (! $this->hasIndex('lead_forms', 'lead_forms_tenant_kind_archived_id_idx')) {
            Schema::table('lead_forms', function (Blueprint $table): void {
                $table->index(['tenant_id', 'kind', 'archived_at', 'id'], 'lead_forms_tenant_kind_archived_id_idx');
            });
        }

        // A later migration removes the `interested` column and this index with it, so when this
        // step is applied again on a newer schema there is nothing left to index.
        if (Schema::hasColumn('leads', 'interested') && ! $this->hasIndex('leads', 'leads_tenant_priority_callback_id_idx')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->index(['tenant_id', 'interested', 'callback_at', 'id'], 'leads_tenant_priority_callback_id_idx');
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('leads', 'leads_tenant_priority_callback_id_idx')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->dropIndex('leads_tenant_priority_callback_id_idx');
            });
        }

        if ($this->hasIndex('lead_forms', 'lead_forms_tenant_kind_archived_id_idx')) {
            Schema::table('lead_forms', function (Blueprint $table): void {
                $table->dropIndex('lead_forms_tenant_kind_archived_id_idx');
            });
        }

        if ($this->hasIndex('boq_quotation_deliveries', 'boq_qdeliv_tenant_quote_opens_idx')) {
            if (! $this->hasIndex('boq_quotation_deliveries', 'boq_quotation_deliveries_tenant_id_quotation_id_foreign')) {
                Schema::table('boq_quotation_deliveries', function (Blueprint $table): void {
                    $table->index(['tenant_id', 'quotation_id'], 'boq_quotation_deliveries_tenant_id_quotation_id_foreign');
                });
            }
            Schema::table('boq_quotation_deliveries', function (Blueprint $table): void {
                $table->dropIndex('boq_qdeliv_tenant_quote_opens_idx');
            });
        }

        if ($this->hasIndex('boq_quotations', 'boq_quotations_tenant_status_final_total_idx')) {
            Schema::table('boq_quotations', function (Blueprint $table): void {
                $table->dropIndex('boq_quotations_tenant_status_final_total_idx');
            });
        }

        if (Schema::hasColumn('boq_quotations', 'grand_total_minor')) {
            Schema::table('boq_quotations', function (Blueprint $table): void {
                $table->dropColumn('grand_total_minor');
            });
        }
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => ($index['name'] ?? '') === $indexName);
    }
};
